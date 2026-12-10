<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/**
 * Character map of a cmap format 13 subtable (many-to-one ranges, used by fallback fonts such as Adobe Blank):
 * the ranges are kept as they are and searched, instead of one array entry per code point.
 * Used where an array codepoint => glyph id is expected (isset, ??, [] read).
 *
 * @internal
 *
 * @implements \ArrayAccess<array-key, int|null>
 */
final class CmapRanges implements \ArrayAccess, \Countable
{
    /** @var list<array{0: int, 1: int, 2: int}> [first, last, glyph id], sorted by first */
    private array $ranges;

    /** @param list<array{0: int, 1: int, 2: int}> $ranges */
    public function __construct(array $ranges)
    {
        usort($ranges, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $this->ranges = array_values(array_filter($ranges, static fn(array $r): bool => $r[2] !== 0));
    }

    /** The glyph of a code point, by binary search of the ranges; null if it is in none */
    private function find(int $u): ?int
    {
        $lo = 0;
        $hi = count($this->ranges) - 1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            $r = $this->ranges[$mid] ?? null;
            if ($r === null) {
                return null;
            }
            if ($u < $r[0]) {
                $hi = $mid - 1;
            } elseif ($u > $r[1]) {
                $lo = $mid + 1;
            } else {
                return $r[2];
            }
        }
        return null;
    }

    #[\Override]
    public function offsetExists(mixed $offset): bool
    {
        return is_int($offset) && $this->find($offset) !== null;
    }

    #[\Override]
    public function offsetGet(mixed $offset): ?int
    {
        return is_int($offset) ? $this->find($offset) : null;
    }

    #[\Override]
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('read-only character map');
    }

    #[\Override]
    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('read-only character map');
    }

    #[\Override]
    public function count(): int
    {
        $n = 0;
        foreach ($this->ranges as [$a, $b]) {
            $n += $b - $a + 1;
        }
        return $n;
    }
}
