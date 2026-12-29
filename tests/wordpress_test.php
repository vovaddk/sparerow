<?php

declare(strict_types=1);

$byTitle = ['table' => 'wp_posts', 'action' => 'delete', 'where' => "post_type = 'post'", 'dedupe' => ['by' => ['post_title', 'post_type']]];
$everything = ['related' => ['*' => 'delete', 'wp_posts.post_parent' => 'keep', 'wp_comments.comment_post_ID' => 'delete']];

return [
    'dedupe by title is stopped because translations share titles' => ['wordpress', static function (Bench $b) use ($byTitle): void {
        $before = $b->dump();
        $plan = $b->plan($byTitle);
        same(2, $plan['exit']);
        same(6, count($plan['keys']));
        found('dedupe-languages', 'block', $plan);
        found('languages', 'block', $plan);
        same(['en' => 3, 'uk' => 3], $plan['breakdown']['language']);
        same([2, true], [($r = $b->run('snapshot', $plan['id']))[0], str_contains($r[1], 'dedupe-languages')]);
        same($before, $b->dump());
    }],
    'dedupe with the language finds only real duplicates' => ['wordpress', static function (Bench $b) use ($byTitle, $everything): void {
        $before = $b->dump();
        $spec = $byTitle;
        $spec['dedupe']['by'][] = '@language';
        $plan = $b->plan($spec);
        same([['21'], ['22'], ['23']], $plan['keys']);
        found('related:wp_postmeta.post_id', 'decide', $plan);
        found('related:wp_posts.post_parent', 'decide', $plan);
        $id = $b->change($spec + $everything + ['expect' => 3]);
        same(['1', '2', '3', '4', '5', '6', '11', '12', '13', '14', '15', '16', '31', '32'], $b->column('SELECT ID FROM wp_posts ORDER BY ID'));
        same(['0'], $b->column('SELECT COUNT(*) FROM wp_postmeta WHERE post_id IN (21, 22, 23)'));
        same(['0'], $b->column('SELECT COUNT(*) FROM wp_commentmeta'));
        same(['12'], $b->column('SELECT COUNT(*) FROM wp_icl_translations'));
        same(0, $b->run('check', $id)[0]);
        same(0, $b->run('undo', $id)[0]);
        same($before, $b->dump());
    }],
    'the same through Polylang' => ['wordpress', static function (Bench $b) use ($byTitle): void {
        $b->pdo->exec('DROP TABLE wp_icl_translations');
        $b->pdo->exec("INSERT INTO wp_terms VALUES (50, 'English', 'en'), (51, 'Українська', 'uk'), (60, 'pll_1', 'pll_1')");
        $b->pdo->exec("INSERT INTO wp_term_taxonomy VALUES (50, 50, 'language', '', 0, 0), (51, 51, 'language', '', 0, 0), (60, 60, 'post_translations', 'a:2:{s:2:\"en\";i:1;s:2:\"uk\";i:11;}', 0, 2)");
        $b->pdo->exec("INSERT INTO wp_term_relationships SELECT ID, IF(ID BETWEEN 11 AND 16, 51, 50), 0 FROM wp_posts WHERE post_type = 'post'");
        $b->pdo->exec('INSERT INTO wp_term_relationships VALUES (1, 60, 0), (11, 60, 0)');
        found('dedupe-languages', 'block', $b->plan($byTitle));
        $spec = $byTitle;
        $spec['dedupe']['by'][] = '@language';
        same([['21'], ['22'], ['23']], $b->plan($spec)['keys']);
        found('translations', 'warn', $b->plan(['table' => 'wp_posts', 'action' => 'delete', 'where' => 'ID = 1']));
    }],
    'a deleted translation leaves a note about the others' => ['wordpress', static function (Bench $b): void {
        $plan = $b->plan(['table' => 'wp_posts', 'action' => 'delete', 'where' => 'ID IN (4, 5)']);
        found('translations', 'warn', $plan);
    }],
    'replacing text inside serialized data is stopped' => ['wordpress', static function (Bench $b): void {
        $replace = static fn (string $table, string $column) => ['table' => $table, 'action' => 'update', 'where' => "{$column} LIKE '%old.example%'", 'set_sql' => [$column => "REPLACE({$column}, 'old.example', 'new-shop.example')"]];
        $plan = $b->plan($replace('wp_postmeta', 'meta_value'));
        found('serialized:meta_value', 'stop', $plan);
        found('serialized:option_value', 'stop', $b->plan($replace('wp_options', 'option_value')));
        // Accepting does not open this one.
        same(2, $b->plan($replace('wp_postmeta', 'meta_value') + ['accept' => ['serialized:meta_value' => 'I really want this to happen']])['exit']);
        $before = $b->dump();
        $id = $b->change($replace('wp_posts', 'guid') + ['accept' => ['languages' => 'the address changes in every language']]);
        same(['http://new-shop.example/?p=1'], $b->column('SELECT guid FROM wp_posts WHERE ID = 1'));
        same(0, $b->run('undo', $id)[0]);
        same($before, $b->dump());
    }],
    'an outside command is compared with the plan and undone' => ['wordpress', static function (Bench $b): void {
        $before = $b->dump();
        $id = $b->snapshot(['table' => 'wp_posts', 'action' => 'external', 'where' => 'ID IN (21, 22, 23)']);
        same(1, $b->run('apply', $id)[0]);
        $b->pdo->exec('DELETE FROM wp_posts WHERE ID IN (21, 22, 23)');
        $b->pdo->exec('DELETE FROM wp_postmeta WHERE post_id IN (21, 22, 23)');
        $b->pdo->exec('UPDATE wp_posts SET post_parent = 0 WHERE ID = 31');
        same(0, ($r = $b->run('check', $id))[0], $r[1]);
        same(0, ($r = $b->run('undo', $id))[0], $r[1]);
        same($before, $b->dump());
    }],
    'watched tables can have planned changes too' => ['wordpress', static function (Bench $b): void {
        $before = $b->dump();
        $id = $b->snapshot(['table' => 'wp_posts', 'action' => 'external', 'where' => "guid LIKE '%old.example%' AND ID < 10", 'watch' => ['wp_options' => "option_name = 'siteurl'"]]);
        $b->pdo->exec("UPDATE wp_posts SET guid = REPLACE(guid, 'old.example', 'new.example') WHERE ID < 10");
        same([3, true], [($r = $b->run('check', $id))[0], str_contains($r[1], 'Planned rows that did not change: 1')], $r[1]);
        $b->pdo->exec("UPDATE wp_options SET option_value = 'http://new.example' WHERE option_name = 'siteurl'");
        same(0, ($r = $b->run('check', $id, '--recheck'))[0], $r[1]);
        $b->pdo->exec("UPDATE wp_options SET option_value = '' WHERE option_name = 'widget_links'");
        same([3, true], [($r = $b->run('check', $id, '--recheck'))[0], str_contains($r[1], 'outside the plan: wp_options ["2"] changed')], $r[1]);
        same(0, $b->run('undo', $id, '--outside=restore')[0]);
        same($before, $b->dump());
    }],
    'an outside command that breaks a nested value is caught' => ['wordpress', static function (Bench $b): void {
        $inner = static fn (string $url) => serialize(['logo' => $url]);
        $b->pdo->prepare("INSERT INTO wp_options (option_name, option_value) VALUES ('nested', ?)")->execute([serialize(['title' => 'Shop', 'inner' => $inner('http://old.example/a.png')])]);
        $id = $b->snapshot(['table' => 'wp_options', 'action' => 'external', 'where' => "option_name = 'nested'"]);
        $write = $b->pdo->prepare("UPDATE wp_options SET option_value = ? WHERE option_name = 'nested'");
        // The outer length is right and the inner one is still the old one.
        $write->execute([serialize(['title' => 'Shop', 'inner' => str_replace('http://old', 'https://new-shop', $inner('http://old.example/a.png'))])]);
        same([3, true], [($r = $b->run('check', $id))[0], str_contains($r[1], 'BROKEN')], $r[1]);
        $write->execute([serialize(['title' => 'Shop', 'inner' => $inner('https://new-shop.example/a.png')])]);
        same([3, true, false], [($r = $b->run('check', $id, '--recheck'))[0], str_contains($r[1], 'Changed AGAIN'), str_contains($r[1], 'BROKEN')], $r[1]);
    }],
    'an outside command that takes too much is caught' => ['wordpress', static function (Bench $b): void {
        $before = $b->dump();
        $id = $b->snapshot(['table' => 'wp_posts', 'action' => 'external', 'where' => 'ID IN (21, 22, 23)']);
        $b->pdo->exec("DELETE FROM wp_posts WHERE post_title IN ('WooCommerce', 'Laravel') AND ID > 1");
        $b->pdo->exec("DELETE FROM wp_options WHERE option_id = 2");
        $b->pdo->exec("INSERT INTO wp_posts (post_title, post_content, post_excerpt) VALUES ('Written meanwhile', '', '')");
        [$exit, $output] = $b->run('check', $id);
        same(3, $exit);
        foreach (['3 OUTSIDE THE PLAN', 'outside the plan: wp_posts ["2"] removed', 'Planned rows that did not change: 1', 'wp_options (-1)'] as $text) {
            same(true, str_contains($output, $text), "{$text}\n{$output}");
        }
        $now = $b->dump();
        [$exit, $output] = $b->run('undo', $id);
        same([3, true], [$exit, str_contains($output, 'wp_posts ["2"] was removed')], $output);
        same($now, $b->dump());
        [$exit, $output] = $b->run('undo', $id, '--outside=restore');
        same([0, true], [$exit, str_contains($output, 'Kept: 1 new rows in wp_posts')], $output);
        same(['1'], $b->column("SELECT COUNT(*) FROM wp_posts WHERE post_title = 'Written meanwhile'"));
        $b->pdo->exec("DELETE FROM wp_posts WHERE post_title = 'Written meanwhile'");
        same($before['wp_posts'], $b->dump()['wp_posts']);
    }],
];
