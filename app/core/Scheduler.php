<?php

namespace App\Core;

class ScheduledTask
{
    public mixed $action;
    public string $type; // 'command', 'job', 'closure'
    public string $expression = '* * * * *'; // minute hour day month dayofweek

    public function __construct(mixed $action, string $type = 'closure')
    {
        $this->action = $action;
        $this->type = $type;
    }

    public function cron(string $expression): static
    {
        $this->expression = trim($expression);
        return $this;
    }

    public function everyMinute(): static
    {
        return $this->cron('* * * * *');
    }

    public function everyFiveMinutes(): static
    {
        return $this->cron('*/5 * * * *');
    }

    public function hourly(): static
    {
        return $this->cron('0 * * * *');
    }

    public function daily(): static
    {
        return $this->cron('0 0 * * *');
    }

    public function weekly(): static
    {
        return $this->cron('0 0 * * 0');
    }

    /**
     * Evaluate whether this task's 5-field cron expression matches the given timestamp.
     */
    public function isDue(?\DateTimeInterface $now = null): bool
    {
        $now = $now ?? new \DateTimeImmutable('now');
        $parts = preg_split('/\s+/', trim($this->expression));
        if (!is_array($parts) || count($parts) !== 5) {
            return false;
        }

        $values = [
            (int) $now->format('i'), // minute 0-59
            (int) $now->format('G'), // hour 0-23
            (int) $now->format('j'), // day of month 1-31
            (int) $now->format('n'), // month 1-12
            (int) $now->format('w'), // day of week 0-6 (0=Sun)
        ];

        foreach ($parts as $idx => $field) {
            if (!$this->matchesCronField($field, $values[$idx])) {
                return false;
            }
        }

        return true;
    }

    protected function matchesCronField(string $field, int $value): bool
    {
        if ($field === '*') {
            return true;
        }

        foreach (explode(',', $field) as $segment) {
            $segment = trim($segment);
            if ($segment === '*') {
                return true;
            }

            // Step syntax: */5 or 1-10/2
            if (str_contains($segment, '/')) {
                [$rangePart, $stepStr] = explode('/', $segment, 2);
                $step = max(1, (int) $stepStr);
                if ($rangePart === '*') {
                    if ($value % $step === 0) {
                        return true;
                    }
                } elseif (str_contains($rangePart, '-')) {
                    [$start, $end] = array_map('intval', explode('-', $rangePart, 2));
                    if ($value >= $start && $value <= $end && (($value - $start) % $step === 0)) {
                        return true;
                    }
                }
                continue;
            }

            // Range syntax: 1-5
            if (str_contains($segment, '-')) {
                [$start, $end] = array_map('intval', explode('-', $segment, 2));
                if ($value >= $start && $value <= $end) {
                    return true;
                }
                continue;
            }

            // Exact integer match
            if (ctype_digit($segment) && (int)$segment === $value) {
                return true;
            }
        }

        return false;
    }

    public function run(): mixed
    {
        if ($this->type === 'closure' && is_callable($this->action)) {
            return call_user_func($this->action);
        }

        if ($this->type === 'job' && is_object($this->action)) {
            Queue::push($this->action);
            return true;
        }

        if ($this->type === 'command' && is_string($this->action)) {
            return exec($this->action);
        }

        return false;
    }
}

class Scheduler
{
    protected static array $tasks = [];

    public static function call(callable $callback): ScheduledTask
    {
        $task = new ScheduledTask($callback, 'closure');
        static::$tasks[] = $task;
        return $task;
    }

    public static function job(object $job): ScheduledTask
    {
        $task = new ScheduledTask($job, 'job');
        static::$tasks[] = $task;
        return $task;
    }

    public static function command(string $command): ScheduledTask
    {
        $task = new ScheduledTask($command, 'command');
        static::$tasks[] = $task;
        return $task;
    }

    public static function getTasks(): array
    {
        return static::$tasks;
    }

    public static function reset(): void
    {
        static::$tasks = [];
    }

    public static function runDueTasks(?\DateTimeInterface $now = null): int
    {
        $executed = 0;
        foreach (static::$tasks as $task) {
            if ($task->isDue($now)) {
                $task->run();
                $executed++;
            }
        }
        return $executed;
    }
}
