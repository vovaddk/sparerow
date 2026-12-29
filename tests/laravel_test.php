<?php

declare(strict_types=1);

$closed = ['table' => 'customers', 'action' => 'delete', 'where' => "name LIKE 'Bohdan%'"];
$decided = ['related' => ['visits.customer_id' => 'delete', 'notes.notable_id' => 'delete']];

return [
    'cascades, links and orphans are found, deleted and restored' => ['laravel', static function (Bench $b) use ($closed, $decided): void {
        $before = $b->dump();
        $plan = $b->plan($closed);
        found('related:visits.customer_id', 'decide', $plan);
        found('related:notes.notable_id', 'decide', $plan);
        $related = array_column($plan['affected']['related'], 'rows', 'id');
        ksort($related);
        same(['notes.notable_id' => 2, 'order_items.order_id' => 3, 'orders.customer_id' => 3, 'tasks.customer_id' => 1, 'visits.customer_id' => 2], $related);
        $id = $b->change($closed + $decided);
        same(['1', '5'], $b->column('SELECT id FROM customers ORDER BY id'));
        same(['1'], $b->column('SELECT id FROM order_items'));
        same([null], $b->column('SELECT customer_id FROM tasks WHERE id = 2'));
        same(0, ($r = $b->run('undo', $id))[0], $r[1]);
        same($before, $b->dump());
    }],
    'a choice about a SET NULL or CASCADE link is followed or refused' => ['laravel', static function (Bench $b) use ($closed, $decided): void {
        $before = $b->dump();
        $spec = $closed;
        $spec['related'] = $decided['related'] + ['tasks.customer_id' => 'delete'];
        $id = $b->change($spec);
        same(['1', '3'], $b->column('SELECT id FROM tasks ORDER BY id'));
        same(0, $b->run('undo', $id)[0]);
        same($before, $b->dump());
        $spec['related'] = $decided['related'] + ['orders.customer_id' => 'keep', 'tusks.customer_id' => 'keep'];
        $plan = $b->plan($spec);
        found('related:orders.customer_id', 'stop', $plan);
        found('unused:tusks.customer_id', 'warn', $plan);
    }],
    'rows kept on purpose are reported' => ['laravel', static function (Bench $b) use ($closed): void {
        $plan = $b->plan($closed + ['related' => ['visits.customer_id' => 'keep', 'notes.notable_id' => 'keep']]);
        same(0, $plan['exit']);
        found('orphans:visits.customer_id', 'warn', $plan);
    }],
    'a foreign key that forbids the change stops it' => ['laravel', static function (Bench $b): void {
        $plan = $b->plan(['table' => 'customers', 'action' => 'delete', 'where' => 'id = 5']);
        found('related:invoices.customer_id', 'stop', $plan);
        same(0, $b->plan(['table' => 'customers', 'action' => 'delete', 'where' => 'id = 5', 'related' => ['invoices.customer_id' => 'delete']])['exit']);
    }],
    'every column type comes back exactly' => ['laravel', static function (Bench $b): void {
        $before = $b->dump();
        $id = $b->change(['table' => 'oddities', 'action' => 'delete', 'where' => '1 = 1', 'accept' => ['whole-table' => 'the test needs every type']]);
        same([], $b->dump()['oddities']);
        same(0, ($r = $b->run('undo', $id))[0], $r[1]);
        same($before, $b->dump());
        $id = $b->change(['table' => 'oddities', 'action' => 'update', 'where' => 'kind IS NOT NULL', 'set' => ['raw' => "x'y", 'flags' => 7, 'ratio' => '0.7', 'price' => '1.5', 'settings' => '{"b": 1}', 'words' => null]]);
        same(['1.5000', '1.5000'], $b->column('SELECT price FROM oddities WHERE kind IS NOT NULL'));
        same(['7', '7'], $b->column('SELECT flags + 0 FROM oddities WHERE kind IS NOT NULL'));
        same(["x'y", "x'y"], $b->column('SELECT raw FROM oddities WHERE kind IS NOT NULL'));
        same(0, ($r = $b->run('undo', $id))[0], $r[1]);
        same($before, $b->dump());
    }],
    'an update touches only rows that differ, and undo restores updated_at' => ['laravel', static function (Bench $b): void {
        $before = $b->dump();
        $plan = $b->plan(['table' => 'customers', 'action' => 'update', 'where' => '1 = 1', 'set' => ['status' => 'closed'], 'accept' => ['whole-table' => 'every customer is closed now']]);
        same([['1']], $plan['keys']);
        same(4, $plan['counts']['unchanged']);
        $id = $b->change($plan['spec']);
        same(['0'], $b->column("SELECT COUNT(*) FROM customers WHERE status <> 'closed'"));
        same(['1'], $b->column("SELECT COUNT(*) FROM customers WHERE updated_at > '2026-01-01 10:00:00'"));
        same(0, $b->run('check', $id)[0]);
        same(0, $b->run('undo', $id)[0]);
        same($before, $b->dump());
    }],
    'a value that does not fit is refused before any change' => ['laravel', static function (Bench $b): void {
        $before = $b->dump();
        $plan = $b->plan(['table' => 'customers', 'action' => 'update', 'where' => 'id = 1', 'set' => ['status' => str_repeat('long', 10)]]);
        [$exit, $output] = $b->run('snapshot', $plan['id']);
        same([2, true], [$exit, str_contains($output, 'refuses a new value')], $output);
        same($before, $b->dump());
    }],
    'breaking JSON is stopped' => ['laravel', static function (Bench $b): void {
        $b->pdo->exec("INSERT INTO posts VALUES (20, 'en', 'Settings', '{\"url\":\"a\"}')");
        found('json:body', 'stop', $b->plan(['table' => 'posts', 'action' => 'update', 'where' => 'id = 20', 'set_sql' => ['body' => "REPLACE(body, 'a', '\"')"]]));
    }],
    'duplicates: language column, letters й and и, empty and different values' => ['laravel', static function (Bench $b): void {
        $spec = ['table' => 'posts', 'action' => 'delete', 'dedupe' => ['by' => ['title']]];
        $plan = $b->plan($spec);
        found('dedupe-languages', 'block', $plan);
        found('dedupe-content', 'block', $plan);
        found('dedupe-empty', 'block', $plan);
        $spec['dedupe']['by'][] = '@language';
        $spec['where'] = 'title IS NOT NULL';
        $plan = $b->plan($spec);
        found('dedupe-collation', 'block', $plan);
        $spec['dedupe']['exact'] = true;
        $plan = $b->plan($spec);
        same([['3']], $plan['keys']);
        same(0, $plan['exit'], json_encode($plan['findings']) ?: '');
        $spec['dedupe']['keep'] = 'highest';
        same([['1']], $b->plan($spec)['keys']);
    }],
    'a change after the snapshot stops apply' => ['laravel', static function (Bench $b) use ($closed, $decided): void {
        foreach (["UPDATE customers SET name = 'Bohdana' WHERE id = 2", "INSERT INTO orders VALUES (9, 2, 'A-9', 1)", "INSERT INTO visits VALUES (9, 3, '/new')", "UPDATE order_items SET title = 'Big spoon' WHERE id = 4"] as $sql) {
            $id = $b->snapshot($closed + $decided);
            $b->pdo->beginTransaction();
            $b->pdo->exec($sql);
            $b->pdo->commit();
            $before = $b->dump();
            [$exit, $output] = $b->run('apply', $id);
            same([3, true], [$exit, str_contains($output, 'Nothing was changed')], $sql . $output);
            same($before, $b->dump(), $sql);
        }
    }],
    'undo does not overwrite newer work unless told to' => ['laravel', static function (Bench $b): void {
        $before = $b->dump();
        $id = $b->change(['table' => 'customers', 'action' => 'update', 'where' => 'id IN (1, 5)', 'set' => ['name' => 'Hidden', 'email' => null]]);
        $b->pdo->exec("UPDATE customers SET name = 'Newer' WHERE id = 1");
        $now = $b->dump();
        [$exit, $output] = $b->run('undo', $id);
        same([3, true], [$exit, str_contains($output, 'customers ["1"] was changed after the change')], $output);
        same($now, $b->dump());
        same(3, $b->run('undo', $id, '--conflicts=skip')[0]);
        same(['Newer', 'Daryna'], $b->column('SELECT name FROM customers WHERE id IN (1, 5) ORDER BY id'));
        $b->pdo->exec("UPDATE customers SET name = 'Andrii', email = 'a@example.test', updated_at = '2026-01-01 10:00:00' WHERE id = 1");
        same($before, $b->dump());
        $id = $b->change(['table' => 'customers', 'action' => 'update', 'where' => 'id = 1', 'set' => ['name' => 'Hidden']]);
        $b->pdo->exec("UPDATE customers SET name = 'Newer' WHERE id = 1");
        same(0, $b->run('undo', $id, '--conflicts=overwrite')[0]);
        same($before, $b->dump());
    }],
    'undo reports a unique value taken by a newer row' => ['laravel', static function (Bench $b): void {
        $id = $b->change(['table' => 'orders', 'action' => 'delete', 'where' => 'id = 1', 'related' => ['notes.notable_id' => 'keep']]);
        $b->pdo->exec("INSERT INTO orders VALUES (50, 1, 'A-1', 1)");
        [$exit, $output] = $b->run('undo', $id);
        same([3, true], [$exit, str_contains($output, 'would repeat a unique value')], $output);
    }],
    'undo reports a parent that is gone' => ['laravel', static function (Bench $b): void {
        $id = $b->change(['table' => 'orders', 'action' => 'delete', 'where' => 'id = 1']);
        $b->pdo->exec('DELETE FROM customers WHERE id = 1');
        [$exit, $output] = $b->run('undo', $id);
        same([3, true], [$exit, str_contains($output, 'no longer exists')], $output);
    }],
    'triggers need an answer, and hidden writes to the same table are caught' => ['laravel', static function (Bench $b): void {
        $spec = ['table' => 'visits', 'action' => 'delete', 'where' => 'id = 1'];
        $b->pdo->exec("CREATE TRIGGER visits_gone AFTER DELETE ON visits FOR EACH ROW INSERT INTO audit (message) VALUES ('gone')");
        found('trigger:visits_gone', 'block', $b->plan($spec));
        $before = $b->dump();
        $b->snapshot($spec + ['accept' => ['trigger:visits_gone' => 'the audit line is wanted']]);
        same($before, $b->dump(), 'the rehearsal must leave nothing');
    }],
    'the outside of the plan is really proven' => ['laravel', static function (Bench $b): void {
        // A trigger on another table of the plan changes a row nobody planned.
        $b->pdo->exec("CREATE TRIGGER items_gone AFTER DELETE ON order_items FOR EACH ROW UPDATE tasks SET title = 'Hijacked' WHERE id = 3");
        $before = $b->dump();
        $plan = $b->plan(['table' => 'customers', 'action' => 'delete', 'where' => 'id = 1', 'related' => ['visits.customer_id' => 'delete'], 'accept' => ['trigger:items_gone' => 'pretend nobody read this']]);
        same(0, $plan['exit'], json_encode($plan) ?: '');
        [$exit, $output] = $b->run('snapshot', $plan['id']);
        same([3, true], [$exit, str_contains($output, 'Rows of tasks outside the plan changed too')], $output);
        same($before, $b->dump());
    }],
    'tables without transactions or keys are refused' => ['laravel', static function (Bench $b): void {
        $b->pdo->exec("INSERT INTO old_log (message) VALUES ('a'), ('b')");
        found('engine:old_log', 'stop', $b->plan(['table' => 'old_log', 'action' => 'delete', 'where' => 'id = 1']));
        same(true, str_contains($b->plan(['table' => 'no_key', 'action' => 'delete', 'where' => '1 = 1'])['error'], 'no primary key'));
    }],
    'whole table, wrong count, no rows and too many rows' => ['laravel', static function (Bench $b): void {
        found('whole-table', 'block', $b->plan(['table' => 'visits', 'action' => 'delete', 'where' => '1 = 1']));
        found('expect', 'stop', $b->plan(['table' => 'visits', 'action' => 'delete', 'where' => 'id = 1', 'expect' => 2]));
        found('empty', 'stop', $b->plan(['table' => 'visits', 'action' => 'delete', 'where' => 'id = 100']));
        found('too-many', 'stop', $b->plan(['table' => 'visits', 'action' => 'delete', 'where' => 'id > 1'], '--max-rows=1'));
        same(2, $b->plan(['table' => 'customers', 'action' => 'delete', 'where' => 'id = 2'], '--max-rows=3')['code']);
    }],
    'planning cannot write, and keys cannot be changed' => ['laravel', static function (Bench $b): void {
        $b->pdo->exec('CREATE FUNCTION sneaky() RETURNS int DETERMINISTIC MODIFIES SQL DATA BEGIN DELETE FROM visits; RETURN 1; END');
        $before = $b->dump();
        same(1, $b->plan(['table' => 'customers', 'action' => 'delete', 'where' => 'sneaky() = 1'])['code']);
        same(1, $b->plan(['table' => 'customers', 'action' => 'delete', 'where' => '1 = 1); DELETE FROM visits; -- '])['code']);
        same(2, $b->plan(['table' => 'customers', 'action' => 'update', 'where' => 'id = 1', 'set' => ['id' => 100]])['code']);
        same($before, $b->dump());
    }],
    'a damaged copy, another database and a changed table stop the run' => ['laravel', static function (Bench $b): void {
        $spec = ['table' => 'visits', 'action' => 'delete', 'where' => 'id = 1'];
        $id = $b->snapshot($spec);
        $plan = json_decode((string) file_get_contents("{$b->folder}/store/{$id}/plan.json"), true);
        $copy = "{$b->folder}/store/{$id}/{$plan['files']['visits']['file']}";
        $good = (string) file_get_contents($copy);
        file_put_contents($copy, substr($good, 0, -4));
        same(3, $b->run('apply', $id)[0]);
        file_put_contents($copy, $good);
        file_put_contents("{$b->folder}/store/{$id}/plan.json", json_encode(['identity' => 'other / 3306 / shop'] + $plan));
        [$exit, $output] = $b->run('apply', $id);
        same([3, true], [$exit, str_contains($output, 'other / 3306 / shop')], $output);
        file_put_contents("{$b->folder}/store/{$id}/plan.json", json_encode($plan));
        $b->pdo->exec('ALTER TABLE visits MODIFY page varchar(20) NOT NULL');
        same(3, $b->run('apply', $id)[0]);
        same(['3'], $b->column('SELECT COUNT(*) FROM visits'));
    }],
    'private values stay out of the report' => ['laravel', static function (Bench $b): void {
        $file = "{$b->folder}/spec.json";
        file_put_contents($file, json_encode(['title' => 'Mail', 'table' => 'customers', 'action' => 'update', 'where' => 'id = 1', 'set' => ['email' => 'new@example.test']]));
        $output = $b->run('plan', $file, ...$b->connection)[1];
        same([false, true], [str_contains($output, 'a@example.test'), str_contains($output, '(hidden)')], $output);
    }],
    'forget deletes the copies, and a strange id cannot leave the store' => ['laravel', static function (Bench $b): void {
        $id = $b->snapshot(['table' => 'visits', 'action' => 'delete', 'where' => 'id = 1']);
        same(1, $b->run('forget', '../' . $id)[0]);
        same(true, str_contains($b->run('list')[1], $id));
        same(0, $b->run('forget', $id)[0]);
        same(false, is_dir("{$b->folder}/store/{$id}"));
    }],
];
