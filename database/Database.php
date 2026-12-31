<?php

namespace Database;

use PDO;
use PDOException;

class Database
{
    protected static ?PDO $sharedPdo = null;
    protected static string $sharedDriver = 'sqlite';
    /** @var array<string, array> */
    protected static array $connectionConfigs = [];
    /** @var array<string, PDO> */
    protected static array $namedPdos = [];
    protected static bool $loggingQueries = false;
    protected static array $queryLog = [];

    private ?PDO $dbh = null;
    private ?string $connectionName = null;
    private ?\PDOStatement $stmt = null;

    // Query Builder State
    private string $qb_table = '';
    private string $qb_select = '*';
    private bool $qb_distinct = false;
    private array $qb_joins = [];
    private array $qb_where = [];
    private array $qb_params = [];
    private array $qb_groupBy = [];
    private array $qb_having = [];
    private array $qb_havingParams = [];
    private string $qb_order = '';
    private string $qb_limit = '';
    private bool $qb_allowUnscoped = false;

    /**
     * Lazy constructor — does NOT open a network/file connection until a query actually runs.
     */
    public function __construct(?PDO $customPdo = null, ?string $connectionName = null)
    {
        if ($customPdo !== null) {
            $this->dbh = $customPdo;
        }
        $this->connectionName = $connectionName;
    }

    /**
     * Register a named database connection for multi-DB / read-write replica setups.
     */
    public static function addConnection(string $name, array $config): void
    {
        static::$connectionConfigs[$name] = $config;
        unset(static::$namedPdos[$name]);
    }

    /**
     * Get a Database query builder bound to a named connection.
     */
    public static function connection(string $name): static
    {
        return new static(null, $name);
    }

    public static function setSharedPdo(?PDO $pdo, string $driver = 'sqlite'): void
    {
        static::$sharedPdo = $pdo;
        static::$sharedDriver = $driver;
    }

    public static function resetConnection(): void
    {
        static::$sharedPdo = null;
        static::$namedPdos = [];
        static::$connectionConfigs = [];
    }

    public static function driver(): string
    {
        if (static::$sharedPdo !== null) {
            return static::$sharedDriver;
        }
        return strtolower((string)(getenv('DB_CONNECTION') ?: (defined('DB_CONNECTION') ? DB_CONNECTION : 'sqlite')));
    }

    /**
     * Lazily establish and cache PDO connection (SQLite default, MySQL, PostgreSQL).
     */
    public function pdo(): PDO
    {
        if ($this->dbh !== null) {
            return $this->dbh;
        }

        // Named multi-connection resolution
        if ($this->connectionName !== null) {
            if (isset(static::$namedPdos[$this->connectionName])) {
                return $this->dbh = static::$namedPdos[$this->connectionName];
            }
            $cfg = static::$connectionConfigs[$this->connectionName] ?? null;
            if ($cfg === null) {
                throw new \InvalidArgumentException("Database connection [{$this->connectionName}] is not configured.");
            }
            $opts = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];
            $drv = strtolower((string)($cfg['driver'] ?? 'sqlite'));
            if ($drv === 'sqlite') {
                $pdo = new PDO('sqlite:' . ($cfg['database'] ?? ':memory:'), null, null, $opts);
                $pdo->exec('PRAGMA foreign_keys = ON;');
            } elseif ($drv === 'pgsql') {
                $dsn = "pgsql:host={$cfg['host']};port=" . ($cfg['port'] ?? 5432) . ";dbname={$cfg['database']}";
                $pdo = new PDO($dsn, $cfg['username'] ?? 'postgres', $cfg['password'] ?? '', $opts);
            } else {
                $dsn = "mysql:host={$cfg['host']};port=" . ($cfg['port'] ?? 3306) . ";dbname={$cfg['database']};charset=utf8mb4";
                $pdo = new PDO($dsn, $cfg['username'] ?? 'root', $cfg['password'] ?? '', $opts);
            }
            static::$namedPdos[$this->connectionName] = $pdo;
            return $this->dbh = $pdo;
        }

