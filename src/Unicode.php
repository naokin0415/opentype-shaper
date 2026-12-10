<?php

declare(strict_types=1);

namespace OpenTypeShaper;

/**
 * Unicode properties from the Unicode Character Database 17.0 (the version of HarfBuzz 12.3.2), bundled in
 * data/Unicode.php: the results do not depend on the Unicode data of the PCRE library PHP was built with (\p{...} in
 * preg_*), which differs between PHP builds (Windows binaries bundle their own PCRE).
 */
final class Unicode
{
    public const VERSION = '17.0.0';

    /** @var array<string, array{0: list<int>, 1: list<int>, 2: list<string>}> */
    private static array $t = [];

    /** @var ?array<string, string> */
    private static ?array $data = null;

    /**
     * [starts, ends, values] of a property, parsed on first use
     *
     * @return array{0: list<int>, 1: list<int>, 2: list<string>}
     */
    private static function table(string $k): array
    {
        if (isset(self::$t[$k])) {
            return self::$t[$k];
        }
        if (self::$data === null) {
            /** @var array<string, string> $loaded */
            $loaded = require dirname(__DIR__) . '/data/Unicode.php';
            self::$data = $loaded;
        }
        $data = self::$data;
        $s = [];
        $e = [];
        $v = [];
        foreach (explode(';', $data[$k] ?? '') as $r) {
            $f = explode(',', $r);
            $s[] = (int) hexdec($f[0]);
            $e[] = (int) hexdec($f[1] ?? '');
            $v[] = $f[2] ?? '';
        }
        return self::$t[$k] = [$s, $e, $v];
    }

    /** The value of a code point in a table of ranges ('sc' scripts, 'gc' categories), by binary search */
    private static function find(string $k, int $cp, ?string $default): ?string
    {
        [$s, $e, $v] = self::table($k);
        $lo = 0;
        $hi = count($s) - 1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($cp < ($s[$mid] ?? 0)) {
                $hi = $mid - 1;
            } elseif ($cp > ($e[$mid] ?? 0)) {
                $lo = $mid + 1;
            } else {
                return $v[$mid] ?? $default;
            }
        }
        return $default;
    }

    /**
     * Script (long name as in Scripts.txt: 'Latin', 'Devanagari', 'Common', 'Inherited', ...; 'Unknown' if unassigned)
     */
    public static function script(int $cp): string
    {
        /** @var array<int, string> $c */
        static $c = [];
        return $c[$cp] ??= self::find('sc', $cp, 'Unknown') ?? 'Unknown';
    }

    /** General category (two letters: 'Lo', 'Mn', 'Cf', ...; 'Cn' if unassigned) */
    public static function gc(int $cp): string
    {
        /** @var array<int, string> $c */
        static $c = [];
        return $c[$cp] ??= self::find('gc', $cp, 'Cn') ?? 'Cn';
    }

    /** A mark (general category Mn, Mc or Me) */
    public static function isMark(int $cp): bool
    {
        return self::gc($cp)[0] === 'M';
    }

    /**
     * Code points of UTF-8 text with their byte offsets, decoded as HarfBuzz does (hb_utf8_t::next): only well-formed
     * sequences are accepted, and each byte of an ill-formed sequence becomes one U+FFFD.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function codepoints(string $text): array
    {
        $out = [];
        if (mb_check_encoding($text, 'UTF-8')) {
            $b = 0;
            foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
                $out[] = [(int) mb_ord($ch, 'UTF-8'), $b];
                $b += strlen($ch);
            }
            return $out;
        }
        $n = strlen($text);
        $cont = static fn(int $k): bool => $k < $n && (ord($text[$k]) & 0xC0) === 0x80;
        for ($i = 0; $i < $n;) {
            $c = ord($text[$i]);
            $len = 0;
            $u = 0xFFFD;
            if ($c < 0x80) {
                $u = $c;
                $len = 1;
            } elseif ($c >= 0xC2 && $c <= 0xDF && $cont($i + 1)) {
                $u = (($c & 0x1F) << 6) | (ord($text[$i + 1]) & 0x3F);
                $len = 2;
            } elseif ($c >= 0xE0 && $c <= 0xEF && $cont($i + 1) && $cont($i + 2)) {
                $v = (($c & 0x0F) << 12) | ((ord($text[$i + 1]) & 0x3F) << 6) | (ord($text[$i + 2]) & 0x3F);
                if ($v >= 0x800 && ($v < 0xD800 || $v > 0xDFFF)) {
                    $u = $v;
                    $len = 3;
                }
            } elseif ($c >= 0xF0 && $c <= 0xF4 && $cont($i + 1) && $cont($i + 2) && $cont($i + 3)) {
                $v =
                    (($c & 0x07) << 18)
                    | ((ord($text[$i + 1]) & 0x3F) << 12)
                    | ((ord($text[$i + 2]) & 0x3F) << 6)
                    | (ord($text[$i + 3]) & 0x3F);
                if ($v >= 0x1_0000 && $v <= 0x10_FFFF) {
                    $u = $v;
                    $len = 4;
                }
            }
            $out[] = [$u, $i];
            $i += $len > 0 ? $len : 1;
        }
        return $out;
    }
}
