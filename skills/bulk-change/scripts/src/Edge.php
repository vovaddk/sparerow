<?php

declare(strict_types=1);

namespace Sparerow;

/** "Rows of $child point at rows of $parent." */
final class Edge
{
    /**
     * @param array<string, string> $on child column => parent column
     * @param string $rule   what the database does by itself: CASCADE, SET NULL, RESTRICT or NONE
     * @param bool $owned    the child row has no meaning without its parent
     * @param string $filter extra SQL condition on the child, alias c
     * @param bool $written  people wrote the child row, so it is never deleted without a decision of its own
     */
    public function __construct(
        public readonly string $id,
        public readonly string $parent,
        public readonly string $child,
        public readonly array $on,
        public readonly string $source,
        public readonly string $rule = 'NONE',
        public readonly bool $owned = false,
        public readonly string $filter = '1 = 1',
        public readonly bool $written = false,
    ) {
    }
}
