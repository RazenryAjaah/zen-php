<?php

namespace Database;

abstract class Seeder
{
    protected ?Database $db = null;

    public function __construct()
    {
        try {
            $this->db = new Database();
        } catch (\Throwable $e) {
            $this->db = null;
        }
    }

    /**
     * Run the database seeds.
     */
    abstract public function run();

    /**
     * Call another seeder class or array of seeders cleanly.
     */
    public function call(array|string $classes): void
    {
        $classes = is_array($classes) ? $classes : [$classes];
        foreach ($classes as $class) {
            $seederClass = $class;
            if (!class_exists($seederClass)) {
                $seederClass = "Database\\Seeders\\" . str_replace('Database\\Seeders\\', '', $class);
            }
            
            if (class_exists($seederClass)) {
                $this->info("Seeding: " . $seederClass);
                $seeder = new $seederClass();
                $seeder->run();
            } else {
                $file = dirname(__DIR__) . '/database/seeders/' . basename(str_replace('\\', '/', $class)) . '.php';
                if (file_exists($file)) {
                    require_once $file;
                    if (class_exists($seederClass)) {
                        $this->info("Seeding: " . $seederClass);
                        $seeder = new $seederClass();
                        $seeder->run();
                    }
                }
            }
        }
    }

    // --- Developer Friendly Terminal Output & Helper Utilities ---

    public function info(string $message): void
    {
        if (php_sapi_name() === 'cli') {
            echo "\033[36m  [SEEDER INFO]\033[0m {$message}\n";
        }
    }

    public function success(string $message): void
    {
        if (php_sapi_name() === 'cli') {
            echo "\033[32m  [SEEDER OK]\033[0m \033[1m{$message}\033[0m\n";
        }
    }

    public function warn(string $message): void
    {
        if (php_sapi_name() === 'cli') {
            echo "\033[33m  [SEEDER WARN]\033[0m {$message}\n";
        }
    }

    // --- Fake Data Quick Helpers ---

    public function fakeName(): string
    {
        $firsts = ['Alex', 'Jordan', 'Taylor', 'Morgan', 'Sam', 'Chris', 'Pat', 'Casey'];
        $lasts = ['Smith', 'Johnson', 'Williams', 'Brown', 'Jones', 'Miller', 'Davis'];
        return $firsts[array_rand($firsts)] . ' ' . $lasts[array_rand($lasts)];
    }

    public function fakeEmail(): string
    {
        $user = strtolower(str_replace(' ', '.', $this->fakeName())) . rand(100, 999);
        return $user . '@example.com';
    }

    public function fakeText(int $words = 6): string
    {
        $pool = ['lorem', 'ipsum', 'dolor', 'sit', 'amet', 'consectetur', 'adipiscing', 'elit', 'zen', 'framework'];
        shuffle($pool);
        return ucfirst(implode(' ', array_slice($pool, 0, min($words, count($pool)))));
    }

    public function fakeNumber(int $min = 1, int $max = 1000): int
    {
        return rand($min, $max);
    }
}
