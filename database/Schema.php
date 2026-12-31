<?php

namespace Database;

class Schema
{
    private static function safeTable(string $table): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table)) {
            throw new \InvalidArgumentException("Invalid table name: {$table}");
        }
        return $table;
    }

    public static function create(string $table, callable $callback): bool
    {
        $table = self::safeTable($table);
        $blueprint = new Blueprint($table, 'create');
        $callback($blueprint);

        $sql = $blueprint->toSql();
        $db = new Database();
        $db->query($sql);
        return $db->execute();
    }

    public static function table(string $table, callable $callback): bool
    {
        $table = self::safeTable($table);
        $blueprint = new Blueprint($table, 'alter');
        $callback($blueprint);

        $sql = $blueprint->toSql();
        if ($sql !== '') {
            $db = new Database();
            $db->query($sql);
            return $db->execute();
        }
        return true;
    }

    public static function drop(string $table): bool
    {
        $table = self::safeTable($table);
        $q = Database::driver() === 'pgsql' ? '"' : '`';
        $db = new Database();
        $db->query("DROP TABLE {$q}{$table}{$q}");
        return $db->execute();
    }

    public static function dropIfExists(string $table): bool
    {
        $table = self::safeTable($table);
        $q = Database::driver() === 'pgsql' ? '"' : '`';
        $db = new Database();
        $db->query("DROP TABLE IF EXISTS {$q}{$table}{$q}");
        return $db->execute();
    }

    public static function hasTable(string $table): bool
    {
        $table = self::safeTable($table);
        $db = new Database();
        $driver = Database::driver();

        try {
            if ($driver === 'sqlite') {
                $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name = :name");
                $db->bind(':name', $table);
                return !empty($db->resultSet());
            }

            if ($driver === 'pgsql') {
                $db->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename = :name");
                $db->bind(':name', $table);
                return !empty($db->resultSet());
            }

            $db->query("SELECT 1 FROM `{$table}` LIMIT 1");
            $db->execute();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function hasColumn(string $table, string $column): bool
    {
        $table = self::safeTable($table);
        $db = new Database();
        $driver = Database::driver();

        try {
            if ($driver === 'sqlite') {
                $db->query("PRAGMA table_info(`{$table}`)");
                foreach ($db->resultSet() as $col) {
                    if (($col['name'] ?? '') === $column) {
                        return true;
                    }
                }
                return false;
            }

            if ($driver === 'pgsql') {
                $db->query("SELECT column_name FROM information_schema.columns WHERE table_name = :tbl AND column_name = :col");
                $db->bind(':tbl', $table);
                $db->bind(':col', $column);
                return !empty($db->resultSet());
            }

            $db->query("SHOW COLUMNS FROM `{$table}` LIKE :column");
            $db->bind(':column', $column);
            return !empty($db->resultSet());
        } catch (\Throwable $e) {
            return false;
        }
    }
}
