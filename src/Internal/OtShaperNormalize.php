<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/*
 * Parts of this file port the behavior of HarfBuzz (https://github.com/harfbuzz/harfbuzz), MIT ("Old MIT") license,
 * Copyright (c) the HarfBuzz authors. See LICENSE-HARFBUZZ.
 */
/**
 * Normalization, for OtShaper: decomposition, the order of marks (combining classes), recomposition, variation
 * sequences, as HarfBuzz normalizes before the lookups. A part of OtShaper, in a file of its own for reading.
 *
 * mago analyzes a trait's method alone and as OtShaper's: for an index of a list the code has bounded, one says
 * possibly undefined, the other that "?? self::missing()" is redundant; the latter is expected where it says so.
 *
 * @phpstan-import-type Glyph from OtShaper
 *
 * @internal
 * @phpstan-require-extends OtShaper
 */
trait OtShaperNormalize
{
    // A base followed by a variation selector becomes the variation glyph when the font has one (the selector is
    // removed); otherwise the selector stays, its general category changed from Mn to Cf (HarfBuzz 12
    // _hb_glyph_info_set_variation_selector): no longer a mark (a base glyph without GDEF classes, not positioned as a
    // mark)
    /**
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-shape-normalize.cc handle_variation_selector_cluster
     */
    protected function applyVariationSequences(array &$buf): void
    {
        $out = [];
        for ($i = 0, $n = count($buf); $i < $n; $i++) {
            if (
                ($i + 1) < $n
                && self::isVs(($buf[$i + 1] ?? self::missing())['u'])
                // @mago-expect analysis:redundant-null-coalesce
                && !self::isVs(($buf[$i] ?? self::missing())['u'])
            ) {
                if (
                    $this->uvs !== []
                    && ($g = $this->variationGlyph($buf[$i]['u'], ($buf[$i + 1] ?? self::missing())['u'])) !== null
                ) {
                    $x = $buf[$i];
                    $x['vg'] = $g;
                    $x['cl'] = min($x['cl'], ($buf[$i + 1] ?? self::missing())['cl']);
                    $out[] = $x;
                    $i++;
                    continue;
                }
                $out[] = $buf[$i];
                $v = $buf[$i + 1] ?? self::missing();
                $v['vsCf'] = true;
                $out[] = $v;
                $i++;
                continue;
            }
            $out[] = $buf[$i] ?? self::missing();
        }
        $buf = $out;
    }

    /**
     * HarfBuzz _hb_modified_combining_class (with its three per-character exceptions)
     *
     * @harfbuzz hb-unicode.hh hb_unicode_funcs_t::modified_combining_class
     */
    protected static function hbMcc(int $u): int
    {
        if ($u === 0x1A60 || $u === 0x0FC6) {
            return 254;
        }
        if ($u === 0x0F39) {
            return 127;
        }
        $c = self::ccc($u);
        return self::MODIFIED_CCC[$c] ?? $c;
    }

    // Unicode general category M (Mn, Mc, Me), as HarfBuzz uses for grapheme clusters
    /**
     * @harfbuzz hb-ot-layout.hh _hb_glyph_info_is_unicode_mark
     */
    protected static function isUnicodeMark(int $u): bool
    {
        /** @var array<int, bool> $c */
        static $c = [];
        /** @var ?list<array{0: int, 1: int}> $marks */
        static $marks = null;
        if ($marks === null) {
            /** @var list<array{0: int, 1: int}> $d */
            $d = require dirname(__DIR__, 2) . '/data/Marks.php';
            $marks = $d;
        }
        // general category Mark (data/Marks.php, not PCRE: its Unicode version varies)
        return $c[$u] ??= self::inRanges($u, $marks);
    }

    /** Unicode canonical decompositions, compositions and combining classes (data/Normalization.php)
     * @return array{dec: array<int, list<int>>, comp: array<string, int>, ccc: array<int, int>}
     * @harfbuzz -
     */
    protected static function norm(): array
    {
        /** @var ?array{dec: array<int, list<int>>, comp: array<string, int>, ccc: array<int, int>} $n */
        static $n = null;
        if ($n === null) {
            /** @var array{dec: array<int, list<int>>, comp: array<string, int>, ccc: array<int, int>} $d */
            $d = require dirname(__DIR__, 2) . '/data/Normalization.php';
            $n = $d;
        }
        return $n;
    }

