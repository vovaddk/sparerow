<?php

declare(strict_types=1);

namespace Sparerow;

/** Works out what a change would touch and what could go wrong. Only reads. */
final class Planner
{
    /** @var list<array{id: string, level: string, message: string}> */
    private array $findings = [];

    private readonly Relations $relations;

    public function __construct(private readonly Database $db, private readonly Spec $spec, private readonly int $maxRows)
    {
        $this->relations = new Relations($db);
    }

    /** @return array<string, mixed> */
    public function plan(): array
    {
        $this->db->pdo->exec('START TRANSACTION READ ONLY');
        try {
            return $this->analyse();
        } finally {
            $this->db->pdo->exec('ROLLBACK');
        }
    }

    /** @return array<string, mixed> */
    private function analyse(): array
    {
        $table = $this->db->table($this->spec->table);
        $languages = Languages::find($this->db, $table);
        [$keys, $dedupe] = $this->select($table, $languages);
        $matched = count($keys);
        $total = (int) $this->db->value("SELECT COUNT(*) FROM {$table->sql()}");
        if ($this->spec->expect !== null && $this->spec->expect !== $matched) {
            $this->find('expect', 'stop', "You expected {$this->spec->expect} rows, but the condition matches {$matched}. Find out why before going on.");
        }
        if ($matched === 0) {
            $this->find('empty', 'stop', 'No row matches, so there is nothing to do.');
        } elseif ($matched === $total) {
            $this->find('whole-table', 'block', "This takes in every row of {$table->name} ({$total}).");
        } elseif ($total >= 20 && $matched * 2 >= $total) {
            $this->find('large-share', 'warn', sprintf('This takes in %d of %d rows of %s (%d%%).', $matched, $total, $table->name, (int) round($matched * 100 / $total)));
        }
        if ($matched > $this->maxRows) {
            $this->find('too-many', 'stop', "{$matched} rows are more than the limit of {$this->maxRows} for one transaction. Split the change with a narrower \"where\", or raise --max-rows.");
        }
        $this->languageFindings($table, $languages, $keys);

        $changes = null;
        $affected = ['delete' => [], 'null' => [], 'order' => [$table->name], 'related' => []];
        if ($this->spec->action === 'update') {
            $changes = $this->changes($table, $keys);
            $keys = $changes['keys'];
            if ($matched > 0 && $keys === []) {
                $this->find('empty', 'stop', 'Every matching row already has these values.');
            }
        } elseif ($matched <= $this->maxRows) {
            $affected = $this->affected($keys, true);
        }
        $this->tableFindings($affected);

        foreach (array_diff(array_keys($this->spec->related), ['*'], array_column($affected['related'], 'id')) as $id) {
            $this->find("unused:{$id}", 'warn', "The spec decides about \"{$id}\", but no rows are linked that way. Is the name right?");
        }
        $watched = [];
        foreach ($this->spec->watch as $name => $where) {
            $other = $this->db->table($name);
            $watched[$name] = $where === null ? null : $this->matching($other, $where);
        }
        $clock = $this->clock($table);
        foreach (array_keys($this->spec->accept) as $id) {
            if (!in_array($id, array_column($this->findings, 'id'), true)) {
                $this->find("accept:{$id}", 'warn', "The spec accepts \"{$id}\", but there is no such finding.");
            }
        }

        return [
            'keys' => $keys,
            'targetHash' => bin2hex($this->db->fingerprintOf($table, $keys)[1]),
            'counts' => ['matched' => $matched, 'table' => $total, 'unchanged' => $matched - count($keys)],
            'breakdown' => $this->breakdown($table, $keys, $languages),
            'samples' => $changes['samples'] ?? $this->samples($table, $keys),
            'dedupe' => $dedupe,
            'clock' => $clock,
            'affected' => $affected,
            'watched' => $watched,
            'findings' => $this->findings,
        ];
    }

    /** @return list<list<string>> the rows the spec chooses at this moment */
    public function selected(): array
    {
        $table = $this->db->table($this->spec->table);

        return $this->select($table, Languages::find($this->db, $table))[0];
    }

