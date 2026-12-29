<?php

declare(strict_types=1);

namespace Sparerow;

final class Database
{
    public readonly \PDO $pdo;

    /** @var array<string, Table> */
    private array $tables = [];

    /** @var array<string, string>|null engine by table name */
    private ?array $names = null;

    /** @var list<string>|null table prefixes of the WordPress sites in this database */
    private ?array $sites = null;

    /** The zone in which a plain client on this server would read NOW() and TIMESTAMP columns. */
    public readonly string $zone;

    private ?int $room = null;

    private const STRICT = 'STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO,NO_ENGINE_SUBSTITUTION';

    public function __construct(public readonly Source $source)
    {
        $this->pdo = $source->open();
        // Strict, so that a value that does not fit stops the change instead of being cut.
        // Zero dates stay legal, because WordPress tables are full of them.
        $this->pdo->exec("SET SESSION sql_mode = '" . self::STRICT . "'");
        $this->zone = (string) $this->value('SELECT @@session.time_zone');
        // UTC has no repeated hour, so a TIMESTAMP survives the trip there and back.
        $this->pdo->exec("SET SESSION time_zone = '+00:00'");
        $this->pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        if ($this->value("SELECT MD5('a')") === null) {
            throw Fail::error('This server has MD5() turned off, and the fingerprints need it.');
        }
    }

    /** @param list<?string> $bind */
    public function run(string $sql, array $bind = []): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($bind);

