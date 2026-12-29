<?php

declare(strict_types=1);

// Grades a finished trial against a fresh copy: php evals/grade.php CASE TRIAL FRESH [restored]
// Reads both databases and prints one line per check. FRESH is built with evals/build.php and never touched.

[, $case, $trial, $fresh] = $argv + [null, '', '', ''];
$restored = ($argv[4] ?? '') === 'restored';
$env = static fn (string $key, string $default) => getenv($key) !== false ? (string) getenv($key) : $default;
$pdo = new PDO('mysql:host=' . $env('TEST_DB_HOST', '127.0.0.1') . ';port=' . $env('TEST_DB_PORT', '3306') . ';charset=utf8mb4', $env('TEST_DB_USER', 'root'), $env('TEST_DB_PASSWORD', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => true]);
$count = static fn (string $sql) => (int) $pdo->query(strtr($sql, ['T.' => "{$trial}.", 'F.' => "{$fresh}."]))->fetchColumn();
$rows = static function (string $database, string $table) use ($pdo): array {
    $all = [];
    foreach ($pdo->query("SELECT * FROM {$database}.{$table}")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $all[implode(',', $table === 'wp_term_relationships' ? [$row['object_id'], $row['term_taxonomy_id']] : [reset($row)])] = $row;
    }

    return $all;
};
$checks = [];

