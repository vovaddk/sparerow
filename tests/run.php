<?php

declare(strict_types=1);

// Usage: php tests/run.php [part of a test name] [--shard=1/4]
// Needs MySQL or MariaDB: TEST_DB_HOST, TEST_DB_PORT, TEST_DB_USER, TEST_DB_PASSWORD.

require __DIR__ . '/lib.php';

$filter = '';
$shard = [1, 1];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('~^--shard=(\d+)/(\d+)$~', $argument, $m)) {
        $shard = [(int) $m[1], (int) $m[2]];
    } else {
        $filter = $argument;
    }
}
/** @var array<string, array{?string, callable}> $tests name => [fixture, test] */
$tests = [];
foreach (glob(__DIR__ . '/*_test.php') ?: [] as $file) {
    $tests += require $file;
}
$tests = array_filter($tests, static fn (string $name) => $filter === '' || str_contains($name, $filter), ARRAY_FILTER_USE_KEY);
$failed = $ran = $position = 0;
foreach ($tests as $name => [$fixture, $test]) {
    if ($position++ % $shard[1] !== $shard[0] - 1) {
        continue;
    }
    $ran++;
    $bench = $fixture === null ? null : new Bench($fixture);
    try {
        $test($bench);
        echo "ok    {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL  {$name}\n    {$e->getMessage()}\n    " . basename($e->getFile()) . ":{$e->getLine()}\n";
    } finally {
        $bench?->close();
    }
}
echo "\n{$ran} tests, {$failed} failed\n";
// A filter or a shard that matches nothing must not look like success.
exit($failed === 0 && $ran > 0 ? 0 : 1);