        return $statement;
    }

    /**
     * @param list<?string> $bind
     * @return list<list<?string>>
     */
    public function rows(string $sql, array $bind = []): array
    {
        return $this->run($sql, $bind)->fetchAll(\PDO::FETCH_NUM);
    }

    /** @param list<?string> $bind */
    public function value(string $sql, array $bind = []): ?string
    {
        $value = $this->run($sql, $bind)->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    public function keyHoldsTime(Table $table): bool
    {
        return in_array('timestamp', array_map(static fn (string $c) => $table->types[$c], $table->key), true);
    }

    /** How many bytes of values fit in one statement. Escaping can double them. */
    public function room(): int
    {
        return $this->room ??= max(1, intdiv((int) $this->value('SELECT @@max_allowed_packet'), 3));
    }

    /**
     * Runs a condition or an expression written by a person, with the clock that person's own client would use.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function inServerZone(Table $table, callable $work): mixed
    {
        // Keys are always read in UTC. When the key itself is a TIMESTAMP, everything has to stay there.
        if ($this->keyHoldsTime($table)) {
            return $work();
        }
        $this->run('SET SESSION time_zone = ?', [$this->zone]);
        try {
            return $work();
        } finally {
            $this->pdo->exec("SET SESSION time_zone = '+00:00'");
        }
    }

    /**
     * Old rows can hold values that strict mode refuses, such as an ENUM that is empty. Only for writing back
     * copied rows, which are compared with the copy afterwards.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function lenient(callable $work): mixed
    {
        $this->pdo->exec("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO,NO_ENGINE_SUBSTITUTION'");
        try {
            return $work();
        } finally {
            $this->pdo->exec("SET SESSION sql_mode = '" . self::STRICT . "'");
        }
    }

    /** @return list<string> */
    public function sites(): array
    {
        if ($this->sites === null) {
            $this->sites = [];
            foreach (array_keys($this->names()) as $name) {
                $prefix = str_ends_with((string) $name, 'posts') ? substr((string) $name, 0, -5) : null;
                if ($prefix !== null && $this->has($prefix . 'postmeta') && $this->has($prefix . 'options') && $this->has($prefix . 'term_taxonomy')) {
                    $this->sites[] = $prefix;
                }
            }
        }

        return $this->sites;
    }

    /** The prefix of a table: from the WordPress tables around it, or from the settings. */
    public function prefixOf(string $table): ?string
    {
        // The longest one, because wp_2_posts of a multisite also starts with wp_.
        $found = null;
        foreach ($this->sites() as $prefix) {
            if (str_starts_with($table, $prefix) && ($found === null || strlen($prefix) > strlen($found))) {
                $found = $prefix;
            }
        }
        $given = $this->source->prefix;

        return $found ?? ($given !== null && str_starts_with($table, $given) ? $given : null);
    }

    public function isWordPress(string $table): bool
    {
        return in_array($this->prefixOf($table), $this->sites(), true);
    }

    /** What must not change between the plan and the run. */
    public function identity(): string
    {
        return implode(' / ', [$this->value('SELECT @@hostname'), $this->value('SELECT @@port'), $this->value('SELECT DATABASE()')]);
    }

    public function isMariaDb(): bool
    {
        return stripos((string) $this->value('SELECT VERSION()'), 'mariadb') !== false;
    }

    /** @return array<string, string> engine by table name */
    public function names(): array
    {
        if ($this->names === null) {
            $this->names = [];
            foreach ($this->rows("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME") as [$name, $engine]) {
                $this->names[(string) $name] = (string) $engine;
            }
        }

        return $this->names;
    }

    public function has(string $table): bool
    {
        return isset($this->names()[$table]);
    }

    public function table(string $name): Table
    {
        if (isset($this->tables[$name])) {
            return $this->tables[$name];
        }
        if (!$this->has($name)) {
            throw Fail::error("There is no table {$name} in {$this->source->database}.");
        }
        $columns = $types = $key = $selfUpdating = $unsigned = $definition = [];
        $sql = 'SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, EXTRA, GENERATION_EXPRESSION, CHARACTER_SET_NAME
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION';
        foreach ($this->rows($sql, [$name]) as [$column, $type, $full, $extra, $generated, $charset]) {
            // MySQL writes int where MariaDB writes int(11), and '' where MariaDB writes NULL.
            $definition[] = [$column, preg_replace('/^(\w*int|year)\(\d+\)/', '$1', (string) $full), $charset, (string) $generated];
            if ((string) $generated !== '') {
                continue;
            }
            $type = strtolower((string) $type);
            if (in_array($type, ['geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection', 'geomcollection', 'vector'], true)) {
                throw Fail::error("{$name}.{$column} is a {$type} column. Sparerow cannot copy that type exactly, so it will not touch this table.");
            }
            $columns[] = (string) $column;
            $types[(string) $column] = $type;
            if (stripos((string) $full, 'unsigned') !== false) {
                $unsigned[] = (string) $column;
            }
            if (stripos((string) $extra, 'on update') !== false) {
                $selfUpdating[] = (string) $column;
            }
        }
        $sql = "SELECT COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX";
        foreach ($this->rows($sql, [$name]) as [$column]) {
            $key[] = (string) $column;
        }
        if ($key === []) {
            throw Fail::error("Table {$name} has no primary key, so its rows cannot be told apart. Add a key first, or take a full dump and work without Sparerow.");
        }
        if (array_diff($key, $columns) !== []) {
            throw Fail::error("The primary key of {$name} uses a generated column, which is not supported.");
        }

        return $this->tables[$name] = new Table($name, $columns, $types, $key, $selfUpdating, $this->names()[$name], sha1(json_encode($definition, JSON_THROW_ON_ERROR)), $unsigned);
    }

    /**
     * Current rows for the given keys, by row id. With $lock they stay locked until the transaction ends.
     *
     * @param list<list<string>> $keys
     * @return array<string, list<?string>>
     */
    public function fetch(Table $table, array $keys, bool $lock = false): array
    {
        $found = [];
        foreach (array_chunk($keys, 200) as $chunk) {
            $asked = array_fill_keys(array_map(Table::id(...), $chunk), true);
            $sql = "SELECT {$table->selectList()} FROM {$table->sql()} WHERE {$table->whereKeys(count($chunk))}" . ($lock ? ' FOR UPDATE' : '');
            foreach ($this->rows($sql, array_merge(...$chunk)) as $row) {
                $id = Table::id($table->keyOf($row));
                if (!isset($asked[$id])) {
                    throw Fail::stopped("The server answered with row {$id} of {$table->name}, which nobody asked for. Its key looks equal to another one, so Sparerow will not touch this table.");
                }
                $found[$id] = $row;
            }
        }

        return $found;
    }

    /** @return array{int, string} row count and combined fingerprint (8 bytes) of a whole table */
    public function fingerprint(Table $table): array
    {
        // HEX, because PHP has no unsigned 64-bit numbers.
        [$row] = $this->rows("SELECT COUNT(*), LPAD(HEX(BIT_XOR({$table->fingerprint()})), 16, '0') FROM {$table->sql()}");

        return [(int) $row[0], (string) hex2bin((string) $row[1])];
    }

    /**
     * @param list<list<string>> $keys
     * @return array{int, string} the same for some rows of the table
     */
    public function fingerprintOf(Table $table, array $keys): array
    {
        $count = 0;
        $all = str_repeat("\0", 8);
        foreach (array_chunk($keys, 500) as $chunk) {
            $sql = "SELECT COUNT(*), LPAD(HEX(BIT_XOR({$table->fingerprint()})), 16, '0') FROM {$table->sql()} WHERE {$table->whereKeys(count($chunk))}";
            [$row] = $this->rows($sql, array_merge(...$chunk));
            $count += (int) $row[0];
            $all ^= (string) hex2bin((string) $row[1]);
        }

        return [$count, $all];
    }

    /** @param list<list<?string>> $rows */
    public function insert(Table $table, array $rows, ?string $into = null): void
    {
        $into ??= $table->sql();
        $columns = implode(', ', array_map(Table::quote(...), $table->columns));
        $values = '(' . implode(', ', array_map($table->writable(...), $table->columns)) . ')';
        $this->run("INSERT INTO {$into} ({$columns}) VALUES " . implode(', ', array_fill(0, count($rows), $values)), array_merge(...$rows));
    }

    /**
     * Gives several rows the same new values.
     *
     * @param list<list<string>> $keys
     * @param array<int, ?string> $values by position of the column
     */
    public function update(Table $table, array $keys, array $values): void
    {
        $set = [];
        foreach (array_keys($values) as $i) {
            $set[] = Table::quote($table->columns[$i]) . ' = ' . $table->writable($table->columns[$i]);
        }
        $this->run("UPDATE {$table->sql()} SET " . implode(', ', $set) . " WHERE {$table->whereKeys(count($keys))}", [...array_values($values), ...array_merge(...$keys)]);
    }
}
