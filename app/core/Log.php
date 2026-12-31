<?php

namespace App\Core;

class Log
{
    protected static array $records = [];
    protected static bool $testing = false;

    public static function fake(): void
    {
        static::$testing = true;
        static::$records = [];
    }

    public static function reset(): void
    {
        static::$testing = false;
        static::$records = [];
    }

    public static function getRecords(): array
    {
        return static::$records;
    }

    public static function debug(string $message, array $context = []): void
    {
        static::write('DEBUG', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        static::write('INFO', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        static::write('WARNING', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        static::write('ERROR', $message, $context);
    }

    public static function critical(string $message, array $context = []): void
    {
        static::write('CRITICAL', $message, $context);
    }

    public static function write(string $level, string $message, array $context = []): void
    {
        $record = [
            'timestamp'  => gmdate('Y-m-d\TH:i:s\Z'),
            'level'      => strtoupper($level),
            'service'    => getenv('APP_NAME') ?: 'zen-php',
            'env'        => getenv('APP_ENV') ?: 'local',
            'request_id' => class_exists(\App\Middleware\RequestIdMiddleware::class)
                ? \App\Middleware\RequestIdMiddleware::getId()
                : null,
            'message'    => $message,
            'context'    => $context,
        ];

        static::$records[] = $record;
        if (static::$testing) {
            return;
        }

        $channel = strtolower((string)(getenv('LOG_CHANNEL') ?: 'file'));
        $jsonLine = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;

        if ($channel === 'stderr' || $channel === 'stdout') {
            $stream = $channel === 'stdout' ? 'php://stdout' : 'php://stderr';
            @file_put_contents($stream, $jsonLine);
            return;
        }

        $dir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $logFile = $dir . '/zen-' . date('Y-m-d') . '.log';
        @file_put_contents($logFile, $jsonLine, FILE_APPEND | LOCK_EX);

        if ($channel === 'stack') {
            @file_put_contents('php://stderr', $jsonLine);
        }
    }
}
