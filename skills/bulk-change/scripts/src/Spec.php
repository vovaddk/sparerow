<?php

declare(strict_types=1);

namespace Sparerow;

/** The request, as written in the spec file. */
final class Spec
{
    /**
     * @param array<string, ?string> $set
     * @param array<string, string> $setSql
     * @param array{by: list<string>, keep: string, compare: list<string>|null, exact: bool}|null $dedupe
     * @param array<string, string> $related
     * @param array<string, string> $accept
     * @param array<string, ?string> $watch condition for the rows that should change, by table
     */
    private function __construct(
        public readonly string $title,
        public readonly string $table,
        public readonly string $action,
        public readonly string $where,
        public readonly array $set,
        public readonly array $setSql,
        public readonly ?array $dedupe,
        public readonly ?int $expect,
        public readonly array $related,
        public readonly array $accept,
        public readonly array $watch,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function from(array $data): self
    {
        $allowed = ['title', 'table', 'action', 'where', 'set', 'set_sql', 'dedupe', 'expect', 'related', 'accept', 'watch'];
        if (($unknown = array_diff(array_keys($data), $allowed)) !== []) {
            throw Fail::error('Unknown spec fields: ' . implode(', ', $unknown) . '. Allowed: ' . implode(', ', $allowed) . '.');
        }
        foreach (['title', 'table', 'action'] as $field) {
            if (!is_string($data[$field] ?? null) || trim($data[$field]) === '') {
                throw Fail::error("The spec needs \"{$field}\".");
            }
        }
        $action = $data['action'];
        if (!in_array($action, ['delete', 'update', 'external'], true)) {
            throw Fail::error('"action" must be delete, update or external.');
        }
        $where = $data['where'] ?? null;
        $dedupe = $data['dedupe'] ?? null;
        if ($where === null && $dedupe === null) {
            throw Fail::error('The spec needs "where" or "dedupe". To mean every row, write "where": "1 = 1".');
        }
        if ($where !== null && (!is_string($where) || trim($where) === '')) {
            throw Fail::error('"where" must be a non-empty SQL condition.');
        }
        $set = self::strings($data, 'set', true);
        $setSql = self::strings($data, 'set_sql');
        if (($action === 'update') !== ($set !== [] || $setSql !== [])) {
            throw Fail::error('"set" or "set_sql" is needed for update, and only for update.');
        }
        if (array_intersect_key($set, $setSql) !== []) {
            throw Fail::error('A column can be in "set" or in "set_sql", not in both.');
        }
        if ($dedupe !== null) {
            if (!is_array($dedupe) || !is_array($dedupe['by'] ?? null) || $dedupe['by'] === []) {
                throw Fail::error('"dedupe" needs "by": the columns that make two rows duplicates.');
            }
            if (($unknown = array_diff(array_keys($dedupe), ['by', 'keep', 'compare', 'exact'])) !== []) {
                throw Fail::error('Unknown dedupe fields: ' . implode(', ', $unknown) . '.');
            }
            $dedupe = ['by' => array_values(array_map(strval(...), $dedupe['by'])), 'keep' => $dedupe['keep'] ?? 'lowest', 'compare' => $dedupe['compare'] ?? null, 'exact' => (bool) ($dedupe['exact'] ?? false)];
            if (!in_array($dedupe['keep'], ['lowest', 'highest'], true)) {
                throw Fail::error('"keep" must be lowest or highest: which primary key stays in each group.');
            }
        }
        $related = self::strings($data, 'related');
        foreach ($related as $edge => $choice) {
            if (!in_array($choice, ['delete', 'keep'], true)) {
                throw Fail::error("\"related\": the choice for {$edge} must be delete or keep.");
            }
        }
        foreach ($accept = self::strings($data, 'accept') as $finding => $reason) {
            if (strlen(trim($reason)) < 10) {
                throw Fail::error("\"accept\": say in a sentence why {$finding} is fine here.");
            }
        }
        $watch = $data['watch'] ?? [];
        if (!is_array($watch)) {
            throw Fail::error('"watch" must be a list of tables, or an object with a condition for each table.');
        }
        $watch = array_is_list($watch) ? array_fill_keys(array_map(strval(...), $watch), null) : self::strings($data, 'watch', true);
        if ($watch !== [] && $action !== 'external') {
            throw Fail::error('"watch" is only for external.');
        }
        if (isset($data['expect']) && !is_int($data['expect'])) {
            throw Fail::error('"expect" must be a whole number.');
        }

        return new self(trim($data['title']), $data['table'], $action, $where ?? '1 = 1', $set, $setSql, $dedupe, $data['expect'] ?? null, $related, $accept, $watch);
    }

    /** @return array<string, mixed> the same data, ready for from() */
    public function toArray(): array
    {
        return array_filter([
            'title' => $this->title,
            'table' => $this->table,
            'action' => $this->action,
            'where' => $this->where,
            'dedupe' => $this->dedupe,
            'expect' => $this->expect,
        ], static fn ($v) => $v !== null) + ['set' => $this->set, 'set_sql' => $this->setSql, 'related' => $this->related, 'accept' => $this->accept, 'watch' => $this->watch];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, ($nullable is true ? ?string : string)>
     */
    private static function strings(array $data, string $field, bool $nullable = false): array
    {
        $map = $data[$field] ?? [];
        if (!is_array($map) || ($map !== [] && array_is_list($map))) {
            throw Fail::error("\"{$field}\" must be an object.");
        }
        foreach ($map as $name => $value) {
            if (is_int($value) || is_float($value)) {
                $map[$name] = (string) $value;
            } elseif (is_bool($value)) {
                $map[$name] = $value ? '1' : '0';
            } elseif (!is_string($value) && !($nullable && $value === null)) {
                throw Fail::error("\"{$field}\": the value of {$name} must be text or a number.");
            }
        }

        return $map;
    }
}
