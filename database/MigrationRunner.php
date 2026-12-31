<?php

namespace Database;

class MigrationRunner
{
    protected Database $db;
    protected array $migrationPaths = [];
    /** @var array<string, object> */
    protected static array $anonymousInstances = [];

    public function __construct(?string $path = null)
    {
        $this->db = new Database();
        if ($path !== null) {
            $this->migrationPaths = [$path];
        } else {
            $root = dirname(__DIR__);
            $this->migrationPaths = [$root . '/database/migrations'];
            // Auto-discover modular monolith migrations (app/Modules/*/Database/Migrations)
            foreach (glob($root . '/app/Modules/*/Database/Migrations') ?: [] as $modDir) {
                if (is_dir($modDir)) {
                    $this->migrationPaths[] = $modDir;
                }
            }
            // Auto-discover enabled plugin migrations (plugins/*/migrations)
            if (class_exists(\App\Core\PluginManager::class)) {
                foreach (\App\Core\PluginManager::migrationPaths() as $pluginMigDir) {
                    $this->migrationPaths[] = $pluginMigDir;
                }
            }
        }

        $this->ensureMigrationTableExists();
    }

    protected function ensureMigrationTableExists(): void
    {
        $driver = Database::driver();
        $sql = match ($driver) {
            'sqlite' => "CREATE TABLE IF NOT EXISTS migrations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                migration VARCHAR(255) NOT NULL,
                batch INTEGER NOT NULL,
                executed_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )",
            'pgsql' => "CREATE TABLE IF NOT EXISTS migrations (
                id SERIAL PRIMARY KEY,
                migration VARCHAR(255) NOT NULL,
                batch INT NOT NULL,
                executed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            default => "CREATE TABLE IF NOT EXISTS `migrations` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `migration` VARCHAR(255) NOT NULL,
                `batch` INT NOT NULL,
                `executed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
        };

        $this->db->query($sql);
        $this->db->execute();
    }

    protected function discoverMigrationFiles(): array
    {
        $all = [];
        foreach ($this->migrationPaths as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*.php') ?: [] as $file) {
                $all[basename($file, '.php')] = $file;
            }
        }
        ksort($all);
        return $all;
    }

    public function getExecutedMigrations(): array
    {
        $this->db->query('SELECT migration FROM migrations ORDER BY id ASC');
        $rows = $this->db->resultSet();
        return array_column($rows, 'migration');
    }

    public function getNextBatchNumber(): int
    {
        $this->db->query('SELECT MAX(batch) as max_batch FROM migrations');
        $row = $this->db->single();
        return ((int)($row['max_batch'] ?? 0)) + 1;
    }

    public function run(): array
    {
        foreach ($this->migrationPaths as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }

        $executed = $this->getExecutedMigrations();
        $files = $this->discoverMigrationFiles();

        $pending = array_filter($files, fn($base) => !in_array($base, $executed, true), ARRAY_FILTER_USE_KEY);
        if (empty($pending)) {
            return [];
        }

        $batch = $this->getNextBatchNumber();
        $ran = [];

        foreach ($pending as $baseName => $file) {
            $instance = $this->resolveMigrationInstance($file, $baseName);

            if ($instance !== null && method_exists($instance, 'up')) {
                $instance->up();

                $this->db->query('INSERT INTO migrations (migration, batch) VALUES (:migration, :batch)');
                $this->db->bind(':migration', $baseName);
                $this->db->bind(':batch', $batch);
                $this->db->execute();

                $ran[] = $baseName;
            }
        }

        return $ran;
    }

    public function rollback(): array
    {
        $this->db->query('SELECT MAX(batch) as max_batch FROM migrations');
        $row = $this->db->single();
        $lastBatch = (int)($row['max_batch'] ?? 0);

        if ($lastBatch === 0) {
            return [];
        }

        $this->db->query('SELECT migration FROM migrations WHERE batch = :batch ORDER BY id DESC');
        $this->db->bind(':batch', $lastBatch);
        $rows = $this->db->resultSet();
        $files = $this->discoverMigrationFiles();
        $rolledBack = [];

        foreach ($rows as $row) {
            $baseName = $row['migration'];
            $file = $files[$baseName] ?? null;

            if ($file && is_file($file)) {
                $instance = $this->resolveMigrationInstance($file, $baseName);
                if ($instance !== null && method_exists($instance, 'down')) {
                    $instance->down();
                }
            }

            $this->db->query('DELETE FROM migrations WHERE migration = :migration');
            $this->db->bind(':migration', $baseName);
            $this->db->execute();

            $rolledBack[] = $baseName;
        }

        return $rolledBack;
    }

    public function reset(): array
    {
        $rolledBack = [];
        while (!empty($batchRollback = $this->rollback())) {
            $rolledBack = array_merge($rolledBack, $batchRollback);
        }
        return $rolledBack;
    }

    public function status(): array
    {
        $executed = [];
        $this->db->query('SELECT migration, batch, executed_at FROM migrations ORDER BY id ASC');
        foreach ($this->db->resultSet() as $row) {
            $executed[$row['migration']] = $row;
        }

        $statusList = [];
        foreach ($this->discoverMigrationFiles() as $baseName => $file) {
            if (isset($executed[$baseName])) {
                $statusList[] = [
                    'migration'   => $baseName,
                    'ran'         => true,
                    'batch'       => (int)$executed[$baseName]['batch'],
                    'executed_at' => $executed[$baseName]['executed_at'],
                ];
            } else {
                $statusList[] = [
                    'migration'   => $baseName,
                    'ran'         => false,
                    'batch'       => null,
                    'executed_at' => null,
                ];
            }
        }

        return $statusList;
    }

    protected function resolveMigrationInstance(string $file, string $baseName): ?object
    {
        $key = realpath($file) ?: $file;
        if (isset(self::$anonymousInstances[$key])) {
            return self::$anonymousInstances[$key];
        }

        $loaded = require_once $file;
        if (is_object($loaded)) {
            self::$anonymousInstances[$key] = $loaded;
            return $loaded;
        }

        $className = $this->resolveClassName($file, $baseName);
        if (class_exists($className)) {
            return new $className();
        }

        return null;
    }

    /**
     * Resolve migration class name cleanly for BOTH:
     * - timestamp prefixes: 2026_08_14_000000_create_users_table -> CreateUsersTable
     * - numeric prefixes:   1_users_table -> UsersTable, 2_products_table -> ProductsTable
     */
    protected function resolveClassName(string $file, string $baseName): string
    {
        $cleanName = (string) preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $baseName);
        $cleanName = (string) preg_replace('/^\d+_/', '', $cleanName);
        $studly = str_replace(' ', '', ucwords(str_replace('_', ' ', $cleanName)));

        if (class_exists($studly)) {
            return $studly;
        }
        if (class_exists("Database\\Migrations\\{$studly}")) {
            return "Database\\Migrations\\{$studly}";
        }

        // Fallback: inspect class declaration directly from file contents
        $code = @file_get_contents($file);
        if (is_string($code) && preg_match('/class\s+([a-zA-Z_][a-zA-Z0-9_]*)/', $code, $m)) {
            $found = $m[1];
            if (preg_match('/namespace\s+([^;]+);/', $code, $ns)) {
                $fqcn = trim($ns[1]) . '\\' . $found;
                if (class_exists($fqcn)) {
                    return $fqcn;
                }
            }
            if (class_exists($found)) {
                return $found;
            }
        }

        return $studly;
    }
}
