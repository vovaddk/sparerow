<?php

declare(strict_types=1);

namespace Sparerow;

/** Finds which tables point at a table: real foreign keys, what WordPress knows only in code, and naming habits. */
final class Relations
{
    /** @var array<string, list<Edge>>|null */
    private ?array $foreign = null;

    /** @var array<string, array<string, string>>|null column names and types by table */
    private ?array $columns = null;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<Edge> */
    public function of(string $table): array
    {
        $edges = [...$this->foreignKeys()[$table] ?? [], ...$this->wordpress($table)];
        $known = [];
        foreach ($edges as $edge) {
            $known[$edge->child . '.' . implode(',', array_keys($edge->on))] = true;
        }
        foreach ([...$this->polymorphic($table), ...$this->byName($table)] as $edge) {
            if (!isset($known[$edge->child . '.' . implode(',', array_keys($edge->on))])) {
                $edges[] = $edge;
            }
        }

        return $edges;
    }

    /** @return list<string> columns of the table that foreign keys point at */
    public function referencedColumns(string $table): array
    {
        $columns = [];
        foreach ($this->foreignKeys()[$table] ?? [] as $edge) {
            array_push($columns, ...array_values($edge->on));
        }

        return array_values(array_unique($columns));
    }

    /** @return list<string> tables of other databases whose rows go or change together with rows of this table */
    public function fromOtherDatabases(string $table): array
    {
        return array_column($this->db->rows("SELECT DISTINCT CONCAT(k.TABLE_SCHEMA, '.', k.TABLE_NAME)
            FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r
              ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
            WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.TABLE_SCHEMA <> DATABASE() AND k.REFERENCED_TABLE_NAME = ?
              AND r.DELETE_RULE IN ('CASCADE', 'SET NULL')", [$table]), 0);
    }

    /** @return array<string, list<Edge>> */
    private function foreignKeys(): array
    {
        if ($this->foreign !== null) {
            return $this->foreign;
        }
        $sql = 'SELECT k.CONSTRAINT_NAME, k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r
              ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
            WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_SCHEMA = DATABASE()
            ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION';
        $groups = [];
        foreach ($this->db->rows($sql) as [$name, $child, $column, $parent, $parentColumn, $rule]) {
            $groups["{$child}|{$name}"]['parent'] = (string) $parent;
            $groups["{$child}|{$name}"]['child'] = (string) $child;
            $groups["{$child}|{$name}"]['rule'] = (string) $rule;
            $groups["{$child}|{$name}"]['on'][(string) $column] = (string) $parentColumn;
        }
        $this->foreign = [];
        foreach ($groups as $g) {
            $rule = in_array($g['rule'], ['CASCADE', 'SET NULL'], true) ? $g['rule'] : 'RESTRICT';
            $id = $g['child'] . '.' . implode(',', array_keys($g['on']));
            $this->foreign[$g['parent']][] = new Edge($id, $g['parent'], $g['child'], $g['on'], 'foreign key', $rule);
        }

        return $this->foreign;
    }

    /** @return list<Edge> */
    private function wordpress(string $table): array
    {
        if (!$this->db->isWordPress($table)) {
            return [];
        }
        $prefix = (string) $this->db->prefixOf($table);
        // child, child column, parent column, owned, filter, written by people
        $map = [
            'posts' => [
                ['postmeta', 'post_id', 'ID', true],
                ['comments', 'comment_post_ID', 'ID', true, '1 = 1', true],
                ['term_relationships', 'object_id', 'ID', true],
                ['icl_translations', 'element_id', 'ID', true, "c.element_type LIKE 'post\\_%'"],
                ['posts', 'post_parent', 'ID', false],
                ['wc_product_meta_lookup', 'product_id', 'ID', true],
                ['wc_product_attributes_lookup', 'product_id', 'ID', true],
                ['wc_order_product_lookup', 'product_id', 'ID', false],
                ['woocommerce_order_items', 'order_id', 'ID', true],
                ['wc_order_stats', 'order_id', 'ID', true],
            ],
            'comments' => [
                ['commentmeta', 'comment_id', 'comment_ID', true],
                ['comments', 'comment_parent', 'comment_ID', false],
            ],
            'terms' => [
                ['termmeta', 'term_id', 'term_id', true],
                ['term_taxonomy', 'term_id', 'term_id', true],
            ],
            'term_taxonomy' => [
                ['term_relationships', 'term_taxonomy_id', 'term_taxonomy_id', true],
                ['icl_translations', 'element_id', 'term_taxonomy_id', true, "c.element_type LIKE 'tax\\_%'"],
                ['term_taxonomy', 'parent', 'term_id', false],
            ],
            'users' => [
                ['usermeta', 'user_id', 'ID', true],
                ['posts', 'post_author', 'ID', false],
                ['comments', 'user_id', 'ID', false],
                ['wc_orders', 'customer_id', 'ID', false],
            ],
            'wc_orders' => [
                ['wc_orders_meta', 'order_id', 'id', true],
                ['wc_order_addresses', 'order_id', 'id', true],
                ['wc_order_operational_data', 'order_id', 'id', true],
                ['woocommerce_order_items', 'order_id', 'id', true],
                ['wc_order_stats', 'order_id', 'id', true],
                ['wc_order_product_lookup', 'order_id', 'id', true],
                ['wc_orders', 'parent_order_id', 'id', false],
                ['comments', 'comment_post_ID', 'id', true, "c.comment_type = 'order_note'"],
            ],
            'woocommerce_order_items' => [
                ['woocommerce_order_itemmeta', 'order_item_id', 'order_item_id', true],
            ],
        ];
        $edges = [];
        $bare = substr($table, strlen($prefix));
        // The users of a multisite are shared by all its sites.
        $sites = $bare === 'users' ? array_filter($this->db->sites(), static fn (string $s) => str_starts_with($s, $prefix)) : [$prefix];
        foreach ($map[$bare] ?? [] as $row) {
            foreach ($sites as $site) {
                $child = $site . $row[0];
                if ($this->db->has($child) && isset($this->columns()[$child][$row[1]])) {
                    $edges[] = new Edge("{$child}.{$row[1]}", $table, $child, [$row[1] => $row[2]], 'WordPress', 'NONE', $row[3], $row[4] ?? '1 = 1', $row[5] ?? false);
                }
            }
        }

        return $edges;
    }

    /** Pairs such as commentable_type and commentable_id. @return list<Edge> */
    private function polymorphic(string $table): array
    {
        $key = $this->db->table($table)->key;
        if (count($key) !== 1) {
            return [];
        }
        $edges = [];
        foreach ($this->columns() as $child => $columns) {
            foreach ($columns as $column => $_) {
                $base = str_ends_with($column, '_type') ? substr($column, 0, -5) : null;
                if ($base === null || !isset($columns[$base . '_id']) || !$this->db->has($child)) {
                    continue;
                }
                $name = Table::quote($column);
                foreach ($this->db->rows("SELECT DISTINCT {$name} FROM " . Table::quote($child) . " WHERE {$name} IS NOT NULL LIMIT 200") as [$type]) {
                    if (in_array($this->bare($table), self::tablesFor((string) $type), true)) {
                        $edges[] = new Edge("{$child}.{$base}_id", $table, $child, [$base . '_id' => $key[0]], 'polymorphic', 'NONE', false, "c.{$name} = " . $this->db->pdo->quote((string) $type));
                    }
                }
            }
        }

        return $edges;
    }

    /** A column such as customer_id with no foreign key behind it. @return list<Edge> */
    private function byName(string $table): array
    {
        $key = $this->db->table($table)->key;
        if (count($key) !== 1) {
            return [];
        }
        $column = self::singular($this->bare($table)) . '_id';
        $edges = [];
        foreach ($this->columns() as $child => $columns) {
            // Every site of a multisite has its own ids.
            if (isset($columns[$column]) && $this->db->has($child) && $this->db->prefixOf($child) === $this->db->prefixOf($table)) {
                $edges[] = new Edge("{$child}.{$column}", $table, $child, [$column => $key[0]], 'column name');
            }
        }

        return $edges;
    }

    /** @return array<string, array<string, string>> */
    private function columns(): array
    {
        if ($this->columns === null) {
            $this->columns = [];
            foreach ($this->db->rows('SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION') as [$table, $column, $type]) {
                $this->columns[(string) $table][(string) $column] = strtolower((string) $type);
            }
        }

        return $this->columns;
    }

    private function bare(string $table): string
    {
        return substr($table, strlen((string) $this->db->prefixOf($table)));
    }

    /** @return list<string> table names a morph type may stand for */
    private static function tablesFor(string $type): array
    {
        $class = substr($type, (int) strrpos('\\' . $type, '\\'));
        $snake = strtolower((string) preg_replace('/(?<!^)(?=[A-Z])/', '_', $class));

        return [$snake, $snake . 's', $snake . 'es', (string) preg_replace('/y$/', 'ies', $snake)];
    }

    private static function singular(string $word): string
    {
        return match (true) {
            str_ends_with($word, 'ies') => substr($word, 0, -3) . 'y',
            (bool) preg_match('/(ss|sh|ch|x|z)es$/', $word) => substr($word, 0, -2),
            str_ends_with($word, 's') && !str_ends_with($word, 'ss') => substr($word, 0, -1),
            default => $word,
        };
    }
}