    /** @return array{list<list<string>>, array<string, mixed>|null} */
    private function select(Table $table, ?Languages $languages): array
    {
        return $this->spec->dedupe !== null ? $this->duplicates($table, $languages) : [$this->matching($table, $this->spec->where), null];
    }

    /** @return list<list<string>> */
    private function matching(Table $table, string $where): array
    {
        /** @var list<list<string>> */
        return $this->db->inServerZone($table, fn () => $this->db->rows("SELECT {$table->keyList()} FROM {$table->sql()} WHERE ({$where})"));
    }

    /** Which clock the condition was read with, when that can matter. */
    private function clock(Table $table): ?string
    {
        $text = $this->spec->where . ' ' . implode(' ', $this->spec->setSql);
        if (!in_array('timestamp', $table->types, true) && !preg_match('/\b(NOW|CURDATE|CURTIME|CURRENT_\w+|SYSDATE|LOCALTIME\w*|UNIX_TIMESTAMP|FROM_UNIXTIME)\b/i', $text)) {
            return null;
        }

        if ($this->db->keyHoldsTime($table) && !in_array($this->db->value("SELECT REPLACE(?, 'SYSTEM', @@system_time_zone)", [$this->db->zone]), ['+00:00', 'UTC'], true)) {
            $this->find('clock', 'block', "The key of {$table->name} contains a TIMESTAMP, so times in the condition are read as UTC and not in the zone of the server ({$this->db->zone}). Write them in UTC.");
        }

        return $this->db->inServerZone($table, fn () => $this->db->value("SELECT CONCAT(NOW(), ' (time zone ', @@session.time_zone, ')')"));
    }

    /**
     * Everything that goes or changes together with the given rows.
     *
     * @param list<list<string>> $keys
     * @return array{delete: array<string, list<list<string>>>, null: array<string, list<array{key: list<string>, columns: list<string>}>>, order: list<string>, related: list<array<string, mixed>>}
     */
    public function affected(array $keys, bool $report = false): array
    {
        $external = $this->spec->action === 'external';
        $target = $this->spec->table;
        $delete = [$target => []];
        foreach ($keys as $key) {
            $delete[$target][Table::id($key)] = $key;
        }
        $null = $links = [];
        $queue = [[$target, array_values($delete[$target])]];
        while ($queue !== []) {
            [$parent, $parentKeys] = array_shift($queue);
            foreach ($this->relations->of($parent) as $edge) {
                $children = $this->children($edge, $parentKeys);
                $children = array_diff_key($children, $delete[$edge->child] ?? []);
                if ($children === []) {
                    continue;
                }
                $choice = match (true) {
                    $edge->rule === 'CASCADE' => 'delete',
                    $edge->rule === 'SET NULL' => ($this->spec->related[$edge->id] ?? null) === 'delete' ? 'delete' : 'null',
                    // The command decides here, so everything that belongs to a row counts as linked to it.
                    $external => $edge->owned ? 'delete' : 'linked',
                    default => $this->spec->related[$edge->id] ?? ($edge->owned && !$edge->written ? $this->spec->related['*'] ?? null : null),
                };
                $links[$edge->id]['edge'] = $edge;
                $links[$edge->id]['choice'] = $choice;
                $links[$edge->id]['ids'] = ($links[$edge->id]['ids'] ?? []) + $children;
                if ($choice === 'delete') {
                    $delete[$edge->child] = ($delete[$edge->child] ?? []) + $children;
                    $queue[] = [$edge->child, array_values($children)];
                } elseif ($choice === 'null') {
                    foreach ($children as $id => $key) {
                        $null[$edge->child][$id]['key'] = $key;
                        $null[$edge->child][$id]['columns'] = array_values(array_unique([...$null[$edge->child][$id]['columns'] ?? [], ...array_keys($edge->on)]));
                    }
                }
                if (array_sum(array_map(count(...), $delete)) + array_sum(array_map(count(...), $null)) > $this->maxRows) {
                    throw Fail::blocked("Together with related rows this touches more than {$this->maxRows} rows. Split the change with a narrower \"where\", or raise --max-rows.");
                }
            }
        }
        $related = [];
        foreach ($links as $id => $link) {
            $gone = $delete[$link['edge']->child] ?? [];
            $rows = $link['choice'] === 'delete' ? $link['ids'] : array_diff_key($link['ids'], $gone);
            if ($rows === []) {
                continue;
            }
            $related[] = [
                'id' => $id,
                'table' => $link['edge']->child,
                'column' => implode(',', array_keys($link['edge']->on)),
                'source' => $link['edge']->source,
                'rule' => $link['edge']->rule,
                'choice' => $link['choice'],
                'rows' => count($rows),
                'keys' => $external && $link['choice'] === 'linked' ? array_values($rows) : [],
            ];
            if ($report && !$external) {
                if ($link['edge']->rule === 'CASCADE' && ($this->spec->related[$id] ?? null) === 'keep') {
                    $this->find("related:{$id}", 'stop', count($rows) . " rows of {$link['edge']->child} cannot be kept: the foreign key deletes them together with their parents.");
                }
                $this->relatedFinding($id, $link['edge'], $link['choice'], count($rows));
            }
        }
        foreach ($null as $table => $rows) {
            $null[$table] = array_diff_key($rows, $delete[$table] ?? []);
        }

        return [
            'delete' => array_map(array_values(...), array_filter($delete)),
            'null' => array_map(array_values(...), array_filter($null)),
            'order' => $this->childrenFirst(array_values(array_unique([$target, ...array_keys(array_filter($delete)), ...array_keys(array_filter($null))]))),
            'related' => $related,
        ];
    }

