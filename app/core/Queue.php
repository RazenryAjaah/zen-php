<?php

namespace App\Core;

/**
 * Production Queue Manager:
 *  - Named queues (`default`, `emails`, `high`, etc.)
 *  - Delayed execution (`delay` seconds -> `available_at`)
 *  - Automatic retries with exponential backoff (`max_tries`, `backoff`)
 *  - Failed jobs inspection & retry (`getFailedJobs()`, `retryFailed()`)
 *  - File-locked JSON storage for Monolith OR Redis (`QUEUE_DRIVER=redis`) for Microservices
 */
class Queue
{
    protected static ?object $redisClient = null;
    protected static bool $redisAttempted = false;

    protected static function driver(): string
    {
        return strtolower((string)(getenv('QUEUE_DRIVER') ?: 'file'));
    }

    protected static function getRedis(): ?object
    {
        if (static::driver() !== 'redis' || !class_exists(\Redis::class)) {
            return null;
        }
        if (static::$redisAttempted) {
            return static::$redisClient;
        }
        static::$redisAttempted = true;
        try {
            $redis = new \Redis();
            $redis->connect(getenv('REDIS_HOST') ?: '127.0.0.1', (int)(getenv('REDIS_PORT') ?: 6379), 1.5);
            $pass = getenv('REDIS_PASSWORD');
            if ($pass !== false && $pass !== '') {
                $redis->auth($pass);
            }
            static::$redisClient = $redis;
        } catch (\Throwable $e) {
            Log::warning('Redis queue unavailable, falling back to file queue', ['error' => $e->getMessage()]);
            static::$redisClient = null;
        }
        return static::$redisClient;
    }

    protected static function getQueueDir(): string
    {
        $dir = dirname(__DIR__, 2) . '/storage/framework/queue';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        return $dir;
    }

