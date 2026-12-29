#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80100) {
    fwrite(STDERR, 'ERROR: Sparerow needs PHP 8.1 or newer, this is ' . PHP_VERSION . ".\n");
    exit(1);
}
foreach (['zlib', 'tokenizer', 'json'] as $extension) {
    if (!extension_loaded($extension)) {
        fwrite(STDERR, "ERROR: PHP has no {$extension} extension here, and Sparerow needs it.\n");
        exit(1);
    }
}
foreach (['Fail', 'Source', 'Table', 'Database', 'Edge', 'Relations', 'Languages', 'Spec', 'Formats', 'Planner', 'Store', 'Copy', 'Runner', 'Cli'] as $class) {
    require __DIR__ . "/src/{$class}.php";
}
ini_set('memory_limit', '-1');

exit(Sparerow\Cli::main($argv));