        if (static::$sharedPdo !== null) {
            $this->dbh = static::$sharedPdo;
            return $this->dbh;
        }

        $driver = strtolower((string)(getenv('DB_CONNECTION') ?: (defined('DB_CONNECTION') ? DB_CONNECTION : 'sqlite')));
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        if ($driver === 'sqlite') {
            $dbFile = getenv('DB_DATABASE');
            if ($dbFile === false || trim($dbFile) === '') {
                $dbFile = dirname(__DIR__) . '/database/database.sqlite';
            }
            $dbFile = trim($dbFile);

            if ($dbFile !== ':memory:') {
                if (!str_starts_with($dbFile, '/') && !preg_match('/^[a-zA-Z]:[\\\\\/]/', $dbFile)) {
                    $dbFile = dirname(__DIR__) . '/' . ltrim($dbFile, '/\\');
                }
                $dir = dirname($dbFile);
                if (!is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }
                if (!file_exists($dbFile)) {
                    @touch($dbFile);
                }
            }

            $pdo = new PDO('sqlite:' . $dbFile, null, null, $options);
            $pdo->exec('PRAGMA foreign_keys = ON;');
            static::$sharedDriver = 'sqlite';
        } elseif ($driver === 'pgsql' || $driver === 'postgres' || $driver === 'postgresql') {
            $host = getenv('DB_HOST') ?: (defined('DB_HOST') ? DB_HOST : '127.0.0.1');
            $port = getenv('DB_PORT') ?: '5432';
            $dbName = getenv('DB_DATABASE') ?: (getenv('DB_NAME') ?: (defined('DB_NAME') ? DB_NAME : 'zen_db'));
            $user = getenv('DB_USERNAME') ?: (getenv('DB_USER') ?: (defined('DB_USER') ? DB_USER : 'postgres'));
            $pass = getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : (getenv('DB_PASS') !== false ? getenv('DB_PASS') : (defined('DB_PASS') ? DB_PASS : ''));

            $dsn = "pgsql:host={$host};port={$port};dbname={$dbName}";
            $pdo = new PDO($dsn, $user, $pass, $options);
            static::$sharedDriver = 'pgsql';
        } else {
            // MySQL / MariaDB
            $host = getenv('DB_HOST') ?: (defined('DB_HOST') ? DB_HOST : '127.0.0.1');
            $port = getenv('DB_PORT') ?: (defined('DB_PORT') ? DB_PORT : '3306');
            $dbName = getenv('DB_DATABASE') ?: (getenv('DB_NAME') ?: (defined('DB_NAME') ? DB_NAME : 'zen_db'));
            $user = getenv('DB_USERNAME') ?: (getenv('DB_USER') ?: (defined('DB_USER') ? DB_USER : 'root'));
            $pass = getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : (getenv('DB_PASS') !== false ? getenv('DB_PASS') : (defined('DB_PASS') ? DB_PASS : ''));

            $safeDb = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$dbName);
            $dsn = $safeDb !== ''
                ? "mysql:host={$host};port={$port};dbname={$safeDb};charset=utf8mb4"
                : "mysql:host={$host};port={$port};charset=utf8mb4";

