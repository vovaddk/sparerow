<?php

declare(strict_types=1);

namespace Sparerow;

/**
 * One table, and the only place that knows how to read and write its values without loss.
 * A row is a list of strings and nulls in the order of $columns.
 */
final class Table
{
    /** Columns whose values are not shown, because the report ends up in a chat. */
    private const PRIVATE = '/mail|phone|pass|token|secret|address|first_name|last_name|full_name|surname|birth|iban|card|account|ssn|tax_?id|salary|login|(^|_)dob($|_)|(^|_)ip($|_)|(^|_)key($|_)/i';

    /**
     * @param list<string> $columns       writable columns
     * @param array<string, string> $types data type by column
     * @param list<string> $key           primary key columns
     * @param list<string> $selfUpdating  columns the server changes on every UPDATE
     * @param list<string> $unsigned      whole-number columns without a sign
     */
    public function __construct(
        public readonly string $name,
        public readonly array $columns,
        public readonly array $types,
        public readonly array $key,
        public readonly array $selfUpdating,
        public readonly string $engine,
        public readonly string $schemaHash,
        public readonly array $unsigned = [],
    ) {
    }

    public static function quote(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    public function sql(): string
    {
        return self::quote($this->name);
    }

    public function readable(string $column, string $alias = ''): string
    {
        $name = ($alias === '' ? '' : $alias . '.') . self::quote($column);

        return match (true) {
            $this->isBinary($column) => "HEX({$name})",
            $this->types[$column] === 'bit' => "CAST({$name} AS UNSIGNED)",
            // A FLOAT prints as six digits. As a DOUBLE it prints in full.
            $this->types[$column] === 'float' => "({$name} + 0e0)",
            default => $name,
        };
    }

    public function writable(string $column): string
    {
        return match (true) {
            $this->isBinary($column) => 'UNHEX(?)',
            $this->types[$column] === 'bit' => 'CAST(? AS UNSIGNED)',
            // The server can compare a quoted number as a DOUBLE, and then ids above 2^53 match their neighbours.
            $this->isInteger($column) => in_array($column, $this->unsigned, true) ? 'CAST(? AS UNSIGNED)' : 'CAST(? AS SIGNED)',
            default => '?',
        };
    }

    /**
     * An expression that sorts and compares in the same way. ENUM and SET sort by position and compare as text.
     *
     * @return array{string, string} for the column and for a bound value
     */
    public function sortable(string $column): array
    {
        return in_array($this->types[$column], ['enum', 'set'], true)
            ? ['HEX(CONVERT(' . self::quote($column) . ' USING utf8mb4))', 'HEX(CONVERT(? USING utf8mb4))']
            : [self::quote($column), $this->writable($column)];
    }

    /** The placeholder for a value written by a person in the spec. */
    public function literal(string $column): string
    {
        // Without the cast, a BIT column would take the character "7" as the number 55.
        return $this->types[$column] === 'bit' ? 'CAST(? AS UNSIGNED)' : '?';
    }

    public function isBinary(string $column): bool
    {
        return (bool) preg_match('/binary$|blob$/', $this->types[$column]);
    }

    public function isInteger(string $column): bool
    {
        return (bool) preg_match('/int$/', $this->types[$column]);
    }

    /** A stored value as text that PHP can look into, or null when the column holds no text. */
    public function text(string $column, ?string $value): ?string
    {
        return match (true) {
            $value === null => null,
            $this->isBinary($column) => (string) hex2bin($value),
            (bool) preg_match('/char$|text$/', $this->types[$column]) => $value,
            default => null,
        };
    }

    public function selectList(string $alias = ''): string
    {
        return implode(', ', array_map(fn (string $c) => $this->readable($c, $alias), $this->columns));
    }

    public function keyList(string $alias = ''): string
    {
        return implode(', ', array_map(fn (string $c) => $this->readable($c, $alias), $this->key));
    }

    /** A condition for $count keys. Bind the keys flattened. */
    public function whereKeys(int $count, string $alias = ''): string
    {
        $prefix = $alias === '' ? '' : $alias . '.';
        $names = implode(', ', array_map(static fn (string $c) => $prefix . self::quote($c), $this->key));
        $one = '(' . implode(', ', array_map($this->writable(...), $this->key)) . ')';

        return "({$names}) IN (" . implode(', ', array_fill(0, $count, $one)) . ')';
    }

    /**
     * @param list<?string> $row
     * @return list<string>
     */
    public function keyOf(array $row): array
    {
        return array_map(fn (string $c) => (string) $row[array_search($c, $this->columns, true)], $this->key);
    }

    /**
     * Reads the result of an SQL expression in the same form as a stored value of the column.
     */
    public function readableExpression(string $column, string $expression): string
    {
        return match (true) {
            $this->isBinary($column) => "HEX({$expression})",
            $this->types[$column] === 'bit' => "CAST({$expression} AS UNSIGNED)",
            $this->types[$column] === 'float' => "({$expression} + 0e0)",
            default => $expression,
        };
    }

    /** One number for a whole row, computed by the server. Rows combine with BIT_XOR. */
    public function fingerprint(string $alias = ''): string
    {
        $prefix = $alias === '' ? '' : $alias . '.';
        $parts = array_map(static fn (string $c) => "IFNULL(MD5({$prefix}" . self::quote($c) . "), '-')", $this->columns);

        return "CAST(CONV(LEFT(MD5(CONCAT_WS('#', " . implode(', ', $parts) . ')), 16), 16, 10) AS UNSIGNED)';
    }

    /**
     * The same rows except the columns the server changes by itself.
     *
     * @param list<?string> $row
     * @return list<?string>
     */
    public function comparable(array $row): array
    {
        foreach ($this->selfUpdating as $column) {
            $row[array_search($column, $this->columns, true)] = null;
        }

        return $row;
    }

    /**
     * The same row with JSON in one spelling. MySQL keeps 1.10 in JSON as a DECIMAL when an SQL function made it,
     * and gives it back as 1.1 after the trip through text.
     *
     * @param list<?string> $row
     * @return list<?string>
     */
    public function settled(array $row): array
    {
        foreach ($this->columns as $i => $column) {
            if ($this->types[$column] === 'json' && $row[$i] !== null) {
                $row[$i] = json_encode(json_decode($row[$i], false, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR);
            }
        }

        return $row;
    }

    public function isPrivate(string $column): bool
    {
        // In a table with mail addresses or phones, "name" is the name of a person.
        return preg_match(self::PRIVATE, $column)
            || (preg_match('/name$/i', $column) && preg_grep('/mail|phone/i', $this->columns) !== []);
    }

    /**
     * A key as it may be printed.
     *
     * @param list<string> $key
     * @return list<string>
     */
    public function shown(array $key): array
    {
        return array_map(fn (string $value, string $column) => $this->isPrivate($column) ? '(hidden)' : $value, $key, $this->key);
    }

    /** @param list<?string> $row */
    public static function hash(array $row): string
    {
        return sha1(json_encode($row, JSON_THROW_ON_ERROR));
    }

    /** @param list<string> $key */
    public static function id(array $key): string
    {
        return json_encode($key, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