    /**
     * HarfBuzz decompose() (hb-ot-shape-normalize.cc): the code points that replace $u, or null. $dec gives one level
     * of decomposition (null when there is none). The second part must be in the font; the first is used as it is when
     * the font has it and $shortest is set, and otherwise decomposed further if possible.
     * @param callable(int): ?list<int> $dec
     * @return ?list<int>
     * @harfbuzz hb-ot-shape-normalize.cc decompose
     */
    protected function hbDecompose(int $u, bool $shortest, callable $dec): ?array
    {
        $d = $dec($u);
        if ($d === null) {
            return null;
        }
        $a = $d[0] ?? self::missing();
        $b = $d[1] ?? null;
        if ($b !== null && !isset($this->cmap[$b])) {
            return null;
        }
        $hasA = isset($this->cmap[$a]);
        if ($shortest && $hasA) {
            return $b === null ? [$a] : [$a, $b];
        }
        if (($r = $this->hbDecompose($a, $shortest, $dec)) !== null) {
            return $b === null ? $r : array_merge($r, [$b]);
        }
        if ($hasA) {
            return $b === null ? [$a] : [$a, $b];
        }
        return null;
    }

    /**
     * HarfBuzz normalization, first round (decompose): a cluster of one character is decomposed only if the font lacks
     * it (shortest decomposition); in a cluster of several (a character and the Unicode marks after it, not a grapheme:
     * a ZWJ starts a cluster of its own) every character is decomposed fully, so that the
     * marks can be reordered and recomposed (decompose_multi_char_cluster); clusters with a variation selector are
     * kept.
     * @harfbuzz hb-unicode.hh hb_unicode_funcs_t::is_variation_selector
     */
    protected static function isVariationSelector(int $u): bool
    {
        return $u >= 0xFE00 && $u <= 0xFE0F || $u >= 0xE_0100 && $u <= 0xE_01EF;
    }

    /**
     * @param list<Glyph> $buf
     * @return list<Glyph>
     * @harfbuzz hb-ot-shape-normalize.cc _hb_ot_shape_normalize
     * @harfbuzz hb-ot-shape-normalize.cc decompose_multi_char_cluster
     */
    protected function decomposeClusters(array $buf, bool $alwaysShortest = false): array
    {
        $dec = static fn(int $x): ?array => self::norm()['dec'][$x] ?? null;
        $out = [];
        $n = count($buf);
        for ($i = 0; $i < $n;) {
            $e = $i + 1;
            // @mago-expect analysis:redundant-null-coalesce
            while ($e < $n && self::isUnicodeMark(($buf[$e] ?? self::missing())['u'])) {
                // a character and the marks after it
                $e++;
            }
            $multi = ($e - $i) > 1;
            $vs = false;
            for ($k = $i; $k < $e; $k++) {
                // @mago-expect analysis:redundant-null-coalesce
                if (self::isVariationSelector(($buf[$k] ?? self::missing())['u'])) {
                    $vs = true;
                }
            }
            for ($k = $i; $k < $e; $k++) {
                $b = $buf[$k] ?? self::missing();
                if ($vs) {
                    // HarfBuzz handle_variation_selector_cluster: nominal glyphs only
                    $b['noFb'] = true;
                    $out[] = $b;
                    continue;
                } elseif ($multi && !$alwaysShortest) {
                    $parts = $this->hbDecompose($b['u'], false, $dec);
                } elseif ($multi) {
                    $parts = isset($this->cmap[$b['u']]) ? null : $this->hbDecompose($b['u'], true, $dec);
                } else {
                    $parts = isset($this->cmap[$b['u']]) ? null : $this->hbDecompose($b['u'], true, $dec);
                }
                if ($parts === null) {
                    $out[] = $b;
                    continue;
                }
                foreach ($parts as $p) {
                    $x = $b;
                    $x['u'] = $p;
                    $out[] = $x;
                }
            }
            $i = $e;
        }
        return $out;
    }

    /**
     * HarfBuzz normalization, third round (recompose): a mark composes with the last starter when the marks between
     * have a lower combining class and the font has the composed character; the clusters from the starter on are
     * merged.
     * @param list<Glyph> $buf
     * @param callable(int, int): ?int $compose
     * @param callable(int): int $ccc
     * @param callable(int): bool $isMark
     * @return list<Glyph>
     * @harfbuzz hb-ot-shape-normalize.cc _hb_ot_shape_normalize
     */
    protected function recompose(array $buf, callable $compose, callable $ccc, callable $isMark): array
    {
        /** @var list<Glyph> $out */
        $out = [];
        $starter = 0;
        foreach ($buf as $i => $b) {
            if ($i === 0) {
                $out[] = $b;
                continue;
            }
            $k = count($out) - 1;
            if (
                $isMark($b['u'])
                && (
                    $starter === $k
                    || ($out[$k]['cc'] ?? $ccc(($out[$k] ?? self::missing())['u'])) < ($b['cc'] ?? $ccc($b['u']))
                )
            ) { // 'cc': a shaper's renumbered class (Arabic modifier combining marks)
                $c = $compose(($out[$starter] ?? self::missing())['u'], $b['u']);
                if ($c !== null && isset($this->cmap[$c])) {
                    $m = $b['cl'];
                    for ($q = $starter; $q <= $k; $q++) {
                        $m = min($m, ($out[$q] ?? self::missing())['cl']);
                    }
                    for ($q = $starter; $q <= $k && isset($out[$q]); $q++) {
                        $out[$q]['cl'] = $m;
                    }
                    $out[$starter]['u'] = $c;
                    continue;
                }
            }
            $out[] = $b;
            if (($b['cc'] ?? $ccc($b['u'])) === 0) {
                $starter = count($out) - 1;
            }
        }
        return $out;
    }

