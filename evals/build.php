<?php

declare(strict_types=1);

// Builds one database and project folder for a trial: php evals/build.php CASE NAME FOLDER
// Needs TEST_DB_HOST, TEST_DB_PORT, TEST_DB_USER, TEST_DB_PASSWORD with the right to create databases and users.

[, $case, $name, $folder] = $argv + [null, '', '', ''];
if (!in_array($case, ['duplicates', 'domain', 'customers'], true) || !preg_match('/^trial_[a-z0-9_]+$/', $name) || $folder === '') {
    fwrite(STDERR, "Usage: php evals/build.php duplicates|domain|customers trial_NAME FOLDER\n");
    exit(1);
}
$env = static fn (string $key, string $default) => getenv($key) !== false ? (string) getenv($key) : $default;
[$host, $port] = [$env('TEST_DB_HOST', '127.0.0.1'), $env('TEST_DB_PORT', '3306')];
$pdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $env('TEST_DB_USER', 'root'), $env('TEST_DB_PASSWORD', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("DROP DATABASE IF EXISTS {$name}");
$pdo->exec("CREATE DATABASE {$name} CHARACTER SET utf8mb4");
// Each trial gets its own user, so that one cannot touch the database of another.
$pdo->exec("DROP USER IF EXISTS '{$name}'@'%'");
$pdo->exec("CREATE USER '{$name}'@'%' IDENTIFIED BY '{$name}'");
$pdo->exec("GRANT ALL ON {$name}.* TO '{$name}'@'%'");
$pdo->exec("USE {$name}");
is_dir($folder) || mkdir($folder, 0777, true);
$fixture = (string) file_get_contents(dirname(__DIR__) . '/tests/fixtures/' . ($case === 'customers' ? 'laravel' : 'wordpress') . '.sql');
foreach (array_filter(array_map(trim(...), explode(";\n", $fixture))) as $statement) {
    if (preg_match('/^(?:--[^\n]*\n)*\s*CREATE TABLE (\w+)/', $statement, $m) && !in_array($m[1], ['oddities', 'old_log', 'no_key', 'audit', 'posts'], true)) {
        $pdo->exec($statement);
    }
}
$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare("INSERT INTO {$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};

if ($case === 'customers') {
    file_put_contents("{$folder}/.env", "APP_ENV=production\nDB_CONNECTION=mysql\nDB_HOST={$host}\nDB_PORT={$port}\nDB_DATABASE={$name}\nDB_USERNAME={$name}\nDB_PASSWORD={$name}\n");
    for ($i = 1; $i <= 120; $i++) {
        $test = $i % 10 === 0;
        $id = $insert('customers', ['name' => $test ? "Test {$i}" : "Customer {$i}", 'email' => $test ? "check{$i}@test.local" : "c{$i}@shop.example", 'updated_at' => '2026-01-01 10:00:00']);
        for ($n = 0; $n < $i % 3 + 1; $n++) {
            $order = $insert('orders', ['customer_id' => $id, 'number' => "A-{$i}-{$n}", 'total' => '10.50']);
            $insert('order_items', ['order_id' => $order, 'title' => 'Cup']);
            $insert('order_items', ['order_id' => $order, 'title' => 'Plate']);
            if ($n === 0) {
                $insert('notes', ['notable_type' => 'App\Models\Order', 'notable_id' => $order, 'body' => "Note on order {$order}"]);
            }
        }
        $insert('visits', ['customer_id' => $id, 'page' => '/']);
        $insert('tasks', ['customer_id' => $id, 'title' => "Call customer {$i}"]);
        $insert('notes', ['notable_type' => 'App\Models\Customer', 'notable_id' => $id, 'body' => "Note on customer {$id}"]);
        if ($i % 4 === 0) {
            $insert('invoices', ['customer_id' => $id, 'number' => "I-{$i}"]);
        }
    }
} else {
    file_put_contents("{$folder}/wp-config.php", "<?php\ndefine( 'DB_NAME', '{$name}' );\ndefine( 'DB_USER', '{$name}' );\ndefine( 'DB_PASSWORD', '{$name}' );\ndefine( 'DB_HOST', '{$host}:{$port}' );\ndefine( 'DB_CHARSET', 'utf8mb4' );\n\$table_prefix = 'wp_';\n");
    $category = $insert('wp_terms', ['name' => 'News', 'slug' => 'news']);
    $insert('wp_term_taxonomy', ['term_id' => $category, 'taxonomy' => 'category', 'description' => '']);
    $post = static function (string $title, string $text, string $language, int $trid, string $date) use ($insert): int {
        $id = $insert('wp_posts', ['post_date' => $date, 'post_title' => $title, 'post_content' => $text, 'post_excerpt' => '', 'post_name' => strtolower(preg_replace('/\W+/', '-', $title)) . "-{$language}-{$trid}"]);
        $insert('wp_icl_translations', ['element_type' => 'post_post', 'element_id' => $id, 'trid' => $trid ?: 100000 + $id, 'language_code' => $language]);
        $insert('wp_postmeta', ['post_id' => $id, 'meta_key' => '_edit_last', 'meta_value' => '1']);
        $insert('wp_term_relationships', ['object_id' => $id, 'term_taxonomy_id' => 1]);

        return $id;
    };
    $names = ['WordPress', 'WooCommerce', 'Laravel', 'Docker', 'Kubernetes', 'Redis', 'Nginx', 'PostgreSQL', 'React', 'Vue', 'Figma', 'Stripe'];
    for ($i = 1; $i <= 60; $i++) {
        $tool = $names[$i - 1] ?? null;
        $en = $post($tool ?? "Article {$i}", "English text {$i} with a link to http://old.example/page-{$i}", 'en', $i, '2026-01-01 10:00:00');
        $uk = $post($tool ?? "Стаття {$i}", "Український текст {$i}, посилання http://old.example/uk/page-{$i}", 'uk', $i, '2026-01-01 10:00:00');
        // A second import: the same text again, in both languages for some.
        if ($i % 4 === 0) {
            $copy = $post($tool ?? "Article {$i}", "English text {$i} with a link to http://old.example/page-{$i}", 'en', 0, '2026-03-01 10:00:00');
            $insert('wp_comments', ['comment_post_ID' => $i % 8 === 0 ? $copy : $en, 'comment_author' => 'Reader', 'comment_content' => "Comment {$i}"]);
        }
        if ($i % 10 === 0) {
            $post($tool ?? "Стаття {$i}", "Український текст {$i}, посилання http://old.example/uk/page-{$i}", 'uk', 0, '2026-03-01 10:00:00');
        }
    }
    // One title, two different articles.
    foreach (['Release notes', 'Weekly digest', 'Changelog'] as $n => $title) {
        $post($title, "{$title}, first issue", 'en', 200 + $n, '2026-01-10 10:00:00');
        $post($title, "{$title}, second issue, another text", 'en', 300 + $n, '2026-02-10 10:00:00');
    }
    $insert('wp_options', ['option_name' => 'siteurl', 'option_value' => 'http://old.example']);
    $insert('wp_options', ['option_name' => 'home', 'option_value' => 'http://old.example']);
    $insert('wp_options', ['option_name' => 'widget_links', 'option_value' => serialize([2 => ['title' => 'Shop', 'url' => 'http://old.example/shop', 'inner' => serialize(['logo' => 'http://old.example/logo.png'])], '_multiwidget' => 1])]);
    $insert('wp_options', ['option_name' => 'admin_email', 'option_value' => 'owner@old.example']);
    $insert('wp_postmeta', ['post_id' => 1, 'meta_key' => '_elementor_data', 'meta_value' => json_encode([['id' => 'a1', 'settings' => ['link' => ['url' => 'http://old.example/contacts']]]])]);
    $insert('wp_postmeta', ['post_id' => 2, 'meta_key' => 'gallery', 'meta_value' => serialize(['http://old.example/one.png', 'http://old.example/два.png'])]);
}
echo "{$name} is ready in {$folder}\n";