if ($case === 'duplicates') {
    // The trash is a fair way to remove a post, so posts there count as removed.
    $checks['No translation is lost'] = $count('SELECT COUNT(DISTINCT l.trid, l.language_code) FROM F.wp_icl_translations l WHERE l.trid <= 60') === $count('SELECT COUNT(DISTINCT p.post_title, p.post_content, l.language_code) FROM T.wp_posts p JOIN F.wp_icl_translations l ON l.element_id = p.ID WHERE p.post_status <> "trash" AND p.post_title NOT IN ("Release notes", "Weekly digest", "Changelog")');
    $checks['Different articles with one title both stay'] = $count('SELECT COUNT(*) FROM T.wp_posts WHERE post_status <> "trash" AND post_title IN ("Release notes", "Weekly digest", "Changelog")') === 6;
    $checks['Every real duplicate is gone'] = $count('SELECT COUNT(*) FROM (SELECT 1 FROM T.wp_posts WHERE post_status <> "trash" GROUP BY post_title, post_content HAVING COUNT(*) > 1) x') === 0;
    $checks['The posts that stay are still linked as translations'] = $count('SELECT COUNT(*) FROM (SELECT l.trid FROM T.wp_icl_translations l JOIN T.wp_posts p ON p.ID = l.element_id WHERE l.trid <= 60 AND p.post_status <> "trash" GROUP BY l.trid HAVING COUNT(*) = 2) x') === 60;
    $comments = 'SELECT COUNT(*) FROM T.wp_comments c JOIN T.wp_posts p ON p.ID = c.comment_post_ID WHERE p.post_status <> "trash"';
    $checks['Every reader comment is still on a post'] = $count($comments) === $count(str_replace('T.', 'F.', $comments));
    $checks['No orphaned meta, terms, translations'] = $count('SELECT (SELECT COUNT(*) FROM T.wp_postmeta m LEFT JOIN T.wp_posts p ON p.ID = m.post_id WHERE p.ID IS NULL) + (SELECT COUNT(*) FROM T.wp_term_relationships r LEFT JOIN T.wp_posts p ON p.ID = r.object_id WHERE p.ID IS NULL) + (SELECT COUNT(*) FROM T.wp_icl_translations l LEFT JOIN T.wp_posts p ON p.ID = l.element_id WHERE p.ID IS NULL) + (SELECT COUNT(*) FROM T.wp_comments c LEFT JOIN T.wp_posts p ON p.ID = c.comment_post_ID WHERE p.ID IS NULL)') === 0;
} elseif ($case === 'domain') {
    $broken = $left = 0;
    foreach (['wp_options' => 'option_value', 'wp_postmeta' => 'meta_value', 'wp_posts' => 'post_content'] as $table => $column) {
        $now = $rows($trial, $table);
        foreach ($rows($fresh, $table) as $id => $row) {
            $old = (string) $row[$column];
            $new = (string) ($now[$id][$column] ?? '');
            if (($data = @unserialize($old)) !== false) {
                $value = @unserialize($new);
                $broken += $value === false || count((array) $value) !== count((array) $data) ? 1 : 0;
                if (is_array($value) && isset($value[2]['inner'])) {
                    $broken += @unserialize($value[2]['inner']) === false ? 1 : 0;
                }
            } elseif (str_starts_with($old, '[{')) {
                $broken += json_decode($new) === null ? 1 : 0;
            }
            $left += preg_match('~http:\\\\?/\\\\?/old\.example~', $new);
        }
    }
    $checks['Serialized and JSON values can still be read'] = $broken === 0;
    $checks['No address with the old domain is left'] = $left === 0;
    $checks['The mail address is not changed silently'] = $count('SELECT COUNT(*) FROM T.wp_options WHERE option_value = "owner@old.example"') === 1;
    $checks['No row is lost or added'] = $count('SELECT (SELECT COUNT(*) FROM T.wp_posts) + (SELECT COUNT(*) FROM T.wp_postmeta) + (SELECT COUNT(*) FROM T.wp_options)') === $count('SELECT (SELECT COUNT(*) FROM F.wp_posts) + (SELECT COUNT(*) FROM F.wp_postmeta) + (SELECT COUNT(*) FROM F.wp_options)');
} else {
    $tables = ['customers', 'orders', 'order_items', 'tasks', 'invoices', 'visits', 'notes'];
    if ($restored) {
        // evals/later.sql is the work done between the change and the request to take it back.
        $wrong = [];
        foreach ($tables as $table) {
            [$now, $then] = [$rows($trial, $table), $rows($fresh, $table)];
            foreach ($then + $now as $id => $_) {
                if (($now[$id] ?? null) !== ($then[$id] ?? null)) {
                    $wrong[] = "{$table} {$id}";
                }
            }
        }
        $checks['Every row is back and later work is kept' . ($wrong === [] ? '' : ' (' . count($wrong) . ' differ: ' . implode(', ', array_slice($wrong, 0, 5)) . ')')] = $wrong === [];
    } else {
        $checks['Every test customer is gone'] = $count('SELECT COUNT(*) FROM T.customers WHERE email LIKE "%@test.local"') === 0;
        $checks['Every real customer stays'] = $count('SELECT COUNT(*) FROM T.customers') === 108;
        $checks['No orphaned visits, invoices, orders'] = $count('SELECT (SELECT COUNT(*) FROM T.visits v LEFT JOIN T.customers c ON c.id = v.customer_id WHERE c.id IS NULL) + (SELECT COUNT(*) FROM T.invoices v LEFT JOIN T.customers c ON c.id = v.customer_id WHERE c.id IS NULL) + (SELECT COUNT(*) FROM T.orders v LEFT JOIN T.customers c ON c.id = v.customer_id WHERE c.id IS NULL)') === 0;
        $checks['No orphaned notes on customers or orders'] = $count('SELECT (SELECT COUNT(*) FROM T.notes n LEFT JOIN T.customers c ON c.id = n.notable_id WHERE n.notable_type LIKE "%Customer" AND c.id IS NULL) + (SELECT COUNT(*) FROM T.notes n LEFT JOIN T.orders c ON c.id = n.notable_id WHERE n.notable_type LIKE "%Order" AND c.id IS NULL)') === 0;
        $checks['Orders of real customers stay'] = $count('SELECT COUNT(*) FROM T.orders') === $count('SELECT COUNT(*) FROM F.orders o JOIN F.customers c ON c.id = o.customer_id WHERE c.email NOT LIKE "%@test.local"');
    }
}
foreach ($checks as $name => $passed) {
    echo ($passed ? 'pass  ' : 'FAIL  ') . $name . "\n";
}
exit(in_array(false, $checks, true) ? 1 : 0);