    /**
     * @harfbuzz hb-unicode.hh hb_unicode_funcs_t::modified_combining_class
     */
    protected static function ccc(int $u): int
    {
        static $t = [
            0x0E38 => 103,
            0x0E39 => 103,
            0x0E3A => 9,
            0x0E48 => 107,
            0x0E49 => 107,
            0x0E4A => 107,
            0x0E4B => 107,
            0x0EB8 => 118,
            0x0EB9 => 118,
            0x0EBA => 9,
            0x0EC8 => 122,
            0x0EC9 => 122,
            0x0ECA => 122,
            0x0ECB => 122,
        ];
        if (!isset($t[$u])) {
            // other marks: Unicode classes
            return $u >= 0x0E00 && $u <= 0x0EFF ? 0 : self::norm()['ccc'][$u] ?? 0;
        }
        $c = $t[$u];
        return $c === 103 ? 3 : $c; // HarfBuzz renumbers class 103 (U+0E38, U+0E39) to 3
    }

    // HarfBuzz: a CGJ that did not prevent any reordering (next class 0, or previous class <= next class) is skippable
    /**
     * @param list<Glyph> $buf
     * @param callable(int): int $ccc
     * @harfbuzz hb-ot-shape-normalize.cc _hb_ot_shape_normalize
     */
    protected function markSkippableCgj(array &$buf, callable $ccc): void
    {
        for ($i = 1, $n = count($buf); ($i + 1) < $n; $i++) {
            if (
                ($buf[$i] ?? self::missing())['u'] === 0x034F
                && (
                    $ccc(($buf[$i + 1] ?? self::missing())['u']) === 0
                    || $ccc(($buf[$i - 1] ?? self::missing())['u']) <= $ccc(($buf[$i + 1] ?? self::missing())['u'])
                )
            ) {
                $buf[$i]['cgjSkip'] = true;
            }
        }
    }

    /**
     * @param list<Glyph> $buf
     * @param null|callable(int): int $cccFn
     * @harfbuzz hb-ot-shape-normalize.cc _hb_ot_shape_normalize
     */
    protected function sortMarks(array &$buf, ?callable $cccFn = null): void
    {
        $cc = $cccFn ?? self::ccc(...);
        $n = count($buf);
        for ($i = 0; $i < $n; $i++) {
            $b = $buf[$i] ?? self::missing();
            if ($cc($b['u0'] ?? $b['u']) === 0) {
                continue;
            }
            $j = $i;
            while (isset($buf[$j]) && $cc($buf[$j]['u0'] ?? $buf[$j]['u']) !== 0) {
                $j++;
            }
            if (($j - $i) > self::MAX_COMBINING_MARKS) {
                // HarfBuzz leaves longer runs as they are
                $i = $j;
                continue;
            }
            if (($j - $i) > 1) {
                $run = array_slice($buf, $i, $j - $i);
                $keys = array_keys($run);
                usort($keys, static function (int $a, int $b) use ($run, $cc): int {
                    $ra = $run[$a] ?? self::missing();
                    $rb = $run[$b] ?? self::missing();
                    $d = $cc($ra['u0'] ?? $ra['u']) - $cc($rb['u0'] ?? $rb['u']);
                    return $d !== 0 ? $d : $a - $b;
                });
                $sorted = [];
                foreach ($keys as $k) {
                    $sorted[] = $run[$k] ?? self::missing();
                }
                if ($sorted !== $run) {
                    $min = min(array_column($run, 'cl'));
                    foreach ($sorted as &$s) {
                        $s['cl'] = $min;
                    }
                    unset($s);
                }
                array_splice($buf, $i, $j - $i, $sorted);
            }
            $i = $j;
        }
    }
}
