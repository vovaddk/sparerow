<?php

declare(strict_types=1);

/** @return array{string, string} decision ("" when the hook says nothing) and reason */
$ask = static function (string $command, string $tool = 'Bash', array $env = [], string $field = 'command'): array {
    $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/hooks/guard.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env + getenv());
    fwrite($pipes[0], json_encode(['tool_name' => $tool, 'cwd' => sys_get_temp_dir(), 'tool_input' => [$field => $command]], JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $output = (string) stream_get_contents($pipes[1]);
    same('', (string) stream_get_contents($pipes[2]), $command);
    same(0, proc_close($process), $command);
    $answer = $output === '' ? [] : json_decode($output, true, 8, JSON_THROW_ON_ERROR)['hookSpecificOutput'];

    return [$answer['permissionDecision'] ?? '', $answer['permissionDecisionReason'] ?? ''];
};

return [
    'guard asks about commands that change many rows' => [null, static function () use ($ask): void {
        foreach ([
            'mysql shop -e "DELETE FROM wp_posts WHERE post_title IN (SELECT post_title FROM t)"',
            'wp db query "UPDATE wp_posts SET post_status = \'draft\'"',
            'wp db query "delete p1 from wp_posts p1 join wp_posts p2 on p1.post_title = p2.post_title"',
            'mysql -u root shop -e "TRUNCATE orders"',
            'echo "DROP TABLE orders" | mysql shop',
            "mysql shop <<'SQL'\nDELETE FROM orders\nWHERE created_at < '2020-01-01';\nSQL",
            'mysql shop -e "DELETE FROM orders WHERE id = 5 OR 1 = 1"',
            'mysql shop -e "SELECT 1; /* fix */ UPDATE users SET role = 1 WHERE role = 2"',
            'wp post delete $(wp post list --post_type=post --format=ids) --force',
            'wp post list --format=ids | xargs -n1 wp post delete',
            'wp post delete 11 12 13',
            'for i in 1 2 3; do wp post update $i --post_status=draft; done',
            'wp search-replace old.example new.example',
            'wp --path=/var/www db reset --yes',
            'php artisan migrate:fresh --seed',
            "php artisan tinker --execute=\"App\\Models\\Post::where('locale', 'uk')->delete()\"",
            // Found by a reviewer: each of these got past the first version.
            'mysql shop -e "DELETE a, b, c FROM a JOIN b ON a.id = b.id JOIN c ON c.id = b.id"',
            'mysql shop -e "UPDATE a, b SET a.x = b.x"',
            "mysql -p'pa#ss' shop -e 'DELETE FROM orders'",
            'zcat dump.sql.gz | mysql shop',
            'mysqldump live | mysql shop',
            'wp post update $(wp post list --format=ids) --post_status=draft',
            'wp post update 11 12 13 --post_status=draft',
            'php sparerow.php check 20261228-101010-a-b1c2; wp db reset --yes',
            'docker compose exec -T db mysql -uroot shop -e "TRUNCATE orders"',
            'ssh web1 "cd /var/www && wp search-replace old.example new.example"',
            'bash -c "wp db reset --yes"',
            'SQL="DELETE FROM orders"; mysql shop -e "$SQL"',
            'mysql shop -e "$(cat missing.sql)"',
            // A security review found these.
            array_reduce(range(1, 5), static fn (string $inner) => "bash -c '" . str_replace("'", "'\\''", $inner) . "'", 'wp db reset --yes'),
            'mysql shop -e "/*M! DELETE FROM orders */"',
            'mysql shop -e "/*M!100100 DELETE FROM orders */"',
            'mysql shop -e "DELETE FROM orders WHERE id = 5 AND 1 XOR 1"',
            "bash <<'EOF'\nwp db reset --yes\nEOF",
            'echo "wp db reset --yes" | bash',
            // And these got past the second one.
            "mysql shop <<'SQL'\nINSERT INTO t VALUES ('" . str_repeat('long article ', 9000) . "');\nDELETE FROM orders;\nSQL",
            'sudo -u www-data wp db reset --yes',
            'sudo -u www-data php artisan migrate:fresh',
            'wp post list --format=ids | xargs -I{} wp post delete {}',
            'wp post delete {1..100}',
            'ssh -p 2222 user@host "wp db reset --yes"',
            'php8.2 artisan migrate:fresh',
            'php -dmemory_limit=-1 artisan migrate:fresh',
            'npx wp-env run cli wp db reset --yes',
            'mysql shop -e "UPDATE a SET x = (SELECT y FROM b WHERE id = 5)"',
            'mysql shop -e "DELETE FROM a WHERE id IN (SELECT id FROM b WHERE id = 5)"',
            'mysql shop -e "DELETE a FROM a JOIN b ON a.b = b.id WHERE b.id = 5"',
            "php <<'EOF'\n<?php (new PDO('x'))->exec('DELETE FROM orders');\nEOF",
            "wp eval-file - <<'EOF'\n<?php foreach (\$ids as \$id) { wp_delete_post(\$id); }\nEOF",
            "cat > fix.php <<'EOF'\n<?php foreach (\$ids as \$id) { wp_delete_post(\$id); }\nEOF\nwp eval-file fix.php",
            'php artisan tinker --execute="App\\Models\\Post::truncate()"',
            'php artisan tinker --execute="Post::destroy([1, 2, 3])"',
            'php artisan migrate:rollback',
            'su -c "wp db reset --yes" www-data',
            'su - deploy -c "php artisan migrate:fresh"',
            'mysql shop -e "ALTER TABLE orders DROP COLUMN note"',
            'mysql shop -e "INSERT INTO a SELECT * FROM b ON DUPLICATE KEY UPDATE x = 1"',
            'mysql shop -e "/*!50000 DROP TABLE orders */"',
            'mysql shop -e "WITH old AS (SELECT 1) DELETE FROM orders WHERE id IN (SELECT * FROM old)"',
            "php -r '\$db = new PDO(\"x\"); \$db->exec(\"DELETE FROM users WHERE role = 1\");'",
            "wp eval 'foreach (get_posts([\"numberposts\" => -1]) as \$p) { wp_delete_post(\$p->ID, true); }'",
        ] as $command) {
            same('ask', $ask($command)[0], $command);
        }
        same('ask', $ask('mysql shop -e "DELETE FROM a"', 'PowerShell')[0]);
        foreach (['foreach ($i in 1..3) { wp post delete $i --force }', "mysql shop -e @'\nDELETE FROM a\n'@", 'Get-Content missing.sql | & "C:\\mysql\\bin\\mysql.exe" shop', "mysql `\n shop -e 'TRUNCATE a'"] as $command) {
            same('ask', $ask($command, 'PowerShell')[0], $command);
        }
        same('ask', $ask('DELETE FROM users WHERE active = false', 'mcp__supabase__execute_sql', [], 'query')[0]);
    }],
    'guard keeps quiet about everything else' => [null, static function () use ($ask): void {
        foreach ([
            'mysql shop -e "SELECT * FROM orders WHERE status = \'closed\'"',
            'mysql shop -e "UPDATE orders SET status = \'paid\' WHERE id = 5"',
            'wp db query "DELETE FROM wp_posts WHERE ID = 12 LIMIT 1"',
            'wp post delete 12 --force',
            'wp search-replace old.example new.example --dry-run',
            'wp post list --post_type=post',
            'git commit -m "Delete from the list: update set of rules"',
            'grep -rn "DELETE FROM" src/',
            'php artisan migrate',
            'php artisan test --filter=delete',
            'npm run build && rm -rf dist',
            'mysql -e "UPDATE orders SET status = 1 WHERE id = 5" shop',
            'wp db query "UPDATE wp_posts SET post_status = 1 WHERE ID = 5" --allow-root --path=/var/www',
            "mysql shop -e \"UPDATE tags SET color = '#fff' WHERE id = 5\"",
            "mysql shop -e \"SELECT * FROM log WHERE line = 'x; DELETE FROM users'\"",
            'git commit -m "Ask for confirmation before wp plugin update"',
            'for f in *.php; do php -l $f; done; wp plugin update akismet',
            'for p in a b; do wp plugin update $p; done',
            'grep -rn "DELETE FROM users" database/mysql/',
            'grep -n "apply" skills/bulk-change/scripts/sparerow.php',
            'wp option update blogname "$NAME"',
            'mysqldump shop | gzip > shop.sql.gz',
            'php tests/run.php',
            'wp post delete 12 --force 2>&1',
            'wp post delete 12 --force 2>/dev/null',
            'wp eval \'echo "Update done";\'',
            'wp db reset --help',
            'php artisan migrate:fresh --help',
            'php artisan tinker --execute="Post::create([1])->update([2])"',
            'php artisan tinker --execute="Post::find(5)->delete()"',
            'php artisan tinker --execute="DB::table(\'posts\')->where(\'id\', 5)->update([1])"',
            'mysql shop -e "UPDATE orders SET note = 1 WHERE id = 5 AND status = 2"',
            'mysql shop -e "ALTER TABLE orders DROP INDEX number"',
            'ls {a,b} && { echo ok; }',
            'php skills/bulk-change/scripts/sparerow.php plan spec.json',
            'php skills/bulk-change/scripts/sparerow.php snapshot 20261228-101010-a-b1c2',
            'php skills/bulk-change/scripts/sparerow.php check 20261228-101010-a-b1c2',
        ] as $command) {
            same('', $ask($command)[0], $command);
        }
        same('', $ask('foreach ($f in 1..3) { php -l $f }; wp post delete 12', 'PowerShell')[0]);
        same('', $ask('SELECT * FROM users', 'mcp__supabase__execute_sql', [], 'query')[0]);
    }],
    'guard reads the files a command runs' => [null, static function () use ($ask): void {
        $file = sys_get_temp_dir() . '/sparerow-guard-' . getmypid() . '.sql';
        file_put_contents($file, "-- tidy up\nDELETE FROM wp_posts WHERE post_status = 'trash';");
        try {
            same('ask', $ask('mysql shop < ' . basename($file))[0]);
            same('ask', $ask('cat ' . basename($file) . ' | mysql shop')[0]);
            same('ask', $ask('mysql shop -e "source ' . basename($file) . '"')[0]);
            file_put_contents($file, "UPDATE wp_posts SET post_status = 'draft' WHERE ID = 5;");
            same('', $ask('mysql shop < ' . basename($file))[0]);
            $script = substr($file, 0, -4) . '.php';
            file_put_contents($script, '<?php $db = new PDO($dsn); $db->exec("DELETE FROM posts WHERE title = \'$title\'");');
            same('ask', $ask('php ' . basename($script))[0]);
            same('', $ask('php -l ' . basename($script))[0]);
            $shell = substr($file, 0, -4) . '.sh';
            file_put_contents($shell, "#!/bin/bash\ncd /var/www\nwp db reset --yes\n");
            foreach (['bash ', 'source ', '. ', './', 'sudo bash '] as $run) {
                same('ask', $ask($run . basename($shell))[0], $run);
            }
        } finally {
            array_map(unlink(...), glob(substr($file, 0, -4) . '.*') ?: []);
        }
    }],
    'guard can refuse or be turned off' => [null, static function () use ($ask): void {
        same('deny', $ask('mysql shop -e "TRUNCATE orders"', 'Bash', ['SPAREROW_GUARD' => 'deny'])[0]);
        same('ask', $ask('php sparerow.php apply 20261228-101010-a-b1c2', 'Bash', ['SPAREROW_GUARD' => 'deny'])[0]);
        same('', $ask('mysql shop -e "TRUNCATE orders"', 'Bash', ['SPAREROW_GUARD' => 'off'])[0]);
    }],
    'guard tells the person what apply will do' => ['laravel', static function (Bench $b) use ($ask): void {
        $id = $b->snapshot(['title' => 'Remove closed customers', 'table' => 'customers', 'action' => 'delete', 'where' => "name LIKE 'Bohdan%'", 'related' => ['visits.customer_id' => 'delete', 'notes.notable_id' => 'keep']]);
        [$decision, $reason] = $ask("php -d extension=pdo_mysql \"scripts/sparerow.php\" apply {$id}");
        same('ask', $decision);
        foreach (["S=scripts/sparerow.php; php \"\$S\" apply {$id}", "php scripts/sparerow.php \\\n  apply \\\n  {$id}", "php scripts/sparerow.php --json apply '{$id}'"] as $command) {
            same(['ask', $reason], $ask($command), $command);
        }
        // Whatever hides the verb, the plan or the options, a person is asked, and is not told something else.
        $bash = "bash -c 'php scripts/sparerow.php apply {$id}'";
        same(['ask', $reason], $ask($bash), $bash);
        foreach (["V=undo; php sparerow.php \$V {$id}", "php sparerow.php un\"do\" {$id}", "php sparerow.php un\\do {$id}", "sudo php sparerow.php undo {$id}"] as $command) {
            same(['ask', true], [($r = $ask($command))[0], str_contains($r[1], 'take back')], $command . $r[1]);
        }
        foreach (['php sparerow.php $VERB ' . $id, 'php sparerow.php apply $(ls)', 'ls | xargs php sparerow.php apply', 'find . -name x -exec php sparerow.php undo {} +'] as $command) {
            same('ask', $ask($command)[0], $command);
        }
        foreach (["php sparerow.php show {$id}", "php sparerow.php --help apply {$id}", 'git add sparerow.php', 'grep undo sparerow.php'] as $command) {
            same('', $ask($command)[0], $command);
        }
        $undo = $ask("php sparerow.php undo {$id} --conflicts=overwrite --conflicts=stop; echo --remove-added")[1];
        same([false, false], [str_contains($undo, 'replaces newer edits'), str_contains($undo, 'deletes rows that were added')], $undo);
        same(true, str_contains($ask("php sparerow.php undo {$id} \"--conflicts=over\"write")[1], 'replaces newer edits'));
        same(true, str_contains($ask("php sparerow.php undo {$id} --same-data --host=live.example")[1], '--host=live.example'));
        foreach (['SPAREROW_STORE=/nowhere php', 'export SPAREROW_STORE=/nowhere; php', 'env SPAREROW_STORE=/nowhere php'] as $start) {
            same(true, str_contains($ask("{$start} sparerow.php apply {$id}")[1], 'could not be read'), $start);
        }
        same(true, str_contains($ask("\$env:SPAREROW_STORE = '/nowhere'; php sparerow.php apply {$id}", 'PowerShell')[1], 'could not be read'));
        same(true, str_contains($ask("php sparerow.php apply {$id} --store=/nowhere --store='" . getenv('SPAREROW_STORE') . "'")[1], 'Remove closed customers'));
        $undo = $ask("php scripts/sparerow.php undo {$id} --conflicts=overwrite --remove-added")[1];
        same([true, true, false], [str_contains($undo, 'replaces newer edits'), str_contains($undo, 'deletes rows that were added'), str_contains($undo, 'outside the plan')], $undo);
        same(true, str_contains($ask("php scripts/sparerow.php forget {$id}")[1], 'the only copy'));
        $both = $ask("wp db reset --yes; php scripts/sparerow.php forget {$id}")[1];
        same([true, true], [str_contains($both, 'the only copy'), str_contains($both, 'wp db reset replaces')], $both);
        same('deny', $ask("php scripts/sparerow.php apply {$id} && wp db reset --yes", 'Bash', ['SPAREROW_GUARD' => 'deny'])[0]);
        foreach (['Remove closed customers: delete 3 rows of customers and 8 related rows', $b->database, 'will point at nothing'] as $text) {
            same(true, str_contains($reason, $text), $reason);
        }
    }],
];