            try {
                $pdo = new PDO($dsn, $user, $pass, $options);
            } catch (PDOException $e) {
                // Only auto-create database in local/dev if DB doesn't exist yet (1049)
                if ($safeDb !== '' && str_contains($e->getMessage(), '1049') && (getenv('APP_ENV') ?: 'local') === 'local') {
                    $bootstrapPdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, $options);
                    $bootstrapPdo->exec("CREATE DATABASE IF NOT EXISTS `{$safeDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                    $pdo = new PDO($dsn, $user, $pass, $options);
                } else {
                    throw $e;
                }
            }
            static::$sharedDriver = 'mysql';
        }

        static::$sharedPdo = $pdo;
        $this->dbh = $pdo;
        return $this->dbh;
    }

    // --- Query Logging ---

    public static function enableQueryLog(): void
    {
        static::$loggingQueries = true;
    }

    public static function disableQueryLog(): void
    {
        static::$loggingQueries = false;
    }

    public static function getQueryLog(): array
    {
        return static::$queryLog;
    }

    public static function flushQueryLog(): void
    {
        static::$queryLog = [];
    }

    // --- Transactions ---

    public function beginTransaction(): bool
    {
        return $this->pdo()->beginTransaction();
    }

    public function commit(): bool
    {
        return $this->pdo()->commit();
    }

    public function rollBack(): bool
    {
        return $this->pdo()->rollBack();
    }

    public function inTransaction(): bool
    {
        return $this->pdo()->inTransaction();
    }

    public static function transaction(callable $callback): mixed
    {
        $db = new static();
        $db->beginTransaction();
        try {
            $result = $callback($db);
            $db->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    // --- Low-level Prepared Statement Execution ---

    private string $lastSql = '';
    private array $lastBindings = [];

    public function query(string $query): static
    {
        $this->lastSql = $query;
        $this->lastBindings = [];
        $this->stmt = $this->pdo()->prepare($query);
        return $this;
    }

    public function bind(int|string $param, mixed $value, ?int $type = null): static
    {
        if ($type === null) {
            $type = match (true) {
                is_int($value)  => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                is_null($value) => PDO::PARAM_NULL,
                default         => PDO::PARAM_STR,
            };
        }
        $this->lastBindings[$param] = $value;
        $this->stmt->bindValue($param, $value, $type);
        return $this;
    }

    public function execute(): bool
    {
        $start = microtime(true);
        $result = $this->stmt->execute();

        if (static::$loggingQueries) {
            static::$queryLog[] = [
                'query'    => $this->lastSql,
                'bindings' => $this->lastBindings,
                'time_ms'  => round((microtime(true) - $start) * 1000, 3),
            ];
        }

        return $result;
    }

    public function resultSet(): array
    {
        $this->execute();
        return $this->stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function single(): array|false
    {
        $this->execute();
        return $this->stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function lastInsertId(): string|false
    {
        return $this->pdo()->lastInsertId();
    }

    public function ping(): bool
    {
        try {
            $this->pdo()->query('SELECT 1');
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    // --- Identifier & Operator Validation (SQLi Protection) ---

    protected function validateIdentifier(string $identifier): string
    {
        $identifier = trim($identifier);
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(\.[a-zA-Z_][a-zA-Z0-9_]*)?$/', $identifier)) {
            throw new \InvalidArgumentException("Unsafe SQL identifier rejected: {$identifier}");
        }
        return $identifier;
    }

    protected function validateOperator(string $operator): string
    {
        $allowed = ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE', 'ILIKE', 'IS', 'IS NOT'];
        $upper = strtoupper(trim($operator));
        if (!in_array($upper, $allowed, true)) {
            throw new \InvalidArgumentException("Unsafe SQL operator rejected: {$operator}");
        }
        return $upper;
    }

    // --- Query Builder Methods ---

    public function table(string $table): static
    {
        $this->qb_table = $this->validateIdentifier($table);
        $this->qb_select = '*';
        $this->qb_distinct = false;
        $this->qb_joins = [];
        $this->qb_where = [];
        $this->qb_params = [];
        $this->qb_groupBy = [];
        $this->qb_having = [];
        $this->qb_havingParams = [];
        $this->qb_order = '';
        $this->qb_limit = '';
        $this->qb_allowUnscoped = false;
        return $this;
    }

    public function distinct(): static
    {
        $this->qb_distinct = true;
        return $this;
    }

    public function groupBy(string|array $columns): static
    {
        foreach ((array)$columns as $col) {
            $this->qb_groupBy[] = $this->validateIdentifier((string)$col);
        }
        return $this;
    }

    public function having(string $column, string $operator, mixed $value): static
    {
        $safeCol = preg_match('/^[a-zA-Z_]+\([a-zA-Z0-9_.*]+\)$/', trim($column))
            ? trim($column)
            : $this->validateIdentifier($column);
        $safeOp = $this->validateOperator($operator);
        $this->qb_having[] = "{$safeCol} {$safeOp} ?";
        $this->qb_havingParams[] = $value;
        return $this;
    }

    public function select(string|array $columns = '*'): static
    {
        if (is_array($columns)) {
            $this->qb_select = implode(', ', $columns);
        } else {
            $this->qb_select = $columns;
        }
        return $this;
    }

    public function getTable(): string
    {
        return $this->qb_table;
    }

    public function hasWhereClauses(): bool
    {
        return !empty($this->qb_where);
    }

    public function exportWhere(): array
    {
        return [
            'sql'    => !empty($this->qb_where) ? implode(' AND ', $this->qb_where) : '',
            'params' => $this->qb_params,
        ];
    }

    public function allowUnscoped(): static
    {
        $this->qb_allowUnscoped = true;
        return $this;
    }

    public function join(string $table, string $first, string $operator, string $second, string $type = 'INNER'): static
    {
        $table = $this->validateIdentifier($table);
        $first = $this->validateIdentifier($first);
        $operator = $this->validateOperator($operator);
        $second = $this->validateIdentifier($second);
        $joinType = in_array(strtoupper($type), ['INNER', 'LEFT', 'RIGHT'], true) ? strtoupper($type) : 'INNER';

        $this->qb_joins[] = "{$joinType} JOIN {$table} ON {$first} {$operator} {$second}";
        return $this;
    }

    public function leftJoin(string $table, string $first, string $operator, string $second): static
    {
        return $this->join($table, $first, $operator, $second, 'LEFT');
    }

    public function where(string|callable $column, mixed $operator = null, mixed $value = null): static
    {
        // Support nested grouped WHERE closures: ->where(fn($q) => $q->where('a', 1)->orWhere('b', 2))
        if (is_callable($column) && !is_string($column)) {
            $nested = new static($this->dbh, $this->connectionName);
            $nested->qb_table = $this->qb_table;
            $column($nested);
            $exported = $nested->exportWhere();
            if ($exported['sql'] !== '') {
                $this->qb_where[] = '(' . $exported['sql'] . ')';
                foreach ($exported['params'] as $p) {
                    $this->qb_params[] = $p;
                }
            }
            return $this;
        }

        if (func_num_args() === 1) {
            $this->qb_where[] = $column;
            return $this;
        }

        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }

        $safeCol = $this->validateIdentifier($column);
        $safeOp = $this->validateOperator((string)$operator);

        $this->qb_where[] = "{$safeCol} {$safeOp} ?";
        $this->qb_params[] = $value;
        return $this;
    }

    public function orWhere(string $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }

        $safeCol = $this->validateIdentifier($column);
        $safeOp = $this->validateOperator((string)$operator);
        $clause = "{$safeCol} {$safeOp} ?";

        if (empty($this->qb_where)) {
            $this->qb_where[] = $clause;
        } else {
            $last = array_pop($this->qb_where);
            $this->qb_where[] = "({$last} OR {$clause})";
        }
        $this->qb_params[] = $value;
        return $this;
    }

    public function whereIn(string $column, array $values): static
    {
        $safeCol = $this->validateIdentifier($column);
        if (empty($values)) {
            $this->qb_where[] = '1 = 0';
            return $this;
        }
        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $this->qb_where[] = "{$safeCol} IN ({$placeholders})";
        foreach ($values as $val) {
            $this->qb_params[] = $val;
        }
        return $this;
    }

    public function whereNull(string $column): static
    {
        $safeCol = $this->validateIdentifier($column);
        $this->qb_where[] = "{$safeCol} IS NULL";
        return $this;
    }

    public function whereNotNull(string $column): static
    {
        $safeCol = $this->validateIdentifier($column);
        $this->qb_where[] = "{$safeCol} IS NOT NULL";
        return $this;
    }

    public function whereRaw(string $sql, array $params = []): static
    {
        $this->qb_where[] = $sql;
        foreach ($params as $param) {
            $this->qb_params[] = $param;
        }
        return $this;
    }

    public function orWhereRaw(string $sql, array $params = []): static
    {
        if (empty($this->qb_where)) {
            $this->qb_where[] = $sql;
        } else {
            $last = array_pop($this->qb_where);
            $this->qb_where[] = "({$last} OR {$sql})";
        }
        foreach ($params as $param) {
            $this->qb_params[] = $param;
        }
        return $this;
    }

    public function orderBy(string $column, string $direction = 'ASC'): static
    {
        $safeCol = $this->validateIdentifier($column);
        $safeDir = strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC';
        $this->qb_order = " ORDER BY {$safeCol} {$safeDir}";
        return $this;
    }

    public function limit(int $limit, int $offset = 0): static
    {
        $limit = max(0, (int)$limit);
        $offset = max(0, (int)$offset);
        $this->qb_limit = $offset > 0 ? " LIMIT {$limit} OFFSET {$offset}" : " LIMIT {$limit}";
        return $this;
    }

    public function get(): array
    {
        $distinct = $this->qb_distinct ? 'DISTINCT ' : '';
        $sql = "SELECT {$distinct}{$this->qb_select} FROM {$this->qb_table}";
        if (!empty($this->qb_joins)) {
            $sql .= ' ' . implode(' ', $this->qb_joins);
        }
        if (!empty($this->qb_where)) {
            $sql .= ' WHERE ' . implode(' AND ', $this->qb_where);
        }
        if (!empty($this->qb_groupBy)) {
            $sql .= ' GROUP BY ' . implode(', ', $this->qb_groupBy);
        }
        if (!empty($this->qb_having)) {
            $sql .= ' HAVING ' . implode(' AND ', $this->qb_having);
        }
        $sql .= $this->qb_order . $this->qb_limit;

        $this->query($sql);
        $allParams = array_merge($this->qb_params, $this->qb_havingParams);
        foreach ($allParams as $index => $value) {
            $this->bind($index + 1, $value);
        }
        return $this->resultSet();
    }

    /**
     * High-speed bulk multi-row INSERT inside a single prepared statement.
     */
    public function insertBatch(array $rows): bool
    {
        if (empty($rows)) {
            return true;
        }
        $first = reset($rows);
        if (!is_array($first) || empty($first)) {
            throw new \InvalidArgumentException('insertBatch expects a non-empty list of associative arrays.');
        }

        $columns = array_keys($first);
        $safeCols = array_map(fn($c) => $this->validateIdentifier((string)$c), $columns);
        $rowPlaceholder = '(' . implode(', ', array_fill(0, count($safeCols), '?')) . ')';
        $allPlaceholders = implode(', ', array_fill(0, count($rows), $rowPlaceholder));

        $sql = "INSERT INTO {$this->qb_table} (" . implode(', ', $safeCols) . ") VALUES {$allPlaceholders}";
        $this->query($sql);

        $i = 1;
        foreach ($rows as $row) {
            foreach ($columns as $col) {
                $this->bind($i++, $row[$col] ?? null);
            }
        }
        return $this->execute();
    }

    protected function aggregate(string $fn, string $column): float|int|null
    {
        $safeCol = $column === '*' ? '*' : $this->validateIdentifier($column);
        $sql = "SELECT {$fn}({$safeCol}) as aggregate FROM {$this->qb_table}";
        if (!empty($this->qb_joins)) {
            $sql .= ' ' . implode(' ', $this->qb_joins);
        }
        if (!empty($this->qb_where)) {
            $sql .= ' WHERE ' . implode(' AND ', $this->qb_where);
        }
        $this->query($sql);
        foreach ($this->qb_params as $index => $value) {
            $this->bind($index + 1, $value);
        }
        $res = $this->single();
        $val = $res['aggregate'] ?? null;
        if ($val === null) {
            return null;
        }
        return str_contains((string)$val, '.') ? (float)$val : (int)$val;
    }

    public function sum(string $column): float|int
    {
        return $this->aggregate('SUM', $column) ?? 0;
    }

    public function avg(string $column): float
    {
        return (float)($this->aggregate('AVG', $column) ?? 0.0);
    }

    public function min(string $column): float|int|null
    {
        return $this->aggregate('MIN', $column);
    }

    public function max(string $column): float|int|null
    {
        return $this->aggregate('MAX', $column);
    }

    public function first(): ?array
    {
        $this->limit(1);
        $result = $this->get();
        return !empty($result) ? $result[0] : null;
    }

    public function insert(array $data): bool
    {
        if (empty($data)) {
            throw new \InvalidArgumentException('Cannot insert empty data.');
        }

        $safeKeys = [];
        foreach (array_keys($data) as $key) {
            $safeKeys[] = $this->validateIdentifier((string)$key);
        }

        $fields = implode(', ', $safeKeys);
        $placeholders = implode(', ', array_fill(0, count($safeKeys), '?'));

        $sql = "INSERT INTO {$this->qb_table} ({$fields}) VALUES ({$placeholders})";
        $this->query($sql);

        $i = 1;
        foreach ($data as $value) {
            $this->bind($i++, $value);
        }

        return $this->execute();
    }

    public function update(array $data): bool
    {
        if (empty($data)) {
            return false;
        }

        if (empty($this->qb_where) && !$this->qb_allowUnscoped) {
            throw new \LogicException(
                "Refusing to execute unscoped UPDATE on table '{$this->qb_table}' without a WHERE clause. Call allowUnscoped() explicitly if intentional."
            );
        }

        $setFields = [];
        foreach (array_keys($data) as $key) {
            $safeKey = $this->validateIdentifier((string)$key);
            $setFields[] = "{$safeKey} = ?";
        }
        $setClause = implode(', ', $setFields);

        $sql = "UPDATE {$this->qb_table} SET {$setClause}";
        if (!empty($this->qb_where)) {
            $sql .= ' WHERE ' . implode(' AND ', $this->qb_where);
        }

        $this->query($sql);

        $i = 1;
        foreach ($data as $value) {
            $this->bind($i++, $value);
        }
        foreach ($this->qb_params as $value) {
            $this->bind($i++, $value);
        }

        return $this->execute();
    }

    public function delete(): bool
    {
        if (empty($this->qb_where) && !$this->qb_allowUnscoped) {
            throw new \LogicException(
                "Refusing to execute unscoped DELETE on table '{$this->qb_table}' without a WHERE clause. Call allowUnscoped() explicitly if intentional."
            );
        }

        $sql = "DELETE FROM {$this->qb_table}";
        if (!empty($this->qb_where)) {
            $sql .= ' WHERE ' . implode(' AND ', $this->qb_where);
        }

        $this->query($sql);

        $i = 1;
        foreach ($this->qb_params as $value) {
            $this->bind($i++, $value);
        }

        return $this->execute();
    }

    public function count(): int
    {
        $sql = "SELECT COUNT(*) as aggregate FROM {$this->qb_table}";
        if (!empty($this->qb_joins)) {
            $sql .= ' ' . implode(' ', $this->qb_joins);
        }
        if (!empty($this->qb_where)) {
            $sql .= ' WHERE ' . implode(' AND ', $this->qb_where);
        }
        $this->query($sql);
        foreach ($this->qb_params as $index => $value) {
            $this->bind($index + 1, $value);
        }
        $res = $this->single();
        return (int)($res['aggregate'] ?? 0);
    }

    public function paginate(int $perPage = 15, string $pageName = 'page', ?int $page = null): Paginator
    {
        $perPage = max(1, $perPage);
        $page = $page ?: (int)($_GET[$pageName] ?? 1);
        $page = max(1, $page);

        $total = $this->count();
        $offset = ($page - 1) * $perPage;
        $this->limit($perPage, $offset);

        $items = $this->get();

        return new Paginator($items, $total, $perPage, $page, $pageName);
    }
}

class Paginator implements \ArrayAccess, \IteratorAggregate, \Countable
{
    public array $items;
    public int $total;
    public int $perPage;
    public int $currentPage;
    public int $lastPage;
    public string $pageName;

    public function __construct(array $items, int $total, int $perPage = 15, int $currentPage = 1, string $pageName = 'page')
    {
        $this->items = $items;
        $this->total = max(0, $total);
        $this->perPage = max(1, $perPage);
        $this->currentPage = max(1, $currentPage);
        $this->lastPage = (int) max(1, ceil($this->total / $this->perPage));
        $this->pageName = $pageName;
    }

    public function items(): array { return $this->items; }
    public function total(): int { return $this->total; }
    public function perPage(): int { return $this->perPage; }
    public function currentPage(): int { return $this->currentPage; }
    public function lastPage(): int { return $this->lastPage; }

    public function previousPageUrl(): ?string
    {
        return $this->currentPage > 1 ? $this->url($this->currentPage - 1) : null;
    }

    public function nextPageUrl(): ?string
    {
        return $this->currentPage < $this->lastPage ? $this->url($this->currentPage + 1) : null;
    }

    public function links(): string
    {
        if ($this->lastPage <= 1) {
            return '';
        }

        $html = '<nav aria-label="Page navigation"><ul class="pagination mb-0">';

        if ($this->currentPage <= 1) {
            $html .= '<li class="page-item disabled"><span class="page-link">&laquo;</span></li>';
        } else {
            $html .= '<li class="page-item"><a class="page-link" href="' . htmlspecialchars($this->url($this->currentPage - 1), ENT_QUOTES, 'UTF-8') . '">&laquo;</a></li>';
        }

        for ($i = 1; $i <= $this->lastPage; $i++) {
            if ($i === $this->currentPage) {
                $html .= '<li class="page-item active"><span class="page-link">' . $i . '</span></li>';
            } else {
                $html .= '<li class="page-item"><a class="page-link" href="' . htmlspecialchars($this->url($i), ENT_QUOTES, 'UTF-8') . '">' . $i . '</a></li>';
            }
        }

        if ($this->currentPage >= $this->lastPage) {
            $html .= '<li class="page-item disabled"><span class="page-link">&raquo;</span></li>';
        } else {
            $html .= '<li class="page-item"><a class="page-link" href="' . htmlspecialchars($this->url($this->currentPage + 1), ENT_QUOTES, 'UTF-8') . '">&raquo;</a></li>';
        }

        $html .= '</ul></nav>';
        return $html;
    }

    public function url(int $page): string
    {
        $params = $_GET;
        $params[$this->pageName] = $page;
        $baseUrl = strtok($_SERVER['REQUEST_URI'] ?? '/', '?') ?: '/';
        return $baseUrl . '?' . http_build_query($params);
    }

    public function getIterator(): \Traversable { return new \ArrayIterator($this->items); }
    public function count(): int { return count($this->items); }
    public function offsetExists($offset): bool { return isset($this->items[$offset]); }
    #[\ReturnTypeWillChange]
    public function offsetGet($offset): mixed { return $this->items[$offset] ?? null; }
    public function offsetSet($offset, $value): void { $this->items[$offset] = $value; }
    public function offsetUnset($offset): void { unset($this->items[$offset]); }

    public function toArray(): array
    {
        return [
            'data'         => $this->items,
            'total'        => $this->total,
            'per_page'     => $this->perPage,
            'current_page' => $this->currentPage,
            'last_page'    => $this->lastPage,
        ];
    }
}
