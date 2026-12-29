<?php

declare(strict_types=1);

/** One throwaway database per test process, and helpers that run the real command. */
final class Bench
{
    public readonly PDO $pdo;
    public readonly string $database;
    public readonly string $folder;
    private readonly string $prefix;
    public readonly string $host;
    public readonly string $port;
    public readonly string $user;
    public readonly string $password;
    public readonly string $dsn;

    public function __construct(string $fixture)
    {
        $env = static fn (string $name, string $default) => getenv($name) !== false ? (string) getenv($name) : $default;
        [$host, $port, $user] = [$env('TEST_DB_HOST', '127.0.0.1'), $env('TEST_DB_PORT', '3306'), $env('TEST_DB_USER', 'root')];
        [$this->host, $this->port, $this->user, $this->password] = [$host, $port, $user, $env('TEST_DB_PASSWORD', '')];
        putenv('SPAREROW_PASSWORD=' . $env('TEST_DB_PASSWORD', ''));
        $this->database = 'sparerow_test_' . getmypid();
        $this->dsn = "mysql:host={$host};port={$port};dbname={$this->database};charset=utf8mb4";
        $this->prefix = $fixture === 'wordpress' ? 'wp_' : '';
        $this->folder = str_replace('\\', '/', sys_get_temp_dir()) . '/' . $this->database;
        is_dir($this->folder) || mkdir($this->folder);
        putenv("SPAREROW_STORE={$this->folder}/store");
        $this->pdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $env('TEST_DB_PASSWORD', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => true]);
        $this->pdo->exec("SET SESSION sql_mode = '', time_zone = '+00:00'");
        $this->pdo->exec("DROP DATABASE IF EXISTS {$this->database}");
        $this->pdo->exec("CREATE DATABASE {$this->database} CHARACTER SET utf8mb4");
        $this->pdo->exec("USE {$this->database}");
        $this->pdo->exec((string) file_get_contents(__DIR__ . "/fixtures/{$fixture}.sql"));
        $this->connection = ["--database={$this->database}", "--host={$host}", "--port={$port}", "--user={$user}", "--prefix={$this->prefix}"];
    }

    /** @var list<string> */
    public readonly array $connection;

    /** @return array{int, string} exit code and everything printed */
    public function run(string ...$arguments): array
    {
        return $this->start(...$arguments)();
    }

    /** @return callable(): array{int, string} waits for the command and gives what run() gives */
    public function start(string ...$arguments): callable
    {
        $loaded = extension_loaded('pdo_mysql') && !getenv('TEST_PHP_ARGS') ? [] : explode(' ', (string) getenv('TEST_PHP_ARGS'));
        $command = [PHP_BINARY, ...array_filter($loaded), dirname(__DIR__) . '/skills/bulk-change/scripts/sparerow.php', ...$arguments];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);

        return static function () use ($process, $pipes): array {
            $output = (string) stream_get_contents($pipes[1]);

            return [proc_close($process), $output];
        };
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed> the plan, with "exit" and, after a failure, "error"
     */
    public function plan(array $spec, string ...$options): array
    {
        $file = "{$this->folder}/spec.json";
        file_put_contents($file, json_encode($spec + ['title' => 'Test'], JSON_THROW_ON_ERROR));
        [$exit, $output] = $this->run('plan', $file, '--json', ...$this->connection, ...$options);
        $data = json_decode($output, true);
        is_array($data) || throw new RuntimeException("Not JSON: {$output}");

        return $data + ['exit' => $exit];
    }

    /**
     * Plans, takes the snapshot and applies. Fails the test when a step fails.
     *
     * @param array<string, mixed> $spec
     */
    public function change(array $spec): string
    {
        $id = $this->snapshot($spec);
        same([0, true], [($r = $this->run('apply', $id))[0], str_contains($r[1], 'Done:')], $r[1]);

        return $id;
    }

    /** @param array<string, mixed> $spec */
    public function snapshot(array $spec): string
    {
        $plan = $this->plan($spec);
        same(0, $plan['exit'], json_encode($plan['findings'] ?? $plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '');
        [$exit, $output] = $this->run('snapshot', $plan['id']);
        same(0, $exit, $output);

        return $plan['id'];
    }

    /** @return array<string, list<array<string, ?string>>> every row of every table */
    public function dump(): array
    {
        $dump = [];
        foreach ($this->column("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME") as $table) {
            $rows = $this->pdo->query("SELECT * FROM {$table}")->fetchAll(PDO::FETCH_ASSOC);
            usort($rows, static fn (array $a, array $b) => serialize($a) <=> serialize($b));
            $dump[$table] = $rows;
        }

        return $dump;
    }

    /** @return list<?string> */
    public function column(string $sql): array
    {
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    }

    public function close(): void
    {
        $this->pdo->exec("DROP DATABASE IF EXISTS {$this->database}");
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir((string) $file) : unlink((string) $file);
        }
        rmdir($this->folder);
    }
}

function same(mixed $expected, mixed $actual, string $about = ''): void
{
    if ($expected !== $actual) {
        $show = static fn (mixed $v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        throw new RuntimeException(trim("{$about}\n    expected {$show($expected)}\n    got      {$show($actual)}"));
    }
}

/** @param array<string, mixed> $plan */
function found(string $id, string $level, array $plan): void
{
    $levels = array_column($plan['findings'] ?? [], 'level', 'id');
    same($level, $levels[$id] ?? null, "finding {$id}, there are: " . json_encode($levels) . ($plan['error'] ?? ''));
}
