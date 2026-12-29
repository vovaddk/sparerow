<?php

declare(strict_types=1);

namespace Sparerow;

/** Which language a row is in, and which rows are translations of each other. */
final class Languages
{
    private function __construct(
        private readonly Database $db,
        private readonly Table $table,
        public readonly string $source,
        private readonly string $sql,
        private readonly ?string $groupSql,
    ) {
    }

    public static function find(Database $db, Table $table): ?self
    {
        $prefix = $db->prefixOf($table->name);
        $bare = $prefix !== null ? substr($table->name, strlen($prefix)) : null;
        $q = static fn (string $name) => Table::quote($prefix . $name);
        if ($bare !== null && $db->has($prefix . 'icl_translations') && in_array($bare, ['posts', 'term_taxonomy'], true)) {
            $kind = $bare === 'posts' ? 'post' : 'tax';
            $from = "FROM {$q('icl_translations')} l WHERE l.element_type LIKE '{$kind}\\_%' AND l.element_id IN (%s)";

            return new self($db, $table, 'WPML', "SELECT l.element_id, l.language_code {$from}", "SELECT s.trid, s.element_id FROM {$q('icl_translations')} s WHERE s.element_id IS NOT NULL AND s.trid IN (SELECT l.trid {$from})");
        }
        if ($bare === 'posts' && $db->has($prefix . 'term_taxonomy')
            && $db->value("SELECT 1 FROM {$q('term_taxonomy')} WHERE taxonomy = 'language' LIMIT 1") !== null) {
            $by = static fn (string $taxonomy, string $select) => "SELECT {$select} FROM {$q('term_relationships')} r
                JOIN {$q('term_taxonomy')} x ON x.term_taxonomy_id = r.term_taxonomy_id AND x.taxonomy = '{$taxonomy}'
                JOIN {$q('terms')} t ON t.term_id = x.term_id WHERE r.object_id IN (%s)";

            return new self($db, $table, 'Polylang', $by('language', 'r.object_id, t.slug'), "SELECT g.term_taxonomy_id, g.object_id
                FROM {$q('term_relationships')} g WHERE g.term_taxonomy_id IN (" . $by('post_translations', 'r.term_taxonomy_id') . ')');
        }
        foreach ($table->columns as $column) {
            if (preg_match('/^(locale|lang|language|language_code|lang_code|locale_code)$/i', $column) && count($table->key) === 1) {
                $key = $table->readable($table->key[0]);

                return new self($db, $table, "column {$column}", "SELECT {$key}, " . Table::quote($column) . " FROM {$table->sql()} WHERE " . Table::quote($table->key[0]) . ' IN (%s)', null);
            }
        }

        return null;
    }

    /**
     * @param list<list<string>> $keys
     * @return array<string, string> language by row id, only for rows that have one
     */
    public function of(array $keys): array
    {
        $languages = [];
        foreach ($this->ask($this->sql, $keys) as [$key, $language]) {
            $languages[Table::id([(string) $key])] = (string) $language;
        }

        return $languages;
    }

    /**
     * Rows outside the set that are translations of rows inside it.
     *
     * @param list<list<string>> $keys
     */
    public function siblingsLeft(array $keys): int
    {
        if ($this->groupSql === null) {
            return 0;
        }
        $inside = array_fill_keys(array_map(Table::id(...), $keys), true);
        $outside = [];
        foreach ($this->ask($this->groupSql, $keys) as [, $key]) {
            $id = Table::id([(string) $key]);
            if (!isset($inside[$id])) {
                $outside[$id] = true;
            }
        }

        return count($outside);
    }

    /**
     * @param list<list<string>> $keys
     * @return list<list<?string>>
     */
    private function ask(string $sql, array $keys): array
    {
        $rows = [];
        $one = $this->table->writable($this->table->key[0]);
        foreach (array_chunk(array_column($keys, 0), 500) as $chunk) {
            // Not sprintf: the SQL holds LIKE patterns with percent signs.
            $filled = str_replace('(%s)', '(' . implode(', ', array_fill(0, count($chunk), $one)) . ')', $sql);
            array_push($rows, ...$this->db->rows($filled, $chunk));
        }

        return $rows;
    }
}
