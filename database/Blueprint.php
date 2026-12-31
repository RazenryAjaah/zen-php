<?php

namespace Database;

class Blueprint
{
    private string $table;
    private string $mode;
    private string $driver;
    private array $columns = [];
    private array $alterCommands = [];

    public function __construct(string $table, string $mode = 'create', ?string $driver = null)
    {
        $this->table = preg_replace('/[^a-zA-Z0-9_]/', '', $table) ?: $table;
        $this->mode = $mode;
        $this->driver = $driver ?? Database::driver();
    }

    private function safeCol(string $name): string
    {
        return preg_replace('/[^a-zA-Z0-9_]/', '', $name) ?: $name;
    }

    public function id(): static
    {
        $this->columns[] = match ($this->driver) {
            'sqlite' => 'id INTEGER PRIMARY KEY AUTOINCREMENT',
            'pgsql'  => 'id SERIAL PRIMARY KEY',
            default  => 'id INT AUTO_INCREMENT PRIMARY KEY',
        };
        return $this;
    }

    public function string(string $name, int $length = 255): static
    {
        $col = $this->safeCol($name);
        $this->columns[] = "{$col} VARCHAR({$length})";
        return $this;
    }

    public function text(string $name): static
    {
        $col = $this->safeCol($name);
        $this->columns[] = "{$col} TEXT";
        return $this;
    }

    public function integer(string $name): static
    {
        $col = $this->safeCol($name);
        $this->columns[] = $this->driver === 'sqlite' ? "{$col} INTEGER" : "{$col} INT";
        return $this;
    }

    public function boolean(string $name): static
    {
        $col = $this->safeCol($name);
        $this->columns[] = match ($this->driver) {
            'sqlite' => "{$col} INTEGER DEFAULT 0",
            'pgsql'  => "{$col} BOOLEAN DEFAULT FALSE",
            default  => "{$col} TINYINT(1) DEFAULT 0",
        };
        return $this;
    }

    public function decimal(string $name, int $total = 8, int $places = 2): static
    {
        $col = $this->safeCol($name);
        $this->columns[] = "{$col} DECIMAL({$total}, {$places})";
        return $this;
    }

    public function date(string $name): static
    {
        $col = $this->safeCol($name);
        $this->columns[] = "{$col} DATE";
        return $this;
    }

    public function dateTime(string $name): static
    {
        $col = $this->safeCol($name);
        $this->columns[] = $this->driver === 'pgsql' ? "{$col} TIMESTAMP" : "{$col} DATETIME";
        return $this;
    }

    public function json(string $name): static
    {
        $col = $this->safeCol($name);
        $this->columns[] = $this->driver === 'sqlite' ? "{$col} TEXT" : "{$col} JSON";
        return $this;
    }

    public function timestamps(): static
    {
        if ($this->driver === 'sqlite') {
            $this->columns[] = 'created_at DATETIME DEFAULT CURRENT_TIMESTAMP';
            $this->columns[] = 'updated_at DATETIME DEFAULT CURRENT_TIMESTAMP';
        } elseif ($this->driver === 'pgsql') {
            $this->columns[] = 'created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP';
            $this->columns[] = 'updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP';
        } else {
            $this->columns[] = 'created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP';
            $this->columns[] = 'updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP';
        }
        return $this;
    }

    public function softDeletes(string $column = 'deleted_at'): static
    {
        $col = $this->safeCol($column);
        $this->columns[] = $this->driver === 'sqlite'
            ? "{$col} DATETIME NULL DEFAULT NULL"
            : "{$col} TIMESTAMP NULL DEFAULT NULL";
        return $this;
    }

    public function unique(): static
    {
        $lastIndex = count($this->columns) - 1;
        if ($lastIndex >= 0) {
            $this->columns[$lastIndex] .= ' UNIQUE';
        }
        return $this;
    }

    public function nullable(): static
    {
        $lastIndex = count($this->columns) - 1;
        if ($lastIndex >= 0) {
            $this->columns[$lastIndex] .= ' NULL';
        }
        return $this;
    }

    public function default(mixed $value): static
    {
        $lastIndex = count($this->columns) - 1;
        if ($lastIndex >= 0) {
            $val = is_string($value)
                ? "'" . str_replace("'", "''", $value) . "'"
                : (is_bool($value) ? ($value ? '1' : '0') : $value);
            $this->columns[$lastIndex] .= " DEFAULT {$val}";
        }
        return $this;
    }

    public function foreignId(string $name): static
    {
        $col = $this->safeCol($name);
        $this->columns[] = $this->driver === 'sqlite' ? "{$col} INTEGER" : "{$col} INT";
        return $this;
    }

    public function constrained(?string $table = null, string $column = 'id'): static
    {
        $lastIndex = count($this->columns) - 1;
        if ($lastIndex >= 0) {
            $parts = explode(' ', $this->columns[$lastIndex]);
            $colName = $parts[0];
            $refTable = $table !== null ? $this->safeCol($table) : str_replace('_id', 's', $colName);
            $refCol = $this->safeCol($column);
            $this->columns[] = "FOREIGN KEY ({$colName}) REFERENCES {$refTable}({$refCol})";
        }
        return $this;
    }

    public function cascadeOnDelete(): static
    {
        $lastIndex = count($this->columns) - 1;
        if ($lastIndex >= 0 && str_contains($this->columns[$lastIndex], 'FOREIGN KEY')) {
            $this->columns[$lastIndex] .= ' ON DELETE CASCADE';
        }
        return $this;
    }

    public function dropColumn(string $column): static
    {
        $col = $this->safeCol($column);
        $this->alterCommands[] = "DROP COLUMN {$col}";
        return $this;
    }

    public function toSql(): string
    {
        $q = $this->driver === 'pgsql' ? '"' : '`';

        if ($this->mode === 'alter') {
            $parts = [];
            foreach ($this->columns as $col) {
                $parts[] = "ADD COLUMN {$col}";
            }
            foreach ($this->alterCommands as $cmd) {
                $parts[] = $cmd;
            }
            if (empty($parts)) {
                return '';
            }
            return "ALTER TABLE {$q}{$this->table}{$q}\n    " . implode(",\n    ", $parts);
        }

        return "CREATE TABLE IF NOT EXISTS {$q}{$this->table}{$q} (\n    " . implode(",\n    ", $this->columns) . "\n)";
    }
}
