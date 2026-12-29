<?php

declare(strict_types=1);

namespace Sparerow;

/** Takes the snapshot, makes the change, proves it and takes it back. */
final class Runner
{
    private const CHUNK = 200;

    /** @var array<string, array{int, string}> count and fingerprint of each table before the change */
    private array $before = [];

    /** Something was written in this transaction. */
    private bool $wrote = false;

    /** @param array<string, mixed> $plan */
    public function __construct(private readonly Database $db, private readonly Store $store, private array $plan, bool $sameData = false)
    {
        if ($plan['identity'] !== $db->identity() && (!$sameData || $plan['source']['database'] !== $db->source->database)) {
            throw Fail::stopped("This plan was made for {$plan['identity']}, but the settings now lead to {$db->identity()}. Nothing was done. "
                . 'If the same data has moved to a new server, "check" and "undo" accept --same-data. They compare every row with the copy before they write.');
        }
        if ($db->value("SELECT GET_LOCK(CONCAT('sparerow:', DATABASE()), 0)") !== '1') {
            throw Fail::stopped('Another Sparerow command is working on this database. Try again when it ends.');
        }
    }

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        $external = $this->plan['spec']['action'] === 'external';
        if ($external && $this->plan['state'] !== 'planned') {
            throw Fail::error('This plan already has its copy. A second one would replace the only good rows with what your command left. Use "check" and "undo", or plan again.');
        }
        $this->needState('planned', 'snapshotted');
        $open = array_filter($this->plan['findings'], static fn (array $f) => in_array($f['level'], ['block', 'decide', 'stop'], true));
        if ($open !== []) {
            throw Fail::blocked('The plan has open questions: ' . implode(', ', array_column($open, 'id')) . '. Answer them in the spec and plan again.');
        }
        $target = $this->db->table($this->plan['spec']['table']);
        if (bin2hex($this->db->fingerprintOf($target, $this->plan['keys'])[1]) !== $this->plan['targetHash']) {
            throw Fail::stopped('The rows have changed since the plan was made. Plan again.');
        }
        $this->sameSurvivors($target);
        $this->plan['files'] = $external ? $this->copyWholeTables() : $this->copyAffected($target);
        $this->plan['state'] = 'snapshotted';
        if (!$external) {
            $this->plan['rehearsal'] = $this->rehearse();
        }
        $this->store->write($this->plan['id'], $this->plan);