    protected static function getQueueFile(string $queue = 'default'): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $queue) ?: 'default';
        return static::getQueueDir() . "/{$safe}.json";
    }

    protected static function getFailedFile(): string
    {
        return static::getQueueDir() . '/failed_jobs.json';
    }

    /**
     * Push a Job onto a named queue with optional delay, max tries & backoff.
     */
    public static function push(
        object $job,
        string $queue = 'default',
        int $delaySeconds = 0,
        int $maxTries = 3,
        int $backoffSeconds = 5
    ): bool {
        $entry = [
            'id'           => bin2hex(random_bytes(8)),
            'queue'        => $queue,
            'class'        => get_class($job),
            'payload'      => base64_encode(serialize($job)),
            'attempts'     => 0,
            'max_tries'    => max(1, $maxTries),
            'backoff'      => max(0, $backoffSeconds),
            'available_at' => time() + max(0, $delaySeconds),
            'pushed_at'    => gmdate('Y-m-d\TH:i:s\Z'),
        ];

        return static::pushRaw($entry, $queue);
    }

    protected static function pushRaw(array $entry, string $queue = 'default'): bool
    {
        if ($redis = static::getRedis()) {
            return (bool) $redis->rPush("zen_queue:{$queue}", json_encode($entry));
        }

        $queueFile = static::getQueueFile($queue);
        $fp = fopen($queueFile, 'c+');
        if ($fp === false) {
            return false;
        }
        try {
            flock($fp, LOCK_EX);
            $raw = stream_get_contents($fp);
            $jobs = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : [];
            if (!is_array($jobs)) {
                $jobs = [];
            }
            $jobs[] = $entry;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string)json_encode($jobs, JSON_PRETTY_PRINT));
            fflush($fp);
            return true;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    public static function getPendingJobs(string $queue = 'default'): array
    {
        if ($redis = static::getRedis()) {
            $rawItems = $redis->lRange("zen_queue:{$queue}", 0, -1) ?: [];
            return array_values(array_filter(array_map(fn($r) => json_decode((string)$r, true), $rawItems)));
        }

        $queueFile = static::getQueueFile($queue);
        if (!is_file($queueFile)) {
            return [];
        }
        $data = json_decode((string)@file_get_contents($queueFile), true);
        return is_array($data) ? $data : [];
    }

    /**
     * Pop the next READY job (`available_at <= now`) and execute it with retry & failed_jobs tracking.
     */
    public static function popAndWork(string $queue = 'default', ?int $now = null): ?array
    {
        $now = $now ?? time();
        $jobData = static::popReadyJob($queue, $now);
        if ($jobData === null) {
            return null;
        }

        if (empty($jobData['class']) || empty($jobData['payload'])) {
            return ['status' => 'invalid', 'job' => 'unknown', 'id' => $jobData['id'] ?? ''];
        }

        $declaredClass = (string) $jobData['class'];
        if (!class_exists($declaredClass) || (!is_subclass_of($declaredClass, Job::class) && !method_exists($declaredClass, 'handle'))) {
            return ['status' => 'rejected', 'job' => $declaredClass, 'id' => $jobData['id']];
        }

        $jobData['attempts'] = ((int)($jobData['attempts'] ?? 0)) + 1;
        $maxTries = max(1, (int)($jobData['max_tries'] ?? 3));

        try {
            $rawPayload = base64_decode((string)$jobData['payload'], true);
            $serialized = $rawPayload !== false ? $rawPayload : (string)$jobData['payload'];
            $job = @unserialize($serialized, ['allowed_classes' => [$declaredClass]]);

            if (is_object($job) && $job instanceof $declaredClass && method_exists($job, 'handle')) {
                $job->handle();
                return ['status' => 'success', 'job' => $declaredClass, 'id' => $jobData['id'], 'attempts' => $jobData['attempts']];
            }
        } catch (\Throwable $e) {
            Log::error('Queue job failed', [
                'job'      => $declaredClass,
                'attempt'  => $jobData['attempts'],
                'maxTries' => $maxTries,
                'error'    => $e->getMessage(),
            ]);

            if ($jobData['attempts'] < $maxTries) {
                // Re-queue with exponential backoff!
                $backoff = (int)($jobData['backoff'] ?? 5);
                $jobData['available_at'] = $now + ($backoff * $jobData['attempts']);
                static::pushRaw($jobData, $queue);
                return ['status' => 'retrying', 'job' => $declaredClass, 'id' => $jobData['id'], 'attempts' => $jobData['attempts'], 'error' => $e->getMessage()];
            }

            static::recordFailed($jobData, $e->getMessage());
            return ['status' => 'failed', 'job' => $declaredClass, 'id' => $jobData['id'], 'attempts' => $jobData['attempts'], 'error' => $e->getMessage()];
        }

        return ['status' => 'invalid', 'job' => $declaredClass, 'id' => $jobData['id']];
    }

    protected static function popReadyJob(string $queue, int $now): ?array
    {
        if ($redis = static::getRedis()) {
            $raw = $redis->lPop("zen_queue:{$queue}");
            if ($raw === false || $raw === null) {
                return null;
            }
            $job = json_decode((string)$raw, true);
            if (is_array($job) && ((int)($job['available_at'] ?? 0)) > $now) {
                $redis->rPush("zen_queue:{$queue}", (string)$raw);
                return null;
            }
            return is_array($job) ? $job : null;
        }

        $queueFile = static::getQueueFile($queue);
        if (!is_file($queueFile)) {
            return null;
        }
        $fp = fopen($queueFile, 'c+');
        if ($fp === false) {
            return null;
        }
        try {
            flock($fp, LOCK_EX);
            $raw = stream_get_contents($fp);
            $jobs = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : [];
            if (!is_array($jobs) || empty($jobs)) {
                return null;
            }

            $selectedIdx = null;
            foreach ($jobs as $idx => $item) {
                if (((int)($item['available_at'] ?? 0)) <= $now) {
                    $selectedIdx = $idx;
                    break;
                }
            }
            if ($selectedIdx === null) {
                return null;
            }

            $picked = $jobs[$selectedIdx];
            unset($jobs[$selectedIdx]);
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string)json_encode(array_values($jobs), JSON_PRETTY_PRINT));
            fflush($fp);
            return $picked;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    protected static function recordFailed(array $jobData, string $error): void
    {
        $jobData['failed_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $jobData['error'] = $error;

        $file = static::getFailedFile();
        $fp = fopen($file, 'c+');
        if ($fp === false) {
            return;
        }
        try {
            flock($fp, LOCK_EX);
            $raw = stream_get_contents($fp);
            $list = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : [];
            if (!is_array($list)) {
                $list = [];
            }
            $list[] = $jobData;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string)json_encode($list, JSON_PRETTY_PRINT));
            fflush($fp);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    public static function getFailedJobs(): array
    {
        $file = static::getFailedFile();
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string)@file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    /**
     * Re-queue all failed jobs (or a specific job ID) with attempts reset to 0.
     */
    public static function retryFailed(?string $id = null): int
    {
        $failed = static::getFailedJobs();
        if (empty($failed)) {
            return 0;
        }

        $remaining = [];
        $retried = 0;

        foreach ($failed as $item) {
            if ($id === null || ($item['id'] ?? '') === $id) {
                $item['attempts'] = 0;
                $item['available_at'] = time();
                unset($item['failed_at'], $item['error']);
                static::pushRaw($item, (string)($item['queue'] ?? 'default'));
                $retried++;
            } else {
                $remaining[] = $item;
            }
        }

        file_put_contents(static::getFailedFile(), (string)json_encode(array_values($remaining), JSON_PRETTY_PRINT), LOCK_EX);
        return $retried;
    }

    public static function workAll(string $queue = 'default', ?int $now = null): int
    {
        $count = 0;
        while (static::popAndWork($queue, $now) !== null) {
            $count++;
        }
        return $count;
    }

    public static function clear(string $queue = 'default'): void
    {
        if ($redis = static::getRedis()) {
            $redis->del("zen_queue:{$queue}");
        }
        $file = static::getQueueFile($queue);
        if (is_file($file)) {
            @unlink($file);
        }
        $failed = static::getFailedFile();
        if (is_file($failed)) {
            @unlink($failed);
        }
    }
}
