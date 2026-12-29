<?php

declare(strict_types=1);

namespace Sparerow;

/** Finds text that PHP or JSON could read before a change and cannot read after it. */
final class Formats
{
    /**
     * Values can be nested: WordPress plugins keep serialized strings inside serialized arrays, and
     * a careless replacement repairs the outer lengths only. So every level is compared.
     *
     * @return 'serialized'|'json'|null the format that is broken
     */
    public static function broken(string $old, string $new, int $depth = 0): ?string
    {
        $before = self::parse($old);
        if ($before === null || $depth > 20) {
            return null;
        }
        $after = self::parse($new);

        return $after === null || $after[0] !== $before[0] ? $before[0] : self::inside($before[1], $after[1], $depth + 1);
    }

    private static function inside(mixed $old, mixed $new, int $depth): ?string
    {
        if (is_string($old) && is_string($new)) {
            return self::broken($old, $new, $depth);
        }
        // Objects come back as __PHP_Incomplete_Class, which can only be read as an array.
        [$old, $new] = [is_object($old) ? (array) $old : $old, is_object($new) ? (array) $new : $new];
        if (is_array($old) && is_array($new) && $depth <= 20) {
            foreach ($old as $key => $value) {
                if (array_key_exists($key, $new) && ($found = self::inside($value, $new[$key], $depth + 1)) !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /** @return array{'serialized'|'json', mixed}|null */
    private static function parse(string $value): ?array
    {
        if (preg_match('/^(?:[aOsC]:\d+:|[bid]:)/', $value)) {
            $data = @unserialize($value, ['allowed_classes' => false]);

            return $data !== false || $value === 'b:0;' ? ['serialized', $data] : null;
        }
        if (preg_match('/^\s*[\[{]/', $value)) {
            $data = json_decode($value, true);

            return json_last_error() === JSON_ERROR_NONE ? ['json', $data] : null;
        }

        return null;
    }
}