        return $this->plan;
    }

    /** @return array<string, mixed> */
    public function apply(): array
    {
        $this->needState('snapshotted');
        if ($this->plan['spec']['action'] === 'external') {
            throw Fail::error('This plan watches a command that you run yourself. Run it now, then use "check".');
        }
        $this->needCopies();
        $this->transaction(function (): void {
            $this->plan['proof'] = $this->change();
            // Saved before COMMIT: after a crash in between, "undo" looks at the rows and finds out which it was.
            $this->plan['state'] = 'applied';
            $this->plan['appliedAt'] = gmdate('c');
            $this->store->write($this->plan['id'], $this->plan);
        }, 'snapshotted', 'The change may or may not be in place. Run "check", it reads the rows.');

        return $this->plan;
    }

    /** @return array{restored: int, removed: int, already: int, conflicts: list<string>, overwritten: list<string>, kept: list<string>} */
    public function undo(string $conflicts, bool $removeAdded, string $outside): array
    {
        // Also after an undo: a broken connection or a skipped row can leave work, and rows that are back are left alone.
        $this->needState('applied', 'checked', 'undone', 'partly undone');
        $this->needCopies();
        $state = $this->plan['state'];
        $later = $this->plan['spec']['action'] === 'external' ? $this->later($outside) : [];
        $result = [];
        $this->transaction(function () use (&$result, $conflicts, $removeAdded, $outside): void {
            $result = $this->restore($conflicts, $removeAdded, $outside);
            $this->plan['state'] = $result['conflicts'] === [] ? 'undone' : 'partly undone';
            $this->plan['undoneAt'] = gmdate('c');
            $this->store->write($this->plan['id'], $this->plan);
        }, $state, 'The rows may or may not be back. Run "undo" again, it only touches rows that are not.');
        array_push($result['kept'], ...$later);

        return $result;
    }

    /**
     * For a change made by Sparerow: where is every row now?
     *
     * @return array{state: string, asPlanned: int, asBefore: int, different: list<string>}
     */
    public function check(): array
    {
        $this->needState('applied', 'undone', 'partly undone');
        $this->needCopies();
        $planned = $before = 0;
        $different = [];
        foreach (array_keys($this->plan['files']) as $name) {
            $table = $this->db->table($name);
            foreach ($this->records($name) as $records) {
                $now = $this->db->fetch($table, array_keys_to_list($records));
                foreach ($records as $id => $record) {
                    if ($this->matches($table, $now[$id] ?? null, $record['a'] ?? null)) {
                        $planned++;
                    } elseif (($now[$id] ?? null) === $record['b']) {
                        $before++;
                    } else {
                        $different[] = $this->shown($name, $id);
                    }
                }
            }
        }

        return ['state' => $this->plan['state'], 'asPlanned' => $planned, 'asBefore' => $before, 'different' => $different];
    }

    /**
     * For a change made by another command: what did it really do?
     *
     * @return array<string, mixed>
     */
    public function compare(bool $again): array
    {
        $this->needState('snapshotted', 'checked', ...($again ? ['undone', 'partly undone'] : []));
        $this->needCopies();
        [$after, $broken, $other] = $this->look();
        // The first check decides what the command did. Later differences can be somebody's work, and undo must not take them.
        $first = $this->plan['state'] === 'snapshotted' ? null : $this->store->read($this->plan['id'], 'after.json');
        $since = $first === null ? [] : $this->since($first, $after, $again);
        $disputed = $first !== null && $again ? $this->disputed($first, $after) : [];
        $expected = array_map(static fn (array $keys) => array_fill_keys(array_map(Table::id(...), $keys), true), $this->plan['affected']['delete']);
        $must = array_fill_keys(array_map(fn (array $key) => $this->plan['spec']['table'] . ' ' . Table::id($key), $this->plan['keys']), true);
        foreach ($this->plan['watched'] as $name => $keys) {
            foreach ($keys ?? [] as $key) {
                $expected[$name][Table::id($key)] = true;
                $must[$name . ' ' . Table::id($key)] = true;
            }
        }
        foreach ($this->plan['affected']['related'] as $link) {
            foreach ($link['keys'] as $key) {
                $expected[$link['table']][Table::id($key)] = true;
            }
        }
        $tables = $outside = [];
        foreach ($after as $name => ['changed' => $changed, 'removed' => $removed, 'added' => $added]) {
            $after[$name]['outside'] = $strangers = array_values(array_filter([...$removed, ...array_keys($changed)], static fn (string|int $id) => !isset($expected[$name][$id])));
            $tables[$name] = ['removed' => count($removed), 'changed' => count($changed), 'added' => count($added), 'outside' => count($strangers)];
            foreach (array_slice($strangers, 0, 10) as $id) {
                $outside[] = $this->shown($name, $id) . ' ' . (isset($changed[$id]) ? 'changed' : 'removed');
            }
        }
        foreach ($after as $name => $changes) {
            foreach ([...$changes['removed'], ...array_keys($changes['changed'])] as $id) {
                unset($must["{$name} {$id}"]);
            }
        }
        $report = ['since' => array_values(array_diff($since, $disputed)), 'disputed' => $disputed, 'settled' => $first === null || $again, 'tables' => $tables, 'outside' => $outside, 'outsideCount' => array_sum(array_column($tables, 'outside')), 'missed' => count($must), 'broken' => $broken, 'otherTables' => $other];
        // With no difference at all, the command has not run yet, so there is nothing to settle.
        if (!$report['settled'] || array_sum(array_map(static fn (array $t) => $t['removed'] + $t['changed'] + $t['added'], $tables)) === 0) {
            return $report;
        }
        $this->store->write($this->plan['id'], $after, 'after.json');
        $this->plan['state'] = 'checked';
        $this->plan['report'] = $report;
        $this->store->write($this->plan['id'], $this->plan);

        return $report;
    }

    /**
     * What is different from the copies of whole tables at this moment.
     *
     * @return array{array<string, array{changed: array<string, string>, removed: list<string>, added: array<string, string>}>, list<string>, array<string, int>} rows by table, broken values, and other tables with another row count
     */
    private function look(): array
    {
        $after = $broken = [];
        $this->db->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            foreach (array_keys($this->plan['files']) as $name) {
                $table = $this->db->table($name);
                $before = [];
                foreach (Copy::read($this->store->path($this->plan['id'], $this->plan['files'][$name]['file'])) as $record) {
                    $before[Table::id($table->keyOf($record['b']))] = Table::hash($record['b']);
                }
                $changed = $added = [];
                foreach ($this->stream($table) as $row) {
                    $id = Table::id($table->keyOf($row));
                    if (!isset($before[$id])) {
                        $added[$id] = Table::hash($row);
                    } elseif ($before[$id] !== ($hash = Table::hash($row))) {
                        $changed[$id] = $hash;
                    }
                    unset($before[$id]);
                }
                array_push($broken, ...$this->broken($table, $changed));
                $removed = array_keys($before);
                $after[$name] = ['changed' => $changed, 'removed' => $removed, 'added' => $added];
            }
            $other = [];
            foreach ($this->plan['otherCounts'] as $name => $count) {
                $now = $this->db->has($name) ? (int) $this->db->value('SELECT COUNT(*) FROM ' . Table::quote($name)) : 0;
                if ($now !== $count) {
                    $other[$name] = $now - $count;
                }
            }
        } finally {
            $this->db->pdo->exec('ROLLBACK');
        }

        return [$after, $broken, $other];
    }

    /**
     * @param array<string, array<string, mixed>> $first
     * @param array<string, array<string, mixed>> $now
     * @return list<string> rows that are different from what the first check saw, with $still only those that also differ from the copy
     */
    private function since(array $first, array $now, bool $still): array
    {
        $states = static fn (array $changes) => $changes['changed'] + array_fill_keys($changes['removed'], 'removed') + array_map(static fn (string $hash) => "added {$hash}", $changes['added']);
        $rows = [];
        foreach ($now as $name => $changes) {
            [$a, $b] = [$states($first[$name]), $states($changes)];
            foreach (array_keys($still ? $b : $a + $b) as $id) {
                if (($a[$id] ?? null) !== ($b[$id] ?? null)) {
                    $rows[] = $this->shown($name, $id);
                }
            }
        }

        return $rows;
    }

    /**
     * Rows that the command had changed already and that are different again. This can be the command or a person, so
     * the old state stays in the record: undo then sees a newer value and asks.
     *
     * @param array<string, array<string, mixed>> $first
     * @param array<string, array<string, mixed>> $now
     * @return list<string>
     */
    private function disputed(array $first, array &$now): array
    {
        $rows = [];
        foreach ($now as $name => $changes) {
            $removed = array_fill_keys($changes['removed'], true);
            $before = array_fill_keys($first[$name]['removed'], true);
            foreach ($first[$name]['changed'] + $before as $id => $state) {
                $current = $changes['changed'][$id] ?? (isset($removed[$id]) ? true : null);
                // null: the row is as it was before the command.
                if ($current === null || $current === $state) {
                    continue;
                }
                $rows[] = $this->shown($name, $id);
                unset($now[$name]['changed'][$id], $removed[$id]);
                if ($state === true) {
                    $removed[$id] = true;
                } else {
                    $now[$name]['changed'][$id] = $state;
                }
            }
            $now[$name]['removed'] = array_keys($removed);
            foreach (array_intersect_key($first[$name]['added'], $changes['added']) as $id => $hash) {
                if ($changes['added'][$id] !== $hash) {
                    $rows[] = $this->shown($name, $id);
                    $now[$name]['added'][$id] = $hash;
                }
            }
        }

        return $rows;
    }

    /**
     * Differences that the first check did not see. Undo would leave them, so it must not look as if all is back.
     *
     * @return list<string> what stays, for the report
     */
    private function later(string $outside): array
    {
        $first = $this->store->read($this->plan['id'], 'after.json');
        $rows = $kept = $strangers = [];
        foreach ($this->look()[0] as $name => $now) {
            $known = $first[$name]['changed'] + array_fill_keys($first[$name]['removed'], true);
            foreach ([...array_keys($now['changed']), ...$now['removed']] as $id) {
                if (!isset($known[$id])) {
                    $rows[] = $this->shown($name, $id);
                } elseif (in_array((string) $id, $first[$name]['outside'], true)) {
                    $strangers[] = $this->shown($name, $id);
                }
            }
            $new = array_diff_key($now['added'], $first[$name]['added']);
            if ($new !== []) {
                $kept[] = count($new) . " rows in {$name} that are newer than the check";
            }
        }
        if ($rows !== [] && $outside === 'stop') {
            throw Fail::stopped(count($rows) . " rows were changed after the check, so nobody has decided about them yet:\n  " . implode("\n  ", array_slice($rows, 0, 20))
                . "\nNothing was undone. If your command changed them, run \"check\" with --recheck first. If somebody else did, they stay as they are with --outside=leave, and also with --outside=restore, which puts back only the rows that the check saw.");
        }
        if ($rows !== []) {
            $kept[] = count($rows) . ' rows that were changed after the check: ' . self::some($rows);
        }
        if ($strangers !== [] && $outside === 'leave') {
            $kept[] = count($strangers) . ' rows outside the plan that the check saw changed: ' . self::some($strangers) . '. --outside=restore puts them back';
        }

        return $kept;
    }

    /** @param list<string> $rows */
    private static function some(array $rows): string
    {
        return implode(', ', array_slice($rows, 0, 20)) . (count($rows) > 20 ? ' and others' : '');
    }

    private function shown(string $name, string|int $id): string
    {
        return $name . ' ' . Table::id($this->db->table($name)->shown(json_decode((string) $id, true, 4, JSON_THROW_ON_ERROR)));
    }

    /**
     * Values that could be read before the outside command and cannot be read now.
     *
     * @param array<string|int, string> $changed
     * @return list<string>
     */
    private function broken(Table $table, array $changed): array
    {
        $found = [];
        $old = [];
        $compare = function () use ($table, &$old, &$found): void {
            foreach ($old === [] ? [] : $this->db->fetch($table, array_map($table->keyOf(...), array_values($old))) as $id => $row) {
                foreach ($table->columns as $i => $column) {
                    if ($row[$i] !== $old[$id][$i] && ($from = $table->text($column, $old[$id][$i])) !== null
                        && ($to = $table->text($column, $row[$i])) !== null && ($format = Formats::broken($from, $to)) !== null) {
                        $found[] = $this->shown($table->name, $id) . " {$column} ({$format})";
                    }
                }
            }
            $old = [];
        };
        foreach ($changed === [] ? [] : Copy::read($this->store->path($this->plan['id'], $this->plan['files'][$table->name]['file'])) as $record) {
            $id = Table::id($table->keyOf($record['b']));
            if (isset($changed[$id])) {
                $old[$id] = $record['b'];
                if (count($old) >= self::CHUNK) {
                    $compare();
                }
            }
        }
        $compare();

        return $found;
    }

    /** @return array<string, array{file: string, rows: int, sha256: string, schema: string}> */
    private function copyAffected(Table $target): array
    {
        $update = $this->plan['spec']['action'] === 'update';
        $groups = $update ? [$target->name => $this->plan['keys']] : $this->plan['affected']['delete'];
        $null = $update ? [] : $this->plan['affected']['null'];
        if ($update) {
            $this->prepareNewRows($target);
        }
        $files = [];
        foreach ($this->plan['affected']['order'] as $name) {
            $table = $this->db->table($name);
            $files[$name] = $this->copy($table, function () use ($table, $name, $groups, $null, $update): \Generator {
                foreach (array_chunk($groups[$name] ?? [], self::CHUNK) as $keys) {
                    $rows = $this->db->fetch($table, $keys);
                    if (count($rows) !== count($keys)) {
                        throw Fail::stopped("Some rows of {$name} have disappeared since the plan was made. Plan again.");
                    }
                    $new = $update ? $this->newRows($table, $keys) : [];
                    foreach ($rows as $id => $row) {
                        yield ['b' => $row, 'a' => $update ? array_replace($row, $new[$id]) : null];
                    }
                }
                foreach (array_chunk($null[$name] ?? [], self::CHUNK) as $items) {
                    $rows = $this->db->fetch($table, array_column($items, 'key'));
                    foreach ($items as $item) {
                        $row = $rows[Table::id($item['key'])] ?? throw Fail::stopped("Some rows of {$name} have disappeared since the plan was made. Plan again.");
                        $after = $row;
                        foreach ($item['columns'] as $column) {
                            $after[array_search($column, $table->columns, true)] = null;
                        }
                        yield ['b' => $row, 'a' => $after];
                    }
                }
            });
        }

        return $files;
    }

    /** @return array<string, array{file: string, rows: int, sha256: string, schema: string}> */
    private function copyWholeTables(): array
    {
        $names = array_values(array_unique([...$this->plan['affected']['order'], ...array_column($this->plan['affected']['related'], 'table'), ...array_keys($this->plan['watched'])]));
        $total = 0;
        foreach ($names as $name) {
            $total += (int) $this->db->value("SELECT COUNT(*) FROM {$this->db->table($name)->sql()}");
        }
        if ($total > $this->plan['maxWatched']) {
            throw Fail::blocked("The tables to watch hold {$total} rows, more than --max-watched={$this->plan['maxWatched']}. Take a full dump instead, or raise the limit if there is memory for it.");
        }
        $files = $this->plan['otherCounts'] = [];
        $this->db->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            foreach ($names as $name) {
                $table = $this->db->table($name);
                $files[$name] = $this->copy($table, function () use ($table): \Generator {
                    foreach ($this->stream($table) as $row) {
                        yield ['b' => $row];
                    }
                });
            }
            foreach (array_diff(array_keys($this->db->names()), $names) as $name) {
                $this->plan['otherCounts'][$name] = (int) $this->db->value('SELECT COUNT(*) FROM ' . Table::quote($name));
            }
        } finally {
            $this->db->pdo->exec('ROLLBACK');
        }
        foreach ($files as $name => $file) {
            $this->tryCopy($this->db->table($name), $file['file']);
        }

        return $files;
    }

    /** Writes the copied rows to a temporary table. What does not come back the same there would not come back in an undo. */
    private function tryCopy(Table $table, string $file): void
    {
        $this->prepareNewRows($table);
        $rows = [];
        $try = function () use ($table, &$rows): void {
            $this->db->pdo->exec('DELETE FROM sparerow_new');
            foreach ($this->parts($rows, 50) as $part) {
                try {
                    $this->db->insert($table, $part, 'sparerow_new');
                } catch (\PDOException $e) {
                    throw Fail::stopped('The server does not take back a row like ' . $this->shown($table->name, Table::id($table->keyOf($part[0]))) . ', so "undo" could not promise anything: ' . $e->getMessage());
                }
            }
            foreach ($rows === [] ? [] : $this->db->rows("SELECT {$table->selectList()} FROM sparerow_new ORDER BY sparerow_row") as $i => $row) {
                if ($row !== $rows[$i] && $table->settled($row) !== $table->settled($rows[$i])) {
                    throw Fail::stopped($this->shown($table->name, Table::id($table->keyOf($rows[$i]))) . ' holds a value that would not come back exactly, so "undo" could not promise anything. Take a full dump instead.');
                }
            }
            $rows = [];
        };
        $this->db->lenient(function () use ($table, $file, $try, &$rows): void {
            foreach (Copy::read($this->store->path($this->plan['id'], $file)) as $record) {
                $rows[] = $record['b'];
                if (count($rows) >= 500) {
                    $try();
                }
            }
            $try();
        });
    }

    /**
     * @param callable(): iterable<array<string, mixed>> $records
     * @return array{file: string, rows: int, sha256: string, schema: string}
     */
    private function copy(Table $table, callable $records): array
    {
        $file = 'rows-' . substr(sha1($table->name), 0, 12) . '.jsonl.gz';
        $path = $this->store->path($this->plan['id'], $file);
        $out = Copy::create($path);
        $rows = 0;
        foreach ($records() as $record) {
            Copy::add($out, $record);
            $rows++;
        }
        if (!fclose($out)) {
            throw Fail::error("Could not finish {$path}. Is the disk full?");
        }

        return ['file' => $file, 'rows' => $rows, 'sha256' => (string) hash_file('sha256', $path), 'schema' => $table->schemaHash];
    }

    private function prepareNewRows(Table $table): void
    {
        // A temporary table with the same column types shows each new value exactly as the server would store it,
        // and refuses a value that does not fit, before any real row is touched.
        $this->db->pdo->exec('DROP TEMPORARY TABLE IF EXISTS sparerow_new');
        $columns = implode(', ', array_map(Table::quote(...), $table->columns));
        // The extra key is for servers that refuse tables without one.
        $this->db->pdo->exec("CREATE TEMPORARY TABLE sparerow_new (sparerow_row bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB AS SELECT {$columns} FROM {$table->sql()} WHERE 1 = 0");
    }

    /**
     * @param list<list<string>> $keys
     * @return array<string, array<int, ?string>> only the values that the spec sets, by position of the column
     */
    private function newRows(Table $table, array $keys): array
    {
        $set = $this->plan['spec']['set'];
        $setSql = $this->plan['spec']['set_sql'];
        $select = $bind = $changed = [];
        foreach ($table->columns as $i => $column) {
            if (isset($setSql[$column]) || array_key_exists($column, $set)) {
                $changed[] = $i;
            }
            if (array_key_exists($column, $set)) {
                $select[] = $table->literal($column);
                $bind[] = $set[$column];
            } else {
                $select[] = isset($setSql[$column]) ? "({$setSql[$column]})" : Table::quote($column);
            }
        }
        $columns = implode(', ', array_map(Table::quote(...), $table->columns));
        $this->db->pdo->exec('DELETE FROM sparerow_new');
        try {
            $this->db->inServerZone($table, fn () => $this->db->run("INSERT INTO sparerow_new ({$columns}) SELECT " . implode(', ', $select) . " FROM {$table->sql()} WHERE {$table->whereKeys(count($keys))}", [...$bind, ...array_merge(...$keys)]));
        } catch (\PDOException $e) {
            throw Fail::blocked('The server refuses a new value: ' . $e->getMessage());
        }
        $rows = [];
        foreach ($this->db->rows("SELECT {$table->selectList()} FROM sparerow_new") as $row) {
            $rows[Table::id($table->keyOf($row))] = array_intersect_key($row, array_flip($changed));
        }

        return $rows;
    }

    /**
     * Makes the change, takes it back and rolls everything back, to prove that both ways work on the real tables.
     *
     * @return array{rows: int, seconds: float}
     */
    private function rehearse(): array
    {
        $start = microtime(true);
        $this->db->pdo->beginTransaction();
        try {
            $proof = $this->change();
            $this->restore('stop', false, 'stop');
            foreach ($this->before as $name => [$count, $print]) {
                [$nowCount, $nowPrint] = $this->db->fingerprint($this->db->table($name));
                if ($nowCount !== $count || $nowPrint !== $print) {
                    throw Fail::stopped("The rehearsal could not bring {$name} back exactly as it was. It was rolled back. Do not use this plan.");
                }
            }
        } finally {
            $this->db->pdo->rollBack();
        }

        return ['rows' => $proof['rows'], 'seconds' => round(microtime(true) - $start, 2)];
    }

    /**
     * Must run inside a transaction.
     *
     * @return array{rows: int, untouched: array<string, int>}
     */
    private function change(): array
    {
        $names = array_keys($this->plan['files']);
        $keys = [];
        $target = $this->db->table($this->plan['spec']['table']);
        // The copy that stays has to be there until the duplicates are gone.
        foreach (array_chunk($this->plan['dedupe']['kept'] ?? [], self::CHUNK) as $chunk) {
            $this->db->fetch($target, $chunk, true);
        }
        // Lock first. The first plain read fixes what this transaction sees, so it has to come after the locks.
        foreach (array_reverse($names) as $name) {
            $table = $this->db->table($name);
            $keys[$name] = [];
            foreach ($this->records($name) as $records) {
                $now = $this->db->fetch($table, array_keys_to_list($records), true);
                foreach ($records as $id => $record) {
                    if (($now[$id] ?? null) !== $record['b']) {
                        throw Fail::stopped($this->shown($name, $id) . " has changed since the snapshot. Nothing was changed. Plan again.");
                    }
                    $keys[$name][] = $table->keyOf($record['b']);
                }
            }
        }
        $this->sameSurvivors($target);
        $planner = new Planner($this->db, Spec::from($this->plan['spec']), PHP_INT_MAX);
        $gone = array_diff(array_map(Table::id(...), $this->plan['keys']), array_map(Table::id(...), $planner->selected()));
        if ($gone !== []) {
            throw Fail::stopped(count($gone) . " planned rows of {$target->name} no longer match the condition (first: " . implode(', ', array_map(fn (string $id) => $this->shown($target->name, $id), array_slice($gone, 0, 5))) . '). Something they depend on has changed since the plan was made. Nothing was changed. Plan again.');
        }
        if ($this->plan['spec']['action'] === 'delete') {
            $this->sameRelations($planner);
        }
        $before = $expected = [];
        foreach ($names as $name) {
            $table = $this->db->table($name);
            $before[$name] = $this->db->fingerprint($table);
            [$count, $print] = $this->db->fingerprintOf($table, $keys[$name]);
            $expected[$name] = [$before[$name][0] - $count, $before[$name][1] ^ $print];
        }
        $this->before = $before;

        $rows = 0;
        foreach ($names as $name) {
            $table = $this->db->table($name);
            $pending = $waiting = [];
            foreach ($this->records($name) as $records) {
                // Rows that get the same new values go in one statement.
                $alike = [];
                foreach ($records as $record) {
                    $key = $table->keyOf($record['b']);
                    $after = $record['a'] ?? null;
                    if ($after === null) {
                        $pending[] = $key;
                    } elseif (($values = array_filter($after, static fn (?string $v, int $i) => $v !== $record['b'][$i], ARRAY_FILTER_USE_BOTH)) !== []) {
                        $alike[json_encode($values, JSON_THROW_ON_ERROR)][] = [$key, $values];
                    }
                    $rows++;
                }
                array_push($waiting, ...$this->updateAll($table, array_values($alike)));
            }
            // A row can wait for another one to free a unique value. The other direction usually settles all of them.
            while ($waiting !== []) {
                $left = $this->updateAll($table, array_reverse($waiting));
                if (count($left) === count($waiting)) {
                    throw Fail::stopped("The new values repeat a unique value of {$name}, or swap two of them. Everything was rolled back.");
                }
                $waiting = $left;
            }
            $this->delete($table, $pending);
        }

        $untouched = [];
        foreach ($names as $name) {
            $table = $this->db->table($name);
            foreach ($this->records($name) as $records) {
                $now = $this->db->fetch($table, array_keys_to_list($records));
                foreach ($records as $id => $record) {
                    if (!$this->matches($table, $now[$id] ?? null, $record['a'] ?? null)) {
                        throw Fail::stopped($this->shown($name, $id) . " is not as planned after the change. Everything was rolled back.");
                    }
                }
            }
            [$count, $print] = $this->db->fingerprint($table);
            [$ownCount, $ownPrint] = $this->db->fingerprintOf($table, $keys[$name]);
            if ([$count - $ownCount, $print ^ $ownPrint] !== $expected[$name]) {
                throw Fail::stopped("Rows of {$name} outside the plan changed too, perhaps through a trigger. Everything was rolled back.");
            }
            $untouched[$name] = $count - $ownCount;
        }

        return ['rows' => $rows, 'untouched' => $untouched];
    }

    /**
     * @param list<list<array{list<string>, array<int, ?string>}>> $groups rows that get the same values
     * @return list<list<array{list<string>, array<int, ?string>}>> the groups that repeat a unique value for now
     */
    private function updateAll(Table $table, array $groups): array
    {
        $left = [];
        foreach ($groups as $group) {
            try {
                $this->db->update($table, array_column($group, 0), $group[0][1]);
            } catch (\PDOException $e) {
                if (($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }
                $left[] = $group;
            }
        }

        return $left;
    }

    /** @param list<list<string>> $keys */
    private function delete(Table $table, array $keys): void
    {
        $this->wrote = true;
        // Rows found later are deeper in a tree inside one table (parent and child rows), so they go first.
        $left = array_reverse($keys);
        $size = self::CHUNK;
        while ($left !== []) {
            $failed = [];
            $error = null;
            foreach (array_chunk($left, $size) as $chunk) {
                try {
                    $this->db->run("DELETE FROM {$table->sql()} WHERE {$table->whereKeys(count($chunk))}", array_merge(...$chunk));
                } catch (\PDOException $e) {
                    if (($e->errorInfo[1] ?? 0) !== 1451) {
                        throw $e;
                    }
                    $error = $e;
                    array_push($failed, ...$chunk);
                }
            }
            if ($error !== null && $size === 1 && count($failed) === count($left)) {
                throw Fail::stopped("The database refuses to delete rows of {$table->name} that others still point at. Everything was rolled back. " . $error->getMessage());
            }
            $size = 1;
            $left = $failed;
        }
    }

    /** The copy that stays must still be the one that was compared, or the good copy could be the one that goes. */
    private function sameSurvivors(Table $target): void
    {
        $dedupe = $this->plan['dedupe'];
        if ($dedupe !== null && bin2hex($this->db->fingerprintOf($target, $dedupe['kept'])[1]) !== $dedupe['keptHash']) {
            throw Fail::stopped("A row of {$target->name} that was going to stay in place of its duplicates has changed or gone since the plan was made. Nothing was changed. Plan again.");
        }
    }

    private function sameRelations(Planner $planner): void
    {
        $now = $planner->affected($this->plan['keys']);
        foreach (['delete', 'null'] as $kind) {
            foreach (array_unique([...array_keys($now[$kind]), ...array_keys($this->plan['affected'][$kind])]) as $name) {
                $ids = static fn (array $items) => array_map(static fn (array $i) => Table::id($i['key'] ?? $i), $items);
                $a = $ids($now[$kind][$name] ?? []);
                $b = $ids($this->plan['affected'][$kind][$name] ?? []);
                if (array_diff($a, $b) !== [] || array_diff($b, $a) !== []) {
                    throw Fail::stopped("Related rows in {$name} have appeared or gone since the plan was made. Nothing was changed. Plan again.");
                }
            }
        }
        $links = static fn (array $related) => array_column(array_filter($related, static fn (array $r) => $r['choice'] !== 'delete'), 'rows', 'id');
        if ($links($now['related']) != $links($this->plan['affected']['related'])) {
            throw Fail::stopped('Rows that would lose their parent have appeared or gone since the plan was made. Nothing was changed. Plan again.');
        }
    }

    /**
     * Must run inside a transaction.
     *
     * @return array{restored: int, removed: int, already: int, conflicts: list<string>, overwritten: list<string>, kept: list<string>}
     */
    private function restore(string $policy, bool $removeAdded, string $outside): array
    {
        $after = $this->plan['spec']['action'] === 'external' ? $this->ownChanges($outside) : null;
        $names = array_reverse(array_keys($this->plan['files']));
        if ($policy === 'stop' && array_filter($names, fn (string $name) => strcasecmp($this->db->names()[$name], 'InnoDB') !== 0) !== []) {
            // A table without transactions keeps what was written, so look for conflicts before the first write.
            $already = 0;
            $conflicts = $overwritten = [];
            foreach ($names as $name) {
                foreach ($this->toRestore($name, $after, $policy, $already, $conflicts, $overwritten) as $_) {
                    continue;
                }
            }
            if ($after !== null && $removeAdded) {
                $this->unlinked($this->unedited($after, $policy, $conflicts, $overwritten), $conflicts);
            }
            $this->refuse($conflicts);
        }

        return $this->db->lenient(function () use ($names, $after, $policy, $removeAdded): array {
            $already = $restored = $removed = 0;
            $conflicts = $overwritten = $kept = $waiting = $written = [];
            // Before the first write, because ON UPDATE CASCADE lets the undo itself change new rows.
            $new = $after !== null && $removeAdded ? $this->unedited($after, $policy, $conflicts, $overwritten) : [];
            foreach ($names as $name) {
                if ($after !== null && $after[$name]['added'] !== [] && !$removeAdded) {
                    $kept[] = count($after[$name]['added']) . " new rows in {$name}. They appeared after the snapshot, and --remove-added deletes them";
                }
                // Rows are written a chunk at a time. What needs a parent or a unique value that is not free yet waits.
                foreach ($this->toRestore($name, $after, $policy, $already, $conflicts, $overwritten) as $items) {
                    [$left, $done] = $this->write($items);
                    array_push($waiting, ...$left);
                    array_push($written, ...$done);
                }
            }
            // Only after the writes, because rows that the command had pointed at a new row point at their old one again.
            $delete = $this->unlinked($new, $conflicts);
            foreach (array_intersect($names, array_keys($delete)) as $name) {
                $this->delete($this->db->table($name), array_keys_to_list($delete[$name]));
                $removed += count($delete[$name]);
            }
            while ($waiting !== []) {
                [$left, $done] = $this->write(array_reverse($waiting));
                array_push($written, ...$done);
                if ($done === []) {
                    [$left, $done] = $this->swap($left);
                    array_push($written, ...$done);
                }
                if ($done === []) {
                    $triggers = $this->triggered();
                    foreach ($left as [$name, $row, $current, $code]) {
                        $hint = $after !== null && !$removeAdded && $after[$name]['added'] !== [] ? ', perhaps one of the ' . count($after[$name]['added']) . ' new rows, which --remove-added deletes' : '';
                        $conflicts[] = $this->shown($name, Table::id($this->db->table($name)->keyOf($row)))
                            . ($code === 1452 ? ' points at a row that no longer exists' : " would repeat a unique value that another row uses{$hint}")
                            . ($code === 1062 && $current !== null && in_array($name, $triggers, true) ? ". If two rows hold each other's values: {$name} has a trigger, so Sparerow does not take rows out to swap them. Give one of them a free value by hand, then run undo with --conflicts=overwrite" : '');
                    }
                    break;
                }
                $waiting = $left;
            }
            if ($policy === 'stop') {
                $this->refuse($conflicts);
            }
            $byTable = [];
            foreach ($written as [$name, $id, $hash]) {
                $byTable[$name][$id] = $hash;
            }
            foreach ($byTable as $name => $hashes) {
                $table = $this->db->table($name);
                foreach (array_chunk($hashes, self::CHUNK, true) as $chunk) {
                    $now = $this->db->fetch($table, array_keys_to_list($chunk));
                    foreach ($chunk as $id => $hash) {
                        if (!isset($now[$id]) || Table::hash($table->settled($now[$id])) !== $hash) {
                            throw Fail::stopped($this->shown($name, $id) . " did not come back exactly as it was. The undo was rolled back.");
                        }
                        $restored++;
                    }
                }
            }

            return ['restored' => $restored, 'removed' => $removed, 'already' => $already, 'conflicts' => $conflicts, 'overwritten' => $overwritten, 'kept' => $kept];
        });
    }

    /**
     * The rows that the command added and that nobody has changed since. With "overwrite" the changed ones too.
     *
     * @param array<string, array<string, mixed>> $after
     * @param list<string> $conflicts
     * @param list<string> $overwritten
     * @return array<string, array<string, true>> by table and row id
     */
    private function unedited(array $after, string $policy, array &$conflicts, array &$overwritten): array
    {
        $delete = [];
        foreach ($after as $name => $changes) {
            foreach ($this->db->fetch($this->db->table($name), array_keys_to_list($changes['added']), true) as $id => $row) {
                if (Table::hash($row) === $changes['added'][$id]) {
                    $delete[$name][$id] = true;
                } elseif ($policy === 'overwrite') {
                    $delete[$name][$id] = true;
                    $overwritten[] = $this->shown($name, $id) . ' was new, was changed after the check, and is deleted';
                } else {
                    $conflicts[] = $this->shown($name, $id) . ' is new and was changed after the check, so it is not deleted';
                }
            }
        }

        return $delete;
    }

    /**
     * New rows that only other new rows point at. The rest stays under every policy: deleting it could take old rows
     * and somebody's work along, over any number of tables, and undo must not delete anything but new rows.
     *
     * @param array<string, array<string, true>> $delete
     * @param list<string> $conflicts
     * @return array<string, non-empty-array<string, true>>
     */
    private function unlinked(array $delete, array &$conflicts): array
    {
        $relations = new Relations($this->db);
        // A row that stays keeps the rows that it points at, and so on.
        do {
            $again = false;
            foreach ($delete as $name => $ids) {
                foreach ($this->pointing($relations, $name, $ids) as [$id, $child, $childId]) {
                    if ($childId !== null && isset($delete[$child][$childId])) {
                        continue;
                    }
                    $who = $childId === null ? "a row of {$child}" : $this->shown($child, $childId);
                    if (isset($delete[$name][$id])) {
                        $conflicts[] = $this->shown($name, $id) . " is new, but {$who} points at it, so it is not deleted";
                        unset($delete[$name][$id]);
                        $again = true;
                    }
                }
            }
        } while ($again);
        return array_filter($delete);
    }

    /**
     * Rows that the server would delete or change together with these, and comments that people wrote about them.
     *
     * @param array<string, true> $ids
     * @return \Generator<int, array{string, string, ?string}> row id, the table that points at it, and the row there if it has a key
     */
    private function pointing(Relations $relations, string $name, array $ids): \Generator
    {
        $parent = $this->db->table($name);
        foreach ($relations->fromOtherDatabases($name) as $child) {
            foreach (array_keys($ids) as $id) {
                yield [$id, $child, null];
            }
        }
        foreach ($relations->of($name) as $edge) {
            if ($edge->source !== 'foreign key' && !$edge->written) {
                continue;
            }
            try {
                $columns = ', ' . $this->db->table($edge->child)->keyList('c');
            } catch (Fail) {
                // No key, or a type that cannot be copied. That a row is there is enough to know.
                $columns = '';
            }
            $on = [];
            foreach ($edge->on as $childColumn => $parentColumn) {
                $on[] = 'c.' . Table::quote($childColumn) . ' = p.' . Table::quote($parentColumn);
            }
            foreach (array_chunk(array_keys_to_list($ids), self::CHUNK) as $chunk) {
                $sql = "SELECT {$parent->keyList('p')}{$columns} FROM {$parent->sql()} p JOIN " . Table::quote($edge->child) . ' c ON ' . implode(' AND ', $on)
                    . " WHERE {$parent->whereKeys(count($chunk), 'p')} AND ({$edge->filter}) FOR UPDATE";
                foreach ($this->db->rows($sql, array_merge(...$chunk)) as $row) {
                    $key = array_splice($row, 0, count($parent->key));
                    yield [Table::id($key), $edge->child, $row === [] ? null : Table::id($row)];
                }
            }
        }
    }

    /** @param list<string> $conflicts */
    private function refuse(array $conflicts): void
    {
        if ($conflicts !== []) {
            throw Fail::stopped(count($conflicts) . " rows cannot be put back safely, so the undo stopped and was rolled back:\n  " . implode("\n  ", array_slice($conflicts, 0, 20))
                . "\nUse --conflicts=skip to restore the others, or --conflicts=overwrite to replace the newer values too. Neither helps where another row has taken a unique value: that row has to give it up first. With --remove-added, overwrite also deletes new rows that were edited, but never one that another row points at: change or delete that other row first.");
        }
    }

    /**
     * What an outside command did, without the rows that somebody else may have changed.
     *
     * @return array<string, array{changed: array<string, string>, removed: list<string>, added: array<string, string>, outside: list<string>}>
     */
    private function ownChanges(string $outside): array
    {
        $after = $this->store->read($this->plan['id'], 'after.json');
        $strangers = [];
        foreach ($after as $name => $changes) {
            foreach ($changes['outside'] as $id) {
                $strangers[] = $this->shown($name, $id) . ' was ' . (isset($changes['changed'][$id]) ? 'changed' : 'removed');
                if ($outside === 'leave') {
                    unset($after[$name]['changed'][$id]);
                }
            }
            if ($outside === 'leave') {
                $after[$name]['removed'] = array_values(array_diff($changes['removed'], $changes['outside']));
            }
        }
        if ($strangers !== [] && $outside === 'stop') {
            throw Fail::stopped(count($strangers) . " rows outside the plan differ from the copy too. Your command did it, or somebody worked on the site meanwhile:\n  " . implode("\n  ", array_slice($strangers, 0, 20))
                . "\nNothing was undone. Use --outside=restore to put them back as well, or --outside=leave to keep them as they are now.");
        }

        return $after;
    }

    /**
     * The rows of one table that are not as before, a chunk at a time. Locks them.
     *
     * @param array<string, array<string, mixed>>|null $after
     * @param list<string> $conflicts
     * @param list<string> $overwritten
     * @return \Generator<int, list<array{string, list<?string>, list<?string>|null}>> table, row to bring back, row there now
     */
    private function toRestore(string $name, ?array $after, string $policy, int &$already, array &$conflicts, array &$overwritten): \Generator
    {
        $table = $this->db->table($name);
        $removed = $after === null ? [] : array_fill_keys($after[$name]['removed'], true);
        foreach ($this->records($name) as $records) {
            if ($after !== null) {
                $records = array_filter($records, static fn (string|int $id) => isset($removed[$id]) || isset($after[$name]['changed'][$id]), ARRAY_FILTER_USE_KEY);
            }
            $items = [];
            $now = $this->db->fetch($table, array_keys_to_list($records), true);
            foreach ($records as $id => $record) {
                $current = $now[$id] ?? null;
                if ($current === $record['b'] || ($current !== null && $table->settled($current) === $table->settled($record['b']))) {
                    $already++;
                    continue;
                }
                $ours = $after === null
                    ? $this->matches($table, $current, $record['a'] ?? null)
                    : ($current === null ? isset($removed[$id]) : Table::hash($current) === ($after[$name]['changed'][$id] ?? null));
                if (!$ours) {
                    $what = $this->shown($name, $id) . ' was ' . ($current === null ? 'deleted' : 'changed') . ' after the change';
                    if ($policy !== 'overwrite') {
                        $conflicts[] = $what;
                        continue;
                    }
                    $overwritten[] = $what;
                }
                $items[] = [$name, $record['b'], $current];
            }
            if ($items !== []) {
                yield $items;
            }
        }
    }

    /**
     * @param list<array{0: string, 1: list<?string>, 2: list<?string>|null, 3?: int}> $items
     * @return array{list<array{string, list<?string>, list<?string>|null, int}>, list<array{string, string, string}>} rows that have to wait, with the error, and rows that are written
     */
    private function write(array $items): array
    {
        $waiting = $done = $groups = [];
        foreach ($items as $item) {
            [$name, $row, $current] = $item;
            $values = [];
            foreach ($current ?? [] as $i => $value) {
                // The server would move these columns by itself, so they are always written.
                if ($value !== $row[$i] || in_array($this->db->table($name)->columns[$i], $this->db->table($name)->selfUpdating, true)) {
                    $values[$i] = $row[$i];
                }
            }
            $groups[$name . ($current === null ? '' : json_encode($values, JSON_THROW_ON_ERROR))][] = [$item, $values];
        }
        foreach ($groups as $group) {
            foreach ($this->parts($group, strcasecmp($this->db->names()[$group[0][0][0]], 'InnoDB') === 0 ? 50 : 1) as $part) {
                $whole = count($part) > 1 && $this->put($part) === null;
                // When one row of the part does not fit, go row by row to find out which.
                foreach ($part as $one) {
                    [$name, $row, $current] = $one[0];
                    $code = $whole ? null : $this->put([$one]);
                    if ($code === null) {
                        $table = $this->db->table($name);
                        $done[] = [$name, Table::id($table->keyOf($row)), Table::hash($table->settled($row))];
                    } else {
                        $waiting[] = [$name, $row, $current, $code];
                    }
                }
            }
        }

        return [$waiting, $done];
    }

    /**
     * Statements of a size that the server takes. A table without transactions keeps half of a failed statement,
     * so its rows go one at a time.
     *
     * @template T of array
     * @param list<T> $items
     * @return \Generator<int, non-empty-list<T>>
     */
    private function parts(array $items, int $most): \Generator
    {
        $part = [];
        $size = 0;
        foreach ($items as $item) {
            $length = 0;
            array_walk_recursive($item, static function (mixed $v) use (&$length): void {
                $length += strlen((string) $v) + 4;
            });
            if ($part !== [] && (count($part) >= $most || $size + $length > $this->db->room())) {
                yield $part;
                $part = [];
                $size = 0;
            }
            $part[] = $item;
            $size += $length;
        }
        if ($part !== []) {
            yield $part;
        }
    }

    /** @return list<string> tables where adding or deleting a row starts a trigger */
    private function triggered(): array
    {
        return array_column($this->db->rows("SELECT DISTINCT EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_MANIPULATION <> 'UPDATE'"), 0);
    }

    /**
     * Rows that hold each other's unique values cannot be updated one after the other. They are taken out together and
     * written again with the same keys, so what points at them stays right. If that does not work, nothing has changed.
     *
     * @param list<array{string, list<?string>, list<?string>|null, int}> $items
     * @return array{list<array{string, list<?string>, list<?string>|null, int}>, list<array{string, string, string}>} as write() returns
     */
    private function swap(array $items): array
    {
        $relations = new Relations($this->db);
        // Taking a row out and back in would start these, and what they write is in no copy.
        $triggers = $this->triggered();
        $try = array_filter($items, function (array $item) use ($relations, $triggers): bool {
            [$name, , $current, $code] = $item;

            return $code === 1062 && $current !== null && !in_array($name, $triggers, true) && strcasecmp($this->db->names()[$name], 'InnoDB') === 0
                && array_diff($relations->referencedColumns($name), $this->db->table($name)->key) === []
                && $relations->fromOtherDatabases($name) === [];
        });
        while ($try !== []) {
            $this->db->pdo->exec('SAVEPOINT sparerow_swap');
            // With the checks off, the server neither refuses this nor deletes the rows that belong to them.
            $this->db->pdo->exec('SET SESSION foreign_key_checks = 0');
            try {
                foreach ($try as [$name, $row]) {
                    $table = $this->db->table($name);
                    $this->db->run("DELETE FROM {$table->sql()} WHERE {$table->whereKeys(1)}", $table->keyOf($row));
                }
            } finally {
                $this->db->pdo->exec('SET SESSION foreign_key_checks = 1');
            }
            [$left, $done] = $this->write(array_values(array_map(static fn (array $i) => [$i[0], $i[1], null], $try)));
            // A child has to wait for its parent when both are in the same table.
            for ($more = $done; $left !== [] && $more !== []; array_push($done, ...$more)) {
                [$left, $more] = $this->write(array_reverse($left));
            }
            if ($left === []) {
                return [array_values(array_diff_key($items, $try)), $done];
            }
            $this->db->pdo->exec('ROLLBACK TO SAVEPOINT sparerow_swap');
            $blocked = array_fill_keys(array_map(fn (array $i) => $i[0] . Table::id($this->db->table($i[0])->keyOf($i[1])), $left), true);
            $try = array_filter($try, fn (array $i) => !isset($blocked[$i[0] . Table::id($this->db->table($i[0])->keyOf($i[1]))]));
        }

        return [$items, []];
    }

    /**
     * @param non-empty-list<array{array{0: string, 1: list<?string>, 2: list<?string>|null, 3?: int}, array<int, ?string>}> $part rows of one table with the same new values
     * @return int|null null when written, or the error: 1452 for a missing parent, 1062 for a repeated unique value
     */
    private function put(array $part): ?int
    {
        [[$name, , $current], $values] = $part[0];
        $table = $this->db->table($name);
        $rows = array_map(static fn (array $p) => $p[0][1], $part);
        $this->wrote = true;
        try {
            $current === null ? $this->db->insert($table, $rows) : $this->db->update($table, array_map($table->keyOf(...), $rows), $values);
        } catch (\PDOException $e) {
            $code = $e->errorInfo[1] ?? 0;

            return $code === 1452 || $code === 1062 ? $code : throw $e;
        }

        return null;
    }

    /**
     * @param list<?string>|null $now
     * @param list<?string>|null $planned
     */
    private function matches(Table $table, ?array $now, ?array $planned): bool
    {
        return $now === null || $planned === null ? $now === $planned : $table->comparable($now) === $table->comparable($planned);
    }

    /** @return \Generator<int, array<string, array{b: list<?string>, a?: list<?string>|null}>> records by row id */
    private function records(string $name): \Generator
    {
        $table = $this->db->table($name);
        foreach (Copy::chunks(Copy::read($this->store->path($this->plan['id'], $this->plan['files'][$name]['file'])), self::CHUNK) as $chunk) {
            $records = [];
            foreach ($chunk as $record) {
                $records[Table::id($table->keyOf($record['b']))] = $record;
            }
            yield $records;
        }
    }

    /** @return \Generator<int, list<?string>> every row, in pages by primary key */
    private function stream(Table $table): \Generator
    {
        $sort = array_map($table->sortable(...), $table->key);
        $order = implode(', ', array_column($sort, 0));
        $values = implode(', ', array_column($sort, 1));
        $last = null;
        $seen = [];
        do {
            $where = $last === null ? '' : "WHERE ({$order}) > ({$values})";
            $rows = $this->db->rows("SELECT {$table->selectList()} FROM {$table->sql()} {$where} ORDER BY {$order} LIMIT 1000", $last ?? []);
            foreach ($rows as $row) {
                $id = Table::id($table->keyOf($row));
                if (isset($seen[$id])) {
                    throw Fail::stopped($this->shown($table->name, $id) . " came twice, so this table cannot be copied page by page. Take a full dump instead.");
                }
                $seen[$id] = true;
                yield $row;
            }
            $last = $rows === [] ? null : $table->keyOf($rows[count($rows) - 1]);
        } while (count($rows) === 1000);
        $all = (int) $this->db->value("SELECT COUNT(*) FROM {$table->sql()}");
        if ($all !== count($seen)) {
            throw Fail::stopped(count($seen) . " of {$all} rows of {$table->name} were read, so the copy would not be complete. Take a full dump instead.");
        }
    }

    private function needState(string ...$states): void
    {
        if (!in_array($this->plan['state'], $states, true)) {
            throw Fail::error("The plan is \"{$this->plan['state']}\", and this command needs \"" . implode('" or "', $states) . '".');
        }
    }

    private function needCopies(): void
    {
        foreach ($this->plan['files'] as $name => $file) {
            $path = $this->store->path($this->plan['id'], $file['file']);
            if (!is_file($path) || hash_file('sha256', $path) !== $file['sha256']) {
                throw Fail::stopped("The copy of {$name} is missing or damaged: {$path}. Nothing was done.");
            }
            if ($this->db->table($name)->schemaHash !== $file['schema']) {
                throw Fail::stopped("The columns of {$name} are not as they were at the snapshot: changed since, or described in another way by another server. Nothing was done.");
            }
        }
    }

    /** @param string $advice what to do when nobody knows whether COMMIT worked */
    private function transaction(callable $work, string $stateOnFailure, string $advice): void
    {
        $this->wrote = false;
        $this->db->pdo->beginTransaction();
        try {
            $work();
        } catch (\Throwable $e) {
            if ($this->db->pdo->inTransaction()) {
                $this->db->pdo->rollBack();
            }
            $plan = $this->store->read($this->plan['id']);
            $plan['state'] = $stateOnFailure;
            $this->store->write($plan['id'], $plan);
            $plain = array_filter(array_keys($plan['files']), fn (string $name) => strcasecmp($this->db->names()[$name], 'InnoDB') !== 0);
            if ($this->wrote && $plain !== []) {
                throw Fail::stopped($e->getMessage() . "\n" . implode(', ', $plain) . ' has no transactions, so what was already written there stays. Remove the cause and run the same command again.');
            }
            throw $e;
        }
        try {
            $this->db->pdo->commit();
        } catch (\Throwable $e) {
            // The server may have finished before the connection broke, so the new state stays: undo and check read the rows.
            throw Fail::stopped("The connection broke during COMMIT. {$advice} " . $e->getMessage());
        }
    }
}

/**
 * @param array<string, mixed> $byId
 * @return list<list<string>>
 */
function array_keys_to_list(array $byId): array
{
    return array_map(static fn (string|int $id) => json_decode((string) $id, true, 4, JSON_THROW_ON_ERROR), array_keys($byId));
}
