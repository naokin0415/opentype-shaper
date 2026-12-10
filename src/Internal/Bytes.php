<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/**
 * Big-endian integers read from font data; reading past the data raises the library's RuntimeException for corrupt
 * fonts.
 *
 * @internal
 */
final class Bytes
{
    public static function u8(string $d, int $o): int
    {
        $c = $o >= 0 ? $d[$o] ?? null : null;
        if ($c === null) {
            self::corrupt();
        }
        return ord($c);
    }

    public static function u16(string $d, int $o): int
    {
        if ($o < 0 || !isset($d[$o + 1])) {
            self::corrupt();
        }
        return (ord($d[$o]) << 8) | ord($d[$o + 1]);
    }

    public static function s16(string $d, int $o): int
    {
        $v = self::u16($d, $o);
        return $v >= 0x8000 ? $v - 0x1_0000 : $v;
    }

    public static function u32(string $d, int $o): int
    {
        if ($o < 0 || !isset($d[$o + 3])) {
            self::corrupt();
        }
        // unpack: 32-bit builds read the same values
        $v = unpack('N', $d, $o);
        $n = is_array($v) ? $v[1] : null;
        return is_int($n) ? $n : self::corrupt();
    }

    public static function corrupt(): never
    {
        throw new \RuntimeException('truncated or corrupt font data');
    }
}