    /**
     * So that no foreign key is ever left pointing at nothing.
     *
     * @param list<string> $tables
     * @return list<string>
     */
    private function childrenFirst(array $tables): array
    {
        $order = $seen = [];
        $visit = function (string $table) use (&$visit, &$order, &$seen, $tables): void {
            if (isset($seen[$table])) {
                return;
            }
            $seen[$table] = true;
            foreach ($this->relations->of($table) as $edge) {
                if (in_array($edge->child, $tables, true)) {
                    $visit($edge->child);
                }
            }
            $order[] = $table;
        };
        array_map($visit, $tables);

        return $order;
    }

    /**
     * @param list<list<string>> $keys
     * @return array<string, list<string>>
     */
    private function children(Edge $edge, array $keys): array
    {
        $parent = $this->db->table($edge->parent);
        $child = $this->db->table($edge->child);
        $on = [];
        foreach ($edge->on as $childColumn => $parentColumn) {
            $on[] = 'c.' . Table::quote($childColumn) . ' = p.' . Table::quote($parentColumn);
        }
        $found = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            $sql = "SELECT DISTINCT {$child->keyList('c')} FROM {$parent->sql()} p JOIN {$child->sql()} c ON " . implode(' AND ', $on)
                . " WHERE {$parent->whereKeys(count($chunk), 'p')} AND ({$edge->filter})";
            foreach ($this->db->rows($sql, array_merge(...$chunk)) as $key) {
                /** @var list<string> $key */
                $found[Table::id($key)] = $key;
            }
        }

