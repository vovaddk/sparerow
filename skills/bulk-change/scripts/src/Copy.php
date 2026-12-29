<?php

declare(strict_types=1);

namespace Sparerow;

/**
 * The saved rows of one table: one JSON line per row with "b" (before) and "a" (after, null when deleted).
 */
final class Copy
{
    /** @return resource */
    public static function create(string $path)
    {
        return fopen('compress.zlib://' . $path, 'wb') ?: throw Fail::error("Could not write {$path}.");
    }

    /**
     * @param resource $file
     * @param array<string, mixed> $record
     */
    public static function add($file, array $record): void
    {
        $line = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        if (fwrite($file, $line) !== strlen($line)) {
            throw Fail::error('Could not write the snapshot. Is the disk full?');
        }
    }

    /** @return \Generator<int, array{b: list<?string>, a?: list<?string>|null}> */
    public static function read(string $path): \Generator
    {
        $file = fopen('compress.zlib://' . $path, 'rb') ?: throw Fail::error("Could not read {$path}.");
        try {
            while (($line = fgets($file)) !== false) {
                yield json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * @template T
     * @param iterable<T> $items
     * @return \Generator<int, list<T>>
     */
    public static function chunks(iterable $items, int $size): \Generator
    {
        $chunk = [];
        foreach ($items as $item) {
            $chunk[] = $item;
            if (count($chunk) === $size) {
                yield $chunk;
                $chunk = [];
            }
        }
        if ($chunk !== []) {
            yield $chunk;
        }
    }
}
