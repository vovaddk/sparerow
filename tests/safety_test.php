<?php

declare(strict_types=1);

// Each of these lost data, or said something untrue, in the version that an independent review looked at.

$ok = static function (array $result, int $exit = 0, string $text = ''): string {
    same([$exit, true], [$result[0], $text === '' || str_contains($result[1], $text)], $text . "\n" . $result[1]);

    return $result[1];
};

return [
    'big numbers in a key do not match their neighbours' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec('CREATE TABLE pairs (a bigint unsigned NOT NULL, b bigint NOT NULL, note varchar(20) NOT NULL, PRIMARY KEY (a, b)) ENGINE=InnoDB');
        $b->pdo->exec("INSERT INTO pairs VALUES (9007199254740992, -1, 'keep'), (9007199254740993, -1, 'go'), (9007199254740994, -1, 'keep'), (18446744073709551615, -9007199254740993, 'go'), (18446744073709551615, -9007199254740992, 'keep')");
        $before = $b->dump();
        // One row at a time as well: MySQL finds a neighbour only then, and MariaDB only with several.
        $id = $b->change(['table' => 'pairs', 'action' => 'delete', 'where' => 'a = 9007199254740993']);
        same(['0'], $b->column('SELECT COUNT(*) FROM pairs WHERE a = 9007199254740993'));
        $ok($b->run('undo', $id));
        same($before, $b->dump());
        $id = $b->change(['table' => 'pairs', 'action' => 'delete', 'where' => "note = 'go'", 'accept' => ['large-share' => 'the test table is this small']]);
        same(['keep', 'keep', 'keep'], $b->column('SELECT note FROM pairs'));
        $ok($b->run('undo', $id));
        same($before, $b->dump());
    }],
    'a table with an ENUM in its key is read whole' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec("CREATE TABLE slots (kind enum('z','a','m') NOT NULL, n int NOT NULL, note varchar(20) NOT NULL, PRIMARY KEY (kind, n)) ENGINE=InnoDB");
        $rows = [];
        foreach (['z', 'a', 'm'] as $kind) {
            foreach (range(1, 900) as $n) {
                $rows[] = "('{$kind}', {$n}, 'old')";
            }
        }
        $b->pdo->exec('INSERT INTO slots VALUES ' . implode(',', $rows));
        $before = $b->dump();
        $id = $b->snapshot(['table' => 'slots', 'action' => 'external', 'where' => 'n = 900']);
        $b->pdo->exec("UPDATE slots SET note = 'new' WHERE n = 900");
        $ok($b->run('check', $id));
        $ok($b->run('undo', $id));
        same($before, $b->dump());
    }],
    'a cascade into another database stops the plan' => ['laravel', static function (Bench $b): void {
        $other = $b->database . '_other';
        $b->pdo->exec("CREATE DATABASE {$other}");
        try {
            $b->pdo->exec("CREATE TABLE {$other}.badges (id int PRIMARY KEY, visit_id bigint unsigned NOT NULL, CONSTRAINT badges_visit FOREIGN KEY (visit_id) REFERENCES {$b->database}.visits (id) ON DELETE CASCADE) ENGINE=InnoDB");
            found("database:{$other}.badges", 'stop', $b->plan(['table' => 'visits', 'action' => 'delete', 'where' => 'id = 1']));
        } finally {
            $b->pdo->exec("DROP DATABASE {$other}");
        }
    }],
    'WordPress is recognised without the prefix, and on every site of a multisite' => ['wordpress', static function (Bench $b): void {
        foreach (['posts', 'postmeta', 'options', 'term_taxonomy', 'icl_translations'] as $table) {
            $b->pdo->exec("CREATE TABLE wp_2_{$table} LIKE wp_{$table}");
            $b->pdo->exec("INSERT INTO wp_2_{$table} SELECT * FROM wp_{$table}");
        }
        foreach (['wp_', 'wp_2_'] as $prefix) {
            foreach (['--prefix=', '--prefix=shop_'] as $wrong) {
                $plan = $b->plan(['table' => $prefix . 'posts', 'action' => 'delete', 'where' => "post_type = 'post'", 'dedupe' => ['by' => ['post_title']]], $wrong);
                found('dedupe-languages', 'block', $plan);
                found("related:{$prefix}postmeta.post_id", 'decide', $plan);
            }
        }
    }],
    'the copy of an outside command is never overwritten' => ['laravel', static function (Bench $b) use ($ok): void {
        $before = $b->dump();
        $id = $b->snapshot(['table' => 'visits', 'action' => 'external', 'where' => 'id = 1']);
        $b->pdo->exec('DELETE FROM visits');
        $ok($b->run('snapshot', $id), 1, 'already has its copy');
        $ok($b->run('check', $id), 3);
        $ok($b->run('undo', $id, '--outside=restore'));
        same($before, $b->dump());
    }],
    'apply looks again at why the rows were chosen' => ['laravel', static function (Bench $b) use ($ok): void {
        $unused = $b->snapshot(['table' => 'visits', 'action' => 'delete', 'where' => 'customer_id NOT IN (SELECT customer_id FROM tasks WHERE customer_id = 1)']);
        $closed = $b->snapshot(['table' => 'visits', 'action' => 'delete', 'where' => 'id = 2 AND customer_id IN (SELECT id FROM customers WHERE status = \'closed\')']);
        $copies = $b->snapshot(['table' => 'posts', 'action' => 'delete', 'where' => "title = 'Hosting'", 'dedupe' => ['by' => ['title', '@language']]]);
        $b->pdo->exec('UPDATE tasks SET customer_id = 1 WHERE id = 2');
        $b->pdo->exec('DELETE FROM tasks WHERE id = 1');
        $b->pdo->exec('UPDATE tasks SET customer_id = NULL WHERE id = 2');
        $b->pdo->exec("UPDATE customers SET status = 'active' WHERE id = 2");
        $ok($b->run('apply', $closed), 3, 'no longer match the condition');
        $ok($b->run('apply', $unused));
        // The copy that was going to stay is deleted by hand, so the other one is not a duplicate any more.
        $b->pdo->exec('DELETE FROM posts WHERE id = 1');
        $ok($b->run('apply', $copies), 3, 'was going to stay');
        same(['3'], $b->column('SELECT id FROM posts WHERE id = 3'));
    }],
    'a copy that was emptied is not the one to keep' => ['laravel', static function (Bench $b) use ($ok): void {
        $id = $b->snapshot(['table' => 'posts', 'action' => 'delete', 'where' => "title = 'Hosting'", 'dedupe' => ['by' => ['title', '@language']]]);
        $b->pdo->exec("UPDATE posts SET body = '' WHERE id = 1");
        $ok($b->run('apply', $id), 3, 'was going to stay');
        same(['Text'], $b->column('SELECT body FROM posts WHERE id = 3'));
    }],
    'a second check does not turn later edits into the work of the command' => ['laravel', static function (Bench $b) use ($ok): void {
        $id = $b->snapshot(['table' => 'customers', 'action' => 'external', 'where' => 'id IN (1, 5)']);
        $b->pdo->exec("UPDATE customers SET name = 'Command' WHERE id IN (1, 5)");
        $ok($b->run('check', $id));
        $b->pdo->exec("UPDATE customers SET name = 'A day of work' WHERE id = 1");
        $b->pdo->exec("INSERT INTO customers (id, name) VALUES (60, 'A visitor')");
        $ok($b->run('check', $id), 3, 'Changed after the first check: customers ["1"]');
        $ok($b->run('undo', $id, '--remove-added'), 3, 'customers ["1"] was changed after the change');
        $ok($b->run('undo', $id, '--conflicts=skip', '--remove-added'), 3);
        same(['A day of work', 'Daryna', 'A visitor'], $b->column('SELECT name FROM customers WHERE id IN (1, 5, 60) ORDER BY id'));
    }],
    'a related row that arrives while apply waits is not lost' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec('CREATE TABLE remarks (id int PRIMARY KEY, post_id bigint unsigned NOT NULL, FOREIGN KEY (post_id) REFERENCES posts (id) ON DELETE CASCADE) ENGINE=InnoDB');
        $b->pdo->exec('INSERT INTO remarks VALUES (1, 1)');
        $other = new PDO($b->dsn, $b->user, $b->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach ([['dedupe' => ['by' => ['title', '@language']], 'where' => "title = 'Hosting'"], ['where' => 'id = 3']] as $choice) {
            $id = $b->snapshot(['table' => 'posts', 'action' => 'delete'] + $choice);
            $other->beginTransaction();
            $other->exec('INSERT INTO remarks VALUES (2, 3)');
            $finish = $b->start('apply', $id);
            $waits = "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = '{$b->database}' AND INFO LIKE 'SELECT%FOR UPDATE'";
            for ($i = 0; $i < 200 && $b->column($waits)[0] === '0'; $i++) {
                usleep(50_000);
            }
            same(true, $i < 200, 'apply never waited for the lock');
            $other->commit();
            $ok($finish(), 3, 'Related rows in remarks');
            same(['1', '2'], $b->column('SELECT id FROM remarks ORDER BY id'));
            $b->pdo->exec('DELETE FROM remarks WHERE id = 2');
        }
    }],
    'undo does not call it done when the command ran after the check' => ['laravel', static function (Bench $b) use ($ok): void {
        $before = $b->dump();
        $id = $b->snapshot(['table' => 'customers', 'action' => 'external', 'where' => 'id IN (1, 5)']);
        // Too early: nothing has happened yet, and that settles nothing.
        $ok($b->run('check', $id), 3, 'Run your command first');
        $ok($b->run('undo', $id), 1);
        $b->pdo->exec("UPDATE customers SET name = 'Command' WHERE id = 1");
        $ok($b->run('check', $id), 3, 'Planned rows that did not change: 1');
        $b->pdo->exec("UPDATE customers SET name = 'Command' WHERE id = 5");
        $ok($b->run('undo', $id), 3, '--recheck');
        same(['Command'], $b->column('SELECT DISTINCT name FROM customers WHERE id IN (1, 5)'));
        $ok($b->run('undo', $id, '--outside=leave'), 0, 'Kept: 1 rows that were changed after the check');
        $ok($b->run('check', $id, '--recheck'), 3);
        $ok($b->run('undo', $id));
        same($before, $b->dump());
    }],
    'a new check does not hide an edit of a row that the command had changed' => ['laravel', static function (Bench $b) use ($ok): void {
        $id = $b->snapshot(['table' => 'customers', 'action' => 'external', 'where' => 'id IN (1, 2, 5)']);
        $b->pdo->exec("UPDATE customers SET name = 'Command' WHERE id IN (1, 2)");
        $ok($b->run('check', $id), 3);
        $b->pdo->exec("UPDATE customers SET name = 'A day of work' WHERE id = 1");
        $b->pdo->exec("UPDATE customers SET name = 'Command' WHERE id = 5");
        $output = $ok($b->run('check', $id, '--recheck'), 3, 'Changed AGAIN after the first check: customers ["1"]');
        same(true, str_contains($output, 'now counts as the work of your command: customers ["5"]'), $output);
        // Asking once more does not settle it either.
        $ok($b->run('check', $id, '--recheck'), 3, 'Changed AGAIN after the first check: customers ["1"]');
        $ok($b->run('undo', $id), 3, 'customers ["1"] was changed after the change');
        $ok($b->run('undo', $id, '--conflicts=skip'), 3, 'NOT restored: customers ["1"]');
        same(['A day of work'], $b->column("SELECT name FROM customers WHERE name IN ('A day of work', 'Command')"));
    }],
    'new rows are not deleted together with somebody\'s work' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec('CREATE TABLE remarks (id int PRIMARY KEY, post_id bigint unsigned NOT NULL, FOREIGN KEY (post_id) REFERENCES posts (id) ON DELETE CASCADE) ENGINE=InnoDB');
        $b->pdo->exec('INSERT INTO remarks VALUES (1, 1)');
        $id = $b->snapshot(['table' => 'posts', 'action' => 'external', 'where' => 'id = 1', 'watch' => ['remarks' => null]]);
        $b->pdo->exec("INSERT INTO posts (id, title, body) VALUES (500, 'New', ''), (501, 'New', ''), (502, 'New', '')");
        $b->pdo->exec("UPDATE posts SET title = 'Command' WHERE id = 1");
        // Undo gives this one its old post back, so it is not in the way.
        $b->pdo->exec('UPDATE remarks SET post_id = 502 WHERE id = 1');
        $b->run('check', $id);
        $b->pdo->exec('INSERT INTO remarks VALUES (2, 500)');
        $b->pdo->exec("UPDATE posts SET body = 'A day of work' WHERE id = 501");
        $ok($b->run('check', $id), 3, 'Changed after the first check: posts ["501"]');
        $ok($b->run('check', $id, '--recheck'), 3, 'Changed AGAIN after the first check: posts ["501"]');
        $undo = ['undo', $id, '--remove-added', '--outside=restore'];
        $b->pdo->exec('INSERT INTO remarks VALUES (3, 500)');
        $output = $ok($b->run(...$undo), 3, 'posts ["501"] is new and was changed after the check');
        same(true, str_contains($output, 'posts ["500"] is new, but remarks ["3"] points at it'), $output);
        $ok($b->run(...[...$undo, '--conflicts=skip']), 3, "Deleted new rows: 2\n");
        same(['500', '501'], $b->column('SELECT id FROM posts WHERE id >= 500 ORDER BY id'));
        same(['1', '3'], $b->column('SELECT id FROM remarks ORDER BY id'));
        same(['1'], $b->column('SELECT post_id FROM remarks WHERE id = 1'));
        // The comment stays under every policy. When it is gone, its post can go too.
        $output = $ok($b->run(...[...$undo, '--conflicts=overwrite']), 3, 'Overwritten: posts ["501"]');
        same(true, str_contains($output, 'NOT restored: posts ["500"] is new, but remarks ["3"] points at it'), $output);
        same(['1', '3'], $b->column('SELECT id FROM remarks ORDER BY id'));
        $b->pdo->exec('DELETE FROM remarks WHERE id = 3');
        $ok($b->run(...$undo));
        same([], $b->column('SELECT id FROM posts WHERE id >= 500'));
    }],
    'undo deletes new rows and nothing below them' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec('CREATE TABLE groups_ (id int PRIMARY KEY, code varchar(9) NOT NULL UNIQUE) ENGINE=InnoDB');
        $b->pdo->exec('CREATE TABLE members (id int PRIMARY KEY, code varchar(9) NOT NULL, FOREIGN KEY (code) REFERENCES groups_ (code) ON DELETE CASCADE ON UPDATE CASCADE) ENGINE=InnoDB');
        $b->pdo->exec('CREATE TABLE likes (id int PRIMARY KEY, member_id int NOT NULL, FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE) ENGINE=InnoDB');
        $b->pdo->exec("INSERT INTO groups_ VALUES (1, 'a'), (2, 'b')");
        $b->pdo->exec("INSERT INTO members VALUES (1, 'a'), (2, 'b')");
        $b->pdo->exec('INSERT INTO likes VALUES (1, 1)');
        $spec = ['table' => 'groups_', 'action' => 'external', 'where' => '1 = 1', 'watch' => ['members' => null, 'likes' => null], 'accept' => ['whole-table' => 'the test table is this small']];
        $before = $b->dump();
        // Undo renames the group, and with it the new member. That is not somebody's edit.
        $id = $b->snapshot($spec);
        $b->pdo->exec("UPDATE groups_ SET code = 'z' WHERE id = 1");
        $b->pdo->exec("INSERT INTO members VALUES (3, 'z')");
        $b->run('check', $id);
        $ok($b->run('undo', $id, '--remove-added', '--outside=restore'));
        same($before, $b->dump());
        // A new group takes the place of an old one, and old members now belong to it.
        $id = $b->snapshot($spec);
        $b->pdo->exec("UPDATE groups_ SET code = 'y' WHERE id = 1");
        $b->pdo->exec("INSERT INTO groups_ VALUES (3, 'a')");
        $b->pdo->exec("UPDATE members SET code = 'a' WHERE id = 1");
        $b->run('check', $id);
        foreach (['stop', 'skip', 'overwrite'] as $policy) {
            $ok($b->run('undo', $id, '--remove-added', '--outside=restore', "--conflicts={$policy}"), 3, 'groups_ ["3"] is new, but members ["1"] points at it');
            same([['1', '2'], ['1']], [$b->column('SELECT id FROM members ORDER BY id'), $b->column('SELECT id FROM likes')], $policy);
        }
    }],
    'a list that is cut short says so' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec('CREATE TABLE many (id int PRIMARY KEY, name varchar(20) NOT NULL) ENGINE=InnoDB');
        $b->pdo->exec('INSERT INTO many VALUES ' . implode(', ', array_map(static fn (int $i) => "({$i}, 'old')", range(1, 30))));
        $id = $b->snapshot(['table' => 'many', 'action' => 'external', 'where' => '1 = 1', 'accept' => ['whole-table' => 'the test table is this small']]);
        $b->pdo->exec("UPDATE many SET name = 'Command' WHERE id <= 5");
        $ok($b->run('check', $id), 3);
        $b->pdo->exec("UPDATE many SET name = 'A person' WHERE id > 5");
        $ok($b->run('check', $id, '--recheck'), 0, 'Only 20 of 25 changed rows are listed here. --json gives them all.');
    }],
    'a later edit does not stand in the way of rows outside the plan' => ['laravel', static function (Bench $b) use ($ok): void {
        $old = $b->column('SELECT name FROM customers WHERE id IN (1, 2) ORDER BY id');
        $id = $b->snapshot(['table' => 'customers', 'action' => 'external', 'where' => 'id = 1']);
        $b->pdo->exec("UPDATE customers SET name = 'Command' WHERE id IN (1, 2)");
        $ok($b->run('check', $id), 3, 'outside the plan: customers ["2"]');
        $b->pdo->exec("UPDATE customers SET name = 'A day of work' WHERE id = 5");
        $ok($b->run('undo', $id), 3, 'customers ["5"]');
        $ok($b->run('undo', $id, '--outside=leave'), 0, 'that the check saw changed: customers ["2"]');
        same(['Command', 'A day of work'], $b->column('SELECT name FROM customers WHERE id IN (2, 5) ORDER BY id'));
        $ok($b->run('undo', $id, '--outside=restore'), 0, 'changed after the check: customers ["5"]');
        same([...$old, 'A day of work'], $b->column('SELECT name FROM customers WHERE id IN (1, 2, 5) ORDER BY id'));
    }],
    'undo of an outside command asks about rows outside the plan' => ['laravel', static function (Bench $b) use ($ok): void {
        $id = $b->snapshot(['table' => 'customers', 'action' => 'external', 'where' => 'id = 1']);
        $b->pdo->exec("UPDATE customers SET name = 'Command' WHERE id = 1");
        $b->pdo->exec("UPDATE customers SET name = 'Somebody else' WHERE id = 5");
        $ok($b->run('check', $id), 3);
        $ok($b->run('undo', $id), 3, '--outside=leave');
        $ok($b->run('undo', $id, '--outside=leave'));
        same(['Andrii', 'Somebody else'], $b->column('SELECT name FROM customers WHERE id IN (1, 5) ORDER BY id'));
    }],
    'an undo that skipped rows can be finished later' => ['laravel', static function (Bench $b) use ($ok): void {
        $before = $b->dump();
        $id = $b->change(['table' => 'orders', 'action' => 'delete', 'where' => 'id IN (1, 4)', 'related' => ['notes.notable_id' => 'keep']]);
        $b->pdo->exec("INSERT INTO orders VALUES (50, 1, 'A-1', 1)");
        // Even "overwrite" cannot use a unique value twice, so this is not a success.
        $ok($b->run('undo', $id, '--conflicts=overwrite'), 3, 'NOT restored: orders ["1"]');
        same(['4'], $b->column('SELECT id FROM orders WHERE id IN (1, 4)'));
        $ok($b->run('check', $id), 3);
        $b->pdo->exec('DELETE FROM orders WHERE id = 50');
        $ok($b->run('undo', $id));
        $ok($b->run('check', $id));
        $ok($b->run('undo', $id));
        same($before, $b->dump());
    }],
    'a conflict in a table without transactions is found before the first write' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec("INSERT INTO old_log (message) VALUES ('a'), ('b'), ('c')");
        $id = $b->snapshot(['table' => 'old_log', 'action' => 'external', 'where' => 'id < 3', 'accept' => ['engine:old_log' => 'the test is about MyISAM']]);
        $b->pdo->exec("UPDATE old_log SET message = 'x' WHERE id < 3");
        $ok($b->run('check', $id));
        $b->pdo->exec("UPDATE old_log SET message = 'newer' WHERE id = 2");
        $ok($b->run('undo', $id), 3, 'old_log ["2"]');
        same(['x', 'newer', 'c'], $b->column('SELECT message FROM old_log ORDER BY id'));
        $ok($b->run('undo', $id, '--conflicts=skip'), 3);
        same(['a', 'newer', 'c'], $b->column('SELECT message FROM old_log ORDER BY id'));
    }],
    'unique values can move from row to row, there and back' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec('CREATE TABLE slides (id int PRIMARY KEY, position int NOT NULL UNIQUE) ENGINE=InnoDB');
        $b->pdo->exec('INSERT INTO slides VALUES (1, 1), (2, 2), (3, 3), (4, 9)');
        $before = $b->dump();
        foreach (['position + 1', 'position - 1'] as $move) {
            $id = $b->change(['table' => 'slides', 'action' => 'update', 'where' => 'id < 4', 'set_sql' => ['position' => $move], 'accept' => ['large-share' => 'the test table is this small']]);
            $ok($b->run('undo', $id));
            same($before, $b->dump());
        }
        $id = $b->snapshot(['table' => 'slides', 'action' => 'external', 'where' => 'id < 4']);
        $b->pdo->exec('UPDATE slides SET position = position + 1 WHERE id < 4 ORDER BY id DESC');
        $ok($b->run('check', $id));
        $ok($b->run('undo', $id));
        same($before, $b->dump());
    }],
    'an outside command that swaps unique values can be undone' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec('CREATE TABLE menu (id int PRIMARY KEY, position int NOT NULL UNIQUE) ENGINE=InnoDB');
        $b->pdo->exec('CREATE TABLE dishes (id int PRIMARY KEY, menu_id int NOT NULL, FOREIGN KEY (menu_id) REFERENCES menu (id) ON DELETE CASCADE) ENGINE=InnoDB');
        $b->pdo->exec('INSERT INTO menu VALUES (1, 1), (2, 2), (3, 3), (4, 4)');
        $b->pdo->exec('INSERT INTO dishes VALUES (1, 1), (2, 2)');
        $before = $b->dump();
        $id = $b->snapshot(['table' => 'menu', 'action' => 'external', 'where' => 'id < 4']);
        $swap = 'UPDATE menu SET position = position + 10 WHERE id < 4; UPDATE menu SET position = 2 WHERE id = 1; UPDATE menu SET position = 1 WHERE id = 2; UPDATE menu SET position = 5 WHERE id = 3';
        array_map($b->pdo->exec(...), explode(';', $swap));
        $ok($b->run('check', $id));
        // A newer row holds the old value of row 3: the other two come back, and row 3 must not get lost on the way.
        $b->pdo->exec('INSERT INTO menu VALUES (9, 3)');
        $ok($b->run('undo', $id), 3, 'menu ["3"] would repeat');
        $ok($b->run('undo', $id, '--conflicts=skip'), 3, 'NOT restored: menu ["3"]');
        same(['1', '2', '5', '4', '3'], $b->column('SELECT position FROM menu ORDER BY id'));
        $b->pdo->exec('DELETE FROM menu WHERE id = 9');
        $ok($b->run('undo', $id));
        same($before, $b->dump());
    }],
    'a swap between a parent and its child can be undone, but not past a trigger' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec('CREATE TABLE tree (id int PRIMARY KEY, parent_id int NULL, position int NOT NULL UNIQUE, FOREIGN KEY (parent_id) REFERENCES tree (id)) ENGINE=InnoDB');
        $b->pdo->exec('CREATE TABLE tree_notes (tree int PRIMARY KEY) ENGINE=InnoDB');
        $b->pdo->exec('INSERT INTO tree VALUES (1, NULL, 1), (2, 1, 2), (3, NULL, 4), (4, 3, 3), (5, 4, 5)');
        $b->pdo->exec('INSERT INTO tree_notes VALUES (1), (2)');
        $before = $b->dump();
        $swap = ['UPDATE tree SET position = position + 10', 'UPDATE tree SET position = 13 - position WHERE id < 3', 'UPDATE tree SET position = IF(id = 5, 4, IF(id = 4, 5, 3)) WHERE id > 2'];
        $spec = ['table' => 'tree', 'action' => 'external', 'where' => '1 = 1', 'accept' => ['whole-table' => 'the test table is this small']];
        $id = $b->snapshot($spec);
        array_map($b->pdo->exec(...), $swap);
        $ok($b->run('check', $id));
        $ok($b->run('undo', $id));
        same($before, $b->dump());
        $b->pdo->exec('CREATE TRIGGER tree_gone AFTER DELETE ON tree FOR EACH ROW DELETE FROM tree_notes WHERE tree = OLD.id');
        found('trigger:tree_gone', 'warn', $b->plan($spec));
        $id = $b->snapshot($spec);
        array_map($b->pdo->exec(...), $swap);
        $ok($b->run('check', $id));
        $ok($b->run('undo', $id), 3, 'tree has a trigger');
        // The way out that the message names.
        $b->pdo->exec('UPDATE tree SET position = 90 WHERE id = 1');
        $b->pdo->exec('UPDATE tree SET position = 91 WHERE id = 3');
        $ok($b->run('undo', $id, '--conflicts=overwrite'));
        same(['1', '2', '4', '3', '5'], $b->column('SELECT position FROM tree ORDER BY id'));
        same(['1', '2'], $b->column('SELECT tree FROM tree_notes ORDER BY tree'));
    }],
    'a table without transactions says exactly what came back' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec('CREATE TABLE plain (id int PRIMARY KEY, code char(1) NOT NULL UNIQUE) ENGINE=MyISAM');
        $b->pdo->exec("INSERT INTO plain VALUES (1, 'a'), (2, 'b'), (3, 'c'), (4, 'd')");
        $id = $b->snapshot(['table' => 'plain', 'action' => 'external', 'where' => 'id < 4', 'accept' => ['engine:plain' => 'the test is about MyISAM', 'large-share' => 'the test table is this small']]);
        $b->pdo->exec('DELETE FROM plain WHERE id < 4');
        $b->pdo->exec("INSERT INTO plain VALUES (9, 'c')");
        $ok($b->run('check', $id));
        $output = $ok($b->run('undo', $id, '--conflicts=skip'), 3, 'Restored 2 rows');
        same(true, str_contains($output, 'NOT restored: plain ["3"] would repeat a unique value that another row uses, perhaps one of the 1 new rows, which --remove-added deletes'), $output);
        same(['1', '2', '4', '9'], $b->column('SELECT id FROM plain ORDER BY id'));
    }],
    'links between tables of plugins are found too' => ['wordpress', static function (Bench $b): void {
        $b->pdo->exec('CREATE TABLE wp_bookings (id int PRIMARY KEY, name varchar(20) NOT NULL) ENGINE=InnoDB');
        $b->pdo->exec('CREATE TABLE wp_booking_items (id int PRIMARY KEY, booking_id int NOT NULL, post_id int NOT NULL) ENGINE=InnoDB');
        $b->pdo->exec("INSERT INTO wp_bookings VALUES (1, 'One'), (2, 'Two'), (3, 'Three')");
        $b->pdo->exec('INSERT INTO wp_booking_items VALUES (1, 1, 4), (2, 1, 4)');
        found('related:wp_booking_items.booking_id', 'decide', $b->plan(['table' => 'wp_bookings', 'action' => 'delete', 'where' => 'id = 1']));
        found('related:wp_booking_items.post_id', 'decide', $b->plan(['table' => 'wp_posts', 'action' => 'delete', 'where' => 'ID = 4']));
    }],
    'rows that are too long for one statement together are split' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec('CREATE TABLE photos (id int PRIMARY KEY, body longblob NOT NULL) ENGINE=InnoDB');
        foreach (range(1, 60) as $i) {
            $b->pdo->exec("INSERT INTO photos VALUES ({$i}, REPEAT(CHAR({$i}), 700000))");
        }
        $before = $b->column('SELECT MD5(body) FROM photos ORDER BY id');
        $id = $b->change(['table' => 'photos', 'action' => 'delete', 'where' => 'id > 1', 'accept' => ['large-share' => 'the test needs many bytes']]);
        $ok($b->run('undo', $id));
        same($before, $b->column('SELECT MD5(body) FROM photos ORDER BY id'));
    }],
    'a TIMESTAMP in the key and a clock that is not UTC need an answer' => ['laravel', static function (Bench $b): void {
        $b->pdo->exec('CREATE TABLE beats (id int NOT NULL, at timestamp NOT NULL, PRIMARY KEY (id, at)) ENGINE=InnoDB');
        $b->pdo->exec("INSERT INTO beats VALUES (1, '2026-01-01 00:00:00'), (2, '2026-02-01 00:00:00'), (3, '2026-02-01 00:00:00')");
        $plan = $b->plan(['table' => 'beats', 'action' => 'delete', 'where' => "at <= '2026-01-01'"]);
        same([['1', '2026-01-01 00:00:00']], $plan['keys']);
        $zone = $b->column("SELECT REPLACE(@@global.time_zone, 'SYSTEM', @@system_time_zone)")[0];
        same(!in_array($zone, ['+00:00', 'UTC'], true), in_array('clock', array_column($plan['findings'], 'id'), true));
    }],
    'old values that strict mode refuses still come back' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec("CREATE TABLE legacy (id int PRIMARY KEY, kind enum('a','b') NOT NULL, day date NOT NULL, settings json NULL) ENGINE=InnoDB");
        $b->pdo->exec("INSERT INTO legacy VALUES (1, 'wrong', '0000-00-00', JSON_OBJECT('price', 1.10)), (2, 'a', '2026-02-01', NULL)");
        same(['', 'a'], $b->column('SELECT kind FROM legacy ORDER BY id'));
        $before = $b->dump();
        $id = $b->snapshot(['table' => 'legacy', 'action' => 'external', 'where' => 'id = 1']);
        $b->pdo->exec('DELETE FROM legacy WHERE id = 1');
        $ok($b->run('check', $id));
        $ok($b->run('undo', $id));
        same([$before['legacy'][0]['kind'], $before['legacy'][0]['day']], [$b->column('SELECT kind FROM legacy WHERE id = 1')[0], $b->column('SELECT day FROM legacy WHERE id = 1')[0]]);
        same(['1'], $b->column("SELECT JSON_EXTRACT(settings, '$.price') = 1.1 FROM legacy WHERE id = 1"));
    }],
    'undo works after the database has moved, when asked to' => ['laravel', static function (Bench $b) use ($ok): void {
        $before = $b->dump();
        $id = $b->change(['table' => 'visits', 'action' => 'delete', 'where' => 'id = 1']);
        $file = "{$b->folder}/store/{$id}/plan.json";
        $plan = json_decode((string) file_get_contents($file), true);
        file_put_contents($file, json_encode(['identity' => "old-container / 3306 / {$b->database}"] + $plan));
        $ok($b->run('undo', $id), 3, '--same-data');
        $ok($b->run('check', $id, '--same-data'));
        $ok($b->run('undo', $id, '--port=1'), 1, 'saved in the plan');
        $ok($b->run('undo', $id, '--same-data', '--port=1'), 1, ':1');
        file_put_contents($file, json_encode(['source' => ['port' => 1] + $plan['source']] + json_decode((string) file_get_contents($file), true)));
        $ok($b->run('undo', $id, '--same-data', $b->connection[2]), 0, " at {$b->host}:{$b->port}");
        same($before, $b->dump());
    }],
    'a wp-config.php that decides while it runs is refused' => ['wordpress', static function (Bench $b) use ($ok): void {
        $spec = "{$b->folder}/spec.json";
        file_put_contents($spec, json_encode(['title' => 'x', 'table' => 'wp_posts', 'action' => 'delete', 'where' => 'ID = 1']));
        $defines = "define('DB_USER', 'u'); define('DB_PASSWORD', ''); define('DB_HOST', '127.0.0.1:1');";
        foreach (["if (file_exists('x.php')) include 'x.php';\nif (!defined('DB_NAME')) define('DB_NAME', 'live');", "defined('DB_NAME') || define('DB_NAME', 'live');", "@include 'x.php'; define('DB_NAME', 'live');", "if (\$x): define('DB_NAME', 'live'); endif;", "if (getenv('LIVE')) { define('DB_NAME', 'live'); } else { define('DB_NAME', 'local'); }", "defined('DB_NAME') || define('DB_NAME', 'a'); define('DB_NAME', 'b');", "define('DB_NAME', 'a'); if (\$x) { \$table_prefix = 'b_'; }"] as $code) {
            file_put_contents("{$b->folder}/wp-config.php", "<?php\n{$defines}\n{$code}\n");
            $ok($b->run('plan', $spec, "--wp={$b->folder}"), 1, 'only WordPress knows which value counts');
        }
        // A plain one is read, and then only the connection fails.
        file_put_contents("{$b->folder}/wp-config.php", "<?php\n{$defines}\ndefine('DB_NAME', 'a');\n\$table_prefix = 'wp_';\nif (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }\n");
        $ok($b->run('plan', $spec, "--wp={$b->folder}"), 1, 'Could not connect to a');
    }],
    'NOW() is the clock of the server, not UTC' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec('CREATE TABLE pages (id int PRIMARY KEY, seen datetime NULL, deleted_at datetime NULL, made timestamp NOT NULL) ENGINE=InnoDB');
        $b->pdo->exec('SET SESSION time_zone = @@global.time_zone');
        $b->pdo->exec('INSERT INTO pages VALUES (1, NOW() - INTERVAL 5 MINUTE, NULL, NOW()), (2, NOW() + INTERVAL 5 MINUTE, NULL, NOW()), (3, NOW() + INTERVAL 5 MINUTE, NULL, NOW())');
        $before = $b->dump();
        $id = $b->change(['table' => 'pages', 'action' => 'update', 'where' => 'seen < NOW()', 'set_sql' => ['deleted_at' => 'NOW()']]);
        same(['1'], $b->column('SELECT id FROM pages WHERE ABS(TIMESTAMPDIFF(SECOND, deleted_at, NOW())) < 120'));
        $ok($b->run('undo', $id));
        same($before, $b->dump());
    }],
    'rows are deleted in the order the foreign keys need' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec('CREATE TABLE bills (id int PRIMARY KEY, visit_id bigint unsigned NOT NULL, CONSTRAINT bills_visit FOREIGN KEY (visit_id) REFERENCES visits (id)) ENGINE=InnoDB');
        $b->pdo->exec('CREATE TABLE payments (id int PRIMARY KEY, visit_id bigint unsigned NOT NULL, bill_id int NOT NULL, CONSTRAINT pay_visit FOREIGN KEY (visit_id) REFERENCES visits (id), CONSTRAINT pay_bill FOREIGN KEY (bill_id) REFERENCES bills (id)) ENGINE=InnoDB');
        $b->pdo->exec('INSERT INTO bills VALUES (1, 1)');
        $b->pdo->exec('INSERT INTO payments VALUES (1, 1, 1)');
        $before = $b->dump();
        $id = $b->change(['table' => 'visits', 'action' => 'delete', 'where' => 'id = 1', 'related' => ['bills.visit_id' => 'delete', 'payments.visit_id' => 'delete', 'payments.bill_id' => 'delete']]);
        same([], $b->column('SELECT id FROM payments'));
        $ok($b->run('undo', $id));
        same($before, $b->dump());
    }],
    'names and mail addresses stay out of the report, also as a key' => ['laravel', static function (Bench $b) use ($ok): void {
        $b->pdo->exec("CREATE TABLE people (email varchar(100) PRIMARY KEY, full_name varchar(100) NOT NULL, name varchar(100) NOT NULL, iban varchar(40) NOT NULL, active int NOT NULL) ENGINE=InnoDB");
        $b->pdo->exec("INSERT INTO people VALUES ('iryna@example.test', 'Iryna Invented', 'Iryna', 'UA000', 1), ('pavlo@example.test', 'Pavlo Invented', 'Pavlo', 'UA111', 1)");
        $file = "{$b->folder}/spec.json";
        foreach ([['action' => 'delete'], ['action' => 'update', 'set' => ['full_name' => 'X', 'name' => 'X', 'iban' => 'X']]] as $action) {
            file_put_contents($file, json_encode(['title' => 'People', 'table' => 'people', 'where' => "email LIKE 'iryna%'", 'accept' => ['large-share' => 'the test table is this small']] + $action));
            $output = $ok($b->run('plan', $file, ...$b->connection));
            same(0, preg_match('/Iryna|iryna@|UA000/', $output), $output);
            $plan = $b->plan(['title' => 'People', 'table' => 'people', 'where' => "email LIKE 'iryna%'", 'accept' => ['large-share' => 'the test table is this small']] + $action);
            $ok($b->run('snapshot', $plan['id']));
            $b->pdo->exec('UPDATE people SET active = active + 1');
            $ok($b->run('apply', $plan['id']), 3, 'people ["(hidden)"] has changed since the snapshot');
        }
    }],
    'serialized data in a BLOB column is checked too' => ['laravel', static function (Bench $b): void {
        $b->pdo->exec('CREATE TABLE sessions (id int PRIMARY KEY, payload blob NOT NULL) ENGINE=InnoDB');
        $b->pdo->prepare('INSERT INTO sessions VALUES (1, ?)')->execute([serialize(['url' => 'http://old.example'])]);
        found('serialized:payload', 'stop', $b->plan(['table' => 'sessions', 'action' => 'update', 'where' => 'id = 1', 'set_sql' => ['payload' => "REPLACE(payload, 'old.example', 'new-shop.example')"]]));
    }],
    '"*" does not decide about comments, because readers wrote them' => ['wordpress', static function (Bench $b): void {
        $spec = ['table' => 'wp_posts', 'action' => 'delete', 'where' => 'ID = 21', 'related' => ['*' => 'delete', 'wp_posts.post_parent' => 'keep']];
        found('related:wp_comments.comment_post_ID', 'decide', $b->plan($spec));
        $spec['related']['wp_comments.comment_post_ID'] = 'delete';
        same(0, $b->plan($spec)['exit']);
    }],
];