        return $found;
    }

    /**
     * @param list<string> $columns
     * @param list<list<list<string>>> $groups keys of rows that are not the same
     * @return list<string> the columns that make the difference
     */
    private function differing(Table $table, array $columns, array $groups): array
    {
        $found = [];
        foreach ($groups as $keys) {
            $rows = [];
            foreach (array_chunk($keys, 200) as $chunk) {
                $rows += $this->db->fetch($table, $chunk);
            }
            foreach ($columns as $column) {
                $values = array_column($rows, (int) array_search($column, $table->columns, true));
                if (count(array_unique(array_map(static fn (?string $v) => $v === null ? '-' : "={$v}", $values))) > 1) {
                    $found[$column] = true;
                }
            }
        }

        return array_keys($found);
    }

    private function relatedFinding(string $id, Edge $edge, ?string $choice, int $rows): void
    {
        if ($edge->rule === 'RESTRICT' && $choice !== 'delete') {
            $this->find("related:{$id}", 'stop', "{$rows} rows of {$edge->child} point here through a foreign key, and the database will refuse to leave them behind. Delete them too (\"related\": {\"{$id}\": \"delete\"}) or leave their parents out.");
        } elseif ($choice === null) {
            $hint = $edge->written ? ' People wrote these rows, so "*" does not cover them. When the parent is a duplicate, first move them to the row that stays, with an "update" of their own.' : ($edge->owned ? " These rows belong to their parent, so \"*\": \"delete\" covers them." : '');
            $this->find("related:{$id}", 'decide', "{$rows} rows of {$edge->child} point at rows that would be deleted ({$edge->source}). Decide in \"related\": {\"{$id}\": \"delete\" or \"keep\"}.{$hint}");
        } elseif ($choice === 'keep') {
            $this->find("orphans:{$id}", 'warn', "{$rows} rows of {$edge->child} stay and will point at nothing.");
        }
    }

    /**
     * @return array{list<list<string>>, array<string, mixed>}
     */
    private function duplicates(Table $table, ?Languages $languages): array
    {
        $rule = $this->spec->dedupe ?? throw new \LogicException();
        if (count($table->key) !== 1) {
            throw Fail::error("{$table->name} has a primary key of several columns. Use \"where\" instead of \"dedupe\".");
        }
        $byLanguage = in_array('@language', $rule['by'], true);
        if ($byLanguage && $languages === null) {
            throw Fail::error("\"@language\" needs a language for each row, and {$table->name} has none that Sparerow knows (WPML, Polylang or a locale column).");
        }
        $by = array_values(array_diff($rule['by'], ['@language']));
        $compare = $rule['compare'] ?? array_values(array_filter($table->columns, fn (string $c) => !in_array($c, [...$table->key, ...$by, ...$table->selfUpdating], true)
            && !preg_match('/(_at|_date|_gmt|_modified|guid|slug|post_name|uuid|menu_order|comment_count)$/', $c)));
        foreach ([...$by, ...$compare] as $column) {
            if (!in_array($column, $table->columns, true)) {
                throw Fail::error("{$table->name} has no column {$column}.");
            }
        }
        if ($by === []) {
            throw Fail::error('"dedupe" needs at least one real column in "by".');
        }
        $names = implode(', ', array_map(Table::quote(...), $by));
        $key = Table::quote($table->key[0]);
        $same = implode(' AND ', array_map(static fn (string $c) => 't.' . Table::quote($c) . ' <=> g.' . Table::quote($c), $by));
        $values = implode(', ', array_map(fn (string $c) => $table->readable($c, 't'), $by));
        $content = $compare === [] ? "''" : "MD5(CONCAT_WS('#', " . implode(', ', array_map(static fn (string $c) => 'IFNULL(MD5(t.' . Table::quote($c) . "), '-')", $compare)) . '))';
        $scope = "SELECT {$key} FROM {$table->sql()} WHERE ({$this->spec->where})";
        $rows = $this->db->inServerZone($table, fn () => $this->db->rows("SELECT g.first_key, {$table->keyList('t')}, {$content}, {$values}
            FROM {$table->sql()} t
            JOIN (SELECT {$names}, MIN({$key}) AS first_key FROM {$table->sql()} WHERE ({$this->spec->where}) GROUP BY {$names} HAVING COUNT(*) > 1) g ON {$same}
            WHERE t.{$key} IN ({$scope}) ORDER BY g.first_key, t.{$key}"));

        $language = $languages === null ? [] : $languages->of(array_map(static fn (array $r) => [(string) $r[1]], $rows));
        $groups = [];
        foreach ($rows as $row) {
            $key = [(string) $row[1]];
            $parts = [$row[0]];
            if ($rule['exact']) {
                $parts[] = array_slice($row, 3);
            }
            if ($byLanguage) {
                $parts[] = $language[Table::id($key)] ?? '';
            }
            $groups[json_encode($parts, JSON_THROW_ON_ERROR)][] = ['key' => $key, 'content' => $row[2], 'by' => array_slice($row, 3)];
        }
        $groups = array_filter($groups, static fn (array $g) => count($g) > 1);
        $losers = $kept = [];
        $mixed = $loose = $empty = 0;
        $different = [];
        foreach ($groups as $group) {
            $keep = $rule['keep'] === 'lowest' ? array_shift($group) : array_pop($group);
            $all = [$keep, ...$group];
            $kept[] = $keep['key'];
            array_push($losers, ...array_column($group, 'key'));
            $mixed += count(array_unique(array_map(static fn (array $m) => $language[Table::id($m['key'])] ?? '', $all))) > 1 ? 1 : 0;
            if (count(array_unique(array_column($all, 'content'))) > 1) {
                $different[] = array_column($all, 'key');
            }
            $loose += count(array_unique(array_map(static fn (array $m) => Table::hash($m['by']), $all))) > 1 ? 1 : 0;
            $empty += array_filter($keep['by'], static fn (?string $v) => $v === null || trim($v) === '') !== [] ? 1 : 0;
        }
        $of = 'of ' . count($groups) . ' groups';
        if ($mixed > 0) {
            $this->find('dedupe-languages', 'block', "{$mixed} {$of} hold rows in different languages ({$languages?->source}). Those are translations, not duplicates. Add \"@language\" to \"by\".");
        }
        if ($different !== []) {
            $columns = $this->differing($table, $compare, array_slice($different, 0, 50));
            $this->find('dedupe-content', 'block', count($different) . " {$of} hold rows that differ in " . implode(', ', $columns) . ' (first: ' . implode(' and ', array_map(fn (array $k) => implode(',', $table->shown($k)), $different[0])) . '). Look at them before you call them duplicates.');
        }
        if ($loose > 0) {
            $this->find('dedupe-collation', 'block', "{$loose} {$of} are equal only because the database ignores case or accents (it can treat \"и\" and \"й\" as one letter). Set \"exact\": true to compare exactly.");
        }
        if ($empty > 0) {
            $this->find('dedupe-empty', 'block', "{$empty} {$of} are \"equal\" because a value is empty. Empty values do not make rows duplicates.");
        }

        return [$losers, ['groups' => count($groups), 'keep' => $rule['keep'], 'mixedLanguages' => $mixed, 'differentContent' => count($different), 'kept' => $kept, 'keptHash' => bin2hex($this->db->fingerprintOf($table, $kept)[1])]];
    }

    /** @param list<list<string>> $keys */
    private function languageFindings(Table $table, ?Languages $languages, array $keys): void
    {
        if ($languages === null || $keys === [] || count($keys) > $this->maxRows) {
            return;
        }
        $found = array_count_values($languages->of($keys));
        arsort($found);
        if (count($found) > 1) {
            $list = implode(', ', array_map(static fn (string|int $l, int $n) => "{$l}: {$n}", array_keys($found), $found));
            $this->find('languages', 'block', "The rows are in several languages ({$languages->source}): {$list}. Make sure every language is meant.");
        }
        if ($this->spec->action !== 'update' && ($left = $languages->siblingsLeft($keys)) > 0) {
            $this->find('translations', 'warn', "{$left} rows that are translations of these rows stay ({$languages->source}).");
        }
    }

    /** @param array<string, mixed> $affected */
    private function tableFindings(array $affected): void
    {
        $external = $this->spec->action === 'external';
        foreach ($affected['order'] as $name) {
            $this->db->table($name);
            if (!$external && strcasecmp($this->db->names()[$name], 'InnoDB') !== 0) {
                $this->find("engine:{$name}", 'stop', "{$name} uses {$this->db->names()[$name]}, which has no transactions, so a stopped change could not be rolled back. Use \"action\": \"external\", or convert the table to InnoDB.");
            }
        }
        foreach ($this->spec->action === 'update' ? [] : array_keys($affected['delete']) as $name) {
            foreach ($this->relations->fromOtherDatabases((string) $name) as $child) {
                $this->find("database:{$child}", $external ? 'block' : 'stop', "{$child} is in another database and has a foreign key to {$name}, so its rows are deleted or changed together with these. Sparerow cannot copy them.");
            }
        }
        $sql = 'SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()';
        $copied = [...$affected['order'], ...array_column($affected['related'], 'table'), ...array_keys($this->spec->watch)];
        foreach ($this->db->rows($sql) as [$trigger, $event, $table]) {
            if ($external && in_array($table, $copied, true)) {
                $this->find("trigger:{$trigger}", 'warn', "Trigger {$trigger} runs on every {$event} on {$table}, also when undo writes rows back. What it writes to tables outside this plan is in no copy.");
            }
            $deletes = $this->spec->action === 'delete' && isset($affected['delete'][$table]);
            $updates = isset($affected['null'][$table]) || ($this->spec->action === 'update' && $table === $this->spec->table);
            if (!$external && (($deletes && $event !== 'UPDATE') || ($updates && $event === 'UPDATE'))) {
                $this->find("trigger:{$trigger}", 'block', "Trigger {$trigger} runs on every {$event} on {$table}. What it writes elsewhere is not in the snapshot, and undo fires triggers too.");
            }
        }
    }

    /**
     * @param list<list<string>> $keys
     * @return array{keys: list<list<string>>, samples: list<array<string, mixed>>}
     */
    private function changes(Table $table, array $keys): array
    {
        $columns = [...array_keys($this->spec->set), ...array_keys($this->spec->setSql)];
        foreach ($columns as $column) {
            if (!in_array($column, $table->columns, true)) {
                throw Fail::error("{$table->name} has no column {$column} that can be written.");
            }
            if (in_array($column, [...$table->key, ...$this->relations->referencedColumns($table->name)], true)) {
                throw Fail::blocked("{$column} is a key that other rows can point at. Sparerow does not change keys.");
            }
        }
        [$select, $bind] = $this->newValues($table, $columns);
        $before = implode(', ', array_map($table->readable(...), $columns));
        $changed = $samples = $broken = [];
        foreach (array_chunk($keys, 200) as $chunk) {
            $sql = "SELECT {$table->keyList()}, {$before}, {$select} FROM {$table->sql()} WHERE {$table->whereKeys(count($chunk))}";
            $rows = $this->db->inServerZone($table, fn () => $this->db->rows($sql, [...$bind, ...array_merge(...$chunk)]));
            $asked = array_fill_keys(array_map(Table::id(...), $chunk), true);
            foreach ($rows as $row) {
                /** @var list<string> $key */
                $key = array_slice($row, 0, count($table->key));
                unset($asked[Table::id($key)]);
                $old = array_slice($row, count($table->key), count($columns));
                $new = array_slice($row, count($table->key) + count($columns));
                if ($old === $new) {
                    continue;
                }
                $changed[] = $key;
                foreach ($columns as $i => $column) {
                    if ($old[$i] === $new[$i]) {
                        continue;
                    }
                    if (($from = $table->text($column, $old[$i])) !== null && ($to = $table->text($column, $new[$i])) !== null) {
                        $format = Formats::broken($from, $to);
                        if ($format !== null) {
                            $broken[$format][$column][] = implode(',', $table->shown($key));
                        }
                    }
                    if (count($samples) < 5) {
                        $samples[] = ['key' => implode(',', $table->shown($key)), 'column' => $column, ...$this->excerpt($table, $column, $old[$i], $new[$i])];
                    }
                }
            }
            if ($asked !== []) {
                throw Fail::stopped('The server did not find ' . count($asked) . " rows of {$table->name} by their own keys, so Sparerow will not touch this table.");
            }
        }
        foreach ($broken as $format => $byColumn) {
            foreach ($byColumn as $column => $ids) {
                $what = $format === 'serialized' ? 'PHP serialized data, which stores the length of every string' : 'JSON';
                $this->find("{$format}:{$column}", 'stop', count($ids) . " values of {$column} are {$what}, and this change breaks them (first: " . implode('; ', array_slice($ids, 0, 5)) . '). Use a tool that understands the format, such as wp search-replace, with "action": "external".');
            }
        }

        return ['keys' => $changed, 'samples' => $samples];
    }

    /**
     * @param list<string> $columns
     * @return array{string, list<?string>}
     */
    public function newValues(Table $table, array $columns): array
    {
        $select = $bind = [];
        foreach ($columns as $column) {
            if (array_key_exists($column, $this->spec->set)) {
                $select[] = $table->readableExpression($column, $table->literal($column));
                $bind[] = $this->spec->set[$column];
            } else {
                $select[] = $table->readableExpression($column, "({$this->spec->setSql[$column]})");
            }
        }

        return [implode(', ', $select), $bind];
    }

    /**
     * @param list<list<string>> $keys
     * @return array<string, array<string, int>>
     */
    private function breakdown(Table $table, array $keys, ?Languages $languages): array
    {
        $result = [];
        if ($languages !== null) {
            $found = $languages->of($keys);
            $result['language'] = array_count_values($found) + (count($found) < count($keys) ? ['none' => count($keys) - count($found)] : []);
        }
        foreach ($table->columns as $column) {
            if (!preg_match('/(^|_)(status|type|state|kind|role|category|channel|country)$/i', $column) || $table->isPrivate($column) || $table->isBinary($column)) {
                continue;
            }
            $counts = [];
            foreach (array_chunk($keys, 500) as $chunk) {
                $name = Table::quote($column);
                foreach ($this->db->rows("SELECT {$name}, COUNT(*) FROM {$table->sql()} WHERE {$table->whereKeys(count($chunk))} GROUP BY {$name}", array_merge(...$chunk)) as [$value, $count]) {
                    $value = $value === null ? 'NULL' : ($value === '' ? '(empty)' : $value);
                    $counts[$value] = ($counts[$value] ?? 0) + (int) $count;
                }
            }
            arsort($counts);
            if ($counts !== [] && count($counts) <= 30) {
                $result[$column] = array_slice($counts, 0, 8, true);
            }
        }

        return $result;
    }

    /**
     * @param list<list<string>> $keys
     * @return list<array<string, string>>
     */
    private function samples(Table $table, array $keys): array
    {
        $columns = array_values(array_filter($table->columns, fn (string $c) => preg_match('/title|name|slug|status|type|number|sku|code|total|created|date$/i', $c)
            && !$table->isPrivate($c) && !$table->isBinary($c) && !in_array($c, $table->key, true)));
        // Spread over the whole set: the first five rows are often alike.
        $step = max(1, intdiv(count($keys), 5));
        $some = [];
        for ($i = 0; $i < count($keys) && count($some) < 5; $i += $step) {
            $some[] = $keys[$i];
        }
        $samples = [];
        foreach ($some === [] ? [] : $this->db->fetch($table, $some) as $row) {
            $sample = ['key' => implode(',', $table->shown($table->keyOf($row)))];
            foreach (array_slice($columns, 0, 6) as $column) {
                $sample[$column] = self::cut((string) ($row[array_search($column, $table->columns, true)] ?? 'NULL'), 60);
            }
            $samples[] = $sample;
        }

        return $samples;
    }

    /** @return array{before: string, after: string} */
    private function excerpt(Table $table, string $column, ?string $old, ?string $new): array
    {
        if ($table->isPrivate($column)) {
            return ['before' => '(hidden)', 'after' => '(hidden)'];
        }
        $from = 0;
        if ($old !== null && $new !== null) {
            $from = strspn($old ^ $new, "\0");
            $from = max(0, $from - 20);
            while ($from > 0 && (ord($old[$from] ?? 'a') & 0xC0) === 0x80) {
                $from--;
            }
        }
        $show = static fn (?string $v) => $v === null ? 'NULL' : ($from > 0 ? '…' : '') . self::cut(substr($v, $from), 80);

        return ['before' => $show($old), 'after' => $show($new)];
    }

    private static function cut(string $value, int $length): string
    {
        $value = (string) preg_replace('/\s+/u', ' ', $value);

        return preg_match('/^.{' . $length . '}(?=.)/us', $value, $m) ? $m[0] . '…' : $value;
    }

    private function find(string $id, string $level, string $message): void
    {
        if (in_array($level, ['block'], true) && isset($this->spec->accept[$id])) {
            $level = 'accepted';
            $message .= " Accepted: {$this->spec->accept[$id]}";
        }
        $this->findings[] = ['id' => $id, 'level' => $level, 'message' => $message];
    }
}
