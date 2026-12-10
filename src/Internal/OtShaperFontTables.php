<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/*
 * Parts of this file port the behavior of HarfBuzz (https://github.com/harfbuzz/harfbuzz), MIT ("Old MIT") license,
 * Copyright (c) the HarfBuzz authors. See LICENSE-HARFBUZZ.
 */
/**
 * The font's own tables, for OtShaper: cmap (with variation sequences, format 14), hmtx, GDEF, kern, the glyphs'
 * extents (glyf, CFF) and characters. A part of OtShaper, in a file of its own for reading.
 *
 * mago analyzes a trait's method alone and as OtShaper's: for an index of a list the code has bounded, one says
 * possibly undefined, the other that "?? self::missing()" is redundant; the latter is expected where it says so.
 *
 * @phpstan-import-type Glyph from OtShaper
 * @phpstan-import-type Extents from OtShaper
 *
 * @internal
 * @phpstan-require-extends OtShaper
 */
trait OtShaperFontTables
{
    /**
     * @harfbuzz hb-ot-cmap-table.hh CmapSubtableFormat14::get_glyph_variant
     */
    protected function readCmap14(int $o): void
    {
        $n = $this->u32($o + 6);
        for ($i = 0; $i < $n; $i++) {
            $r = $o + 10 + (11 * $i);
            $vs = ($this->u8($r) << 16) | $this->u16($r + 1);
            $def = $this->u32($r + 3);
            $nondef = $this->u32($r + 7);
            $e = ['def' => [], 'map' => []];
            if ($def) {
                $d = $o + $def;
                for ($k = 0, $m = $this->u32($d); $k < $m; $k++) {
                    $q = $d + 4 + (4 * $k);
                    $st = ($this->u8($q) << 16) | $this->u16($q + 1);
                    $e['def'][] = [$st, $st + $this->u8($q + 3)];
                }
            }
            if ($nondef) {
                $d = $o + $nondef;
                for ($k = 0, $m = $this->u32($d); $k < $m; $k++) {
                    $q = $d + 4 + (5 * $k);
                    $e['map'][($this->u8($q) << 16) | $this->u16($q + 1)] = $this->u16($q + 3);
                }
            }
            $this->uvs[$vs] = $e;
        }
    }

    // Glyph of a variation sequence (HarfBuzz get_variation_glyph), or null
    /**
     * @harfbuzz hb-ot-cmap-table.hh cmap::accelerator_t::get_variation_glyph
     */
    protected function variationGlyph(int $u, int $vs): ?int
    {
        if (!isset($this->uvs[$vs])) {
            return null;
        }
        if (isset($this->uvs[$vs]['map'][$u])) {
            return $this->uvs[$vs]['map'][$u];
        }
        foreach ($this->uvs[$vs]['def'] as [$a, $b]) {
            if ($u >= $a && $u <= $b) {
                return $this->cmap[$u] ?? null;
            }
        }
        return null;
    }

    /**
     * @param Glyph $b
     * @harfbuzz hb-ot-shape-normalize.cc decompose_current_character
     */
    protected function glyphOf(array &$b): int
    {
        if (isset($b['vg'])) {
            return $b['vg'];
        }
        $u = $b['u'];
        $g = $this->cmap[$u] ?? null;
        if ($g !== null) {
            return $g;
        }
        if ($b['noFb'] ?? false) {
            // in a cluster with a variation selector: no space or U+2011 fallback
            return 0;
        }
        $space = $this->cmap[0x20] ?? null;
        if (isset(self::SPACE_FALLBACK[$u]) && $space !== null) {
            $b['spf'] = self::SPACE_FALLBACK[$u];
            return $space;
        }
        $hyphen = $this->cmap[0x2010] ?? null;
        if ($u === 0x2011 && $hyphen !== null) {
            return $hyphen;
        }
        return 0;
    }

    /**
     * @harfbuzz hb-unicode.hh hb_unicode_funcs_t::is_variation_selector
     */
    protected static function isVs(int $u): bool
    {
        return $u >= 0xFE00 && $u <= 0xFE0F || $u >= 0xE_0100 && $u <= 0xE_01EF;
    }

    /**
     * @harfbuzz hb-ot-cmap-table.hh cmap::find_best_subtable
     */
    protected function readCmap(): void
    {
        // subtable chosen as HarfBuzz 8.5 and later do (by platform and encoding, whatever its format); Macintosh last:
        // MacRoman (1,0), then any other Macintosh subtable (ASCII only)
        $c = $this->t('cmap');
        $n = $this->u16($c + 2);
        $by = [];
        for ($i = 0; $i < $n; $i++) {
            $p = $this->u16($c + 4 + (8 * $i));
            $e = $this->u16($c + 6 + (8 * $i));
            $o = $c + $this->u32($c + 8 + (8 * $i));
            if (($o + 2) > strlen($this->d)) {
                continue;
            }
            $by["{$p},{$e}"] ??= $o;
            if ($p === 0 && $e === 5 && $this->u16($o) === 14) {
                $this->readCmap14($o);
            }
        }
        $best = null;
        $symbol = false;
        $mac = null;
        foreach (['3,0', '3,10', '0,6', '0,4', '3,1', '0,3', '0,2', '0,1', '0,0', '1,0'] as $k) {
            if (isset($by[$k])) {
                $best = $by[$k];
                $symbol = $k === '3,0';
                $mac = $k === '1,0' ? 'roman' : null;
                break;
            }
        }
        // any other Macintosh subtable: HarfBuzz's binary search of the records for platform 1, any encoding
        if ($best === null) {
            $recs = [];
            for ($i = 0; $i < $n; $i++) {
                $recs[] = [$this->u16($c + 4 + (8 * $i)), $c + $this->u32($c + 8 + (8 * $i))];
            }
            $lo = 0;
            $hi = count($recs) - 1;
            while ($lo <= $hi) {
                $mid = ($lo + $hi) >> 1;
                $p = ($recs[$mid] ?? self::missing())[0];
                if (1 < $p) {
                    $hi = $mid - 1;
                } elseif (1 > $p) {
                    $lo = $mid + 1;
                } else {
                    if (($recs[$mid][1] + 2) <= strlen($this->d)) {
                        $best = $recs[$mid][1];
                        $mac = 'ascii';
                    }
                    break;
                }
            }
        }
        // like HarfBuzz: no subtable, or one in a format it does not read (2, 8), maps every character to glyph 0
        if ($best === null || !in_array($f = $this->u16($best), [0, 4, 6, 10, 12, 13], true)) {
            return;
        }
        if ($f === 13) { // many-to-one ranges: searched, not expanded
            $n = $this->u32($best + 12);
            $ranges = [];
            for ($i = 0; $i < $n; $i++) {
                $r = $best + 16 + (12 * $i);
                $s = $this->u32($r);
                $e = $this->u32($r + 4);
                if ($e < $s || $e > 0x10_FFFF) {
                    self::corrupt();
                }
                $ranges[] = [$s, $e, $this->u32($r + 8)];
            }
            $this->cmap = new CmapRanges($ranges);
            return;
        }
        $map = [];
        if ($f === 12) {
            $n = $this->u32($best + 12);
            for ($i = 0; $i < $n; $i++) {
                $r = $best + 16 + (12 * $i);
                $s = $this->u32($r);
                $e = $this->u32($r + 4);
                $g = $this->u32($r + 8);
                if ($e < $s || $e > 0x10_FFFF || (count($map) + $e - $s) > 0x11_0000) {
                    self::corrupt();
                }
                for ($cp = $s; $cp <= $e; $cp++) {
                    if ($g + $cp - $s) {
                        $map[$cp] = $g + $cp - $s;
                    }
                }
            }
        } elseif ($f === 4) {
            $segX2 = $this->u16($best + 6);
            $ends = $best + 14;
            $starts = $ends + $segX2 + 2;
            $deltas = $starts + $segX2;
            $ranges = $deltas + $segX2;
            for ($i = 0; $i < ($segX2 / 2); $i++) {
                $end = $this->u16($ends + (2 * $i));
                $start = $this->u16($starts + (2 * $i));
                $delta = $this->u16($deltas + (2 * $i));
                $ro = $this->u16($ranges + (2 * $i));
                for ($cp = $start; $cp <= $end && $cp !== 0xFFFF; $cp++) {
                    if ($ro === 0) {
                        $g = ($cp + $delta) & 0xFFFF;
                    } else {
                        $g = $this->u16($ranges + (2 * $i) + $ro + (2 * ($cp - $start)));
                        if ($g) {
                            $g = ($g + $delta) & 0xFFFF;
                        }
                    }
                    if ($g) {
                        $map[$cp] = $g;
                    }
                }
            }
        } elseif ($f === 0) { // byte encoding table: 256 one-byte glyph ids
            for ($cp = 0; $cp < 256; $cp++) {
                $g = ord($this->d[$best + 6 + $cp] ?? "\0");
                if ($g) {
                    $map[$cp] = $g;
                }
            }
        } else { // 6 and 10: a trimmed array of 16-bit glyph ids
            [$first, $count, $arr] = $f === 6
                ? [$this->u16($best + 6), $this->u16($best + 8), $best + 10]
                : [$this->u32($best + 12), $this->u32($best + 16), $best + 20];
            if (($first + $count) > 0x11_0000) {
                self::corrupt();
            }
            for ($i = 0; $i < $count; $i++) {
                $g = $this->u16($arr + (2 * $i));
                if ($g) {
                    $map[$first + $i] = $g;
                }
            }
        }
        // symbol fonts: U+0000..U+00FF are also looked up at U+F000..U+F0FF (HarfBuzz get_nominal_glyph)
        // by the font page of a version-0 OS/2 table (HarfBuzz get_font_page): none, or the private-use code points of
        // legacy Simplified and Traditional Arabic fonts (HarfBuzz _hb_arabic_pua_simp_map, _hb_arabic_pua_trad_map);
        // other pages: no remap
        if ($mac !== null) { // HarfBuzz get_glyph_from_ascii / get_glyph_from_macroman
            $raw = $map;
            $map = [];
            for ($u = 0; $u < 0x80; $u++) {
                if (isset($raw[$u])) {
                    $map[$u] = $raw[$u];
                }
            }
            if ($mac === 'roman') {
                foreach (self::MACROMAN as $u) {
                    $c = self::unicodeToMacroman($u);
                    if ($c && isset($raw[$c]) && !isset($map[$u])) {
                        $map[$u] = $raw[$c];
                    }
                }
            }
        }
        if ($symbol) {
            $page = 0;
            if (isset($this->tables['OS/2']) && $this->u16($os2 = $this->t('OS/2')) === 0) {
                $page = $this->u16($os2 + 62) & 0xFF00;
            }
            if ($page === 0) {
                for ($cp = 0; $cp <= 0xFF; $cp++) {
                    $g = $map[0xF000 + $cp] ?? null;
                    if (!isset($map[$cp]) && $g !== null) {
                        $map[$cp] = $g;
                    }
                }
            } elseif ($page === 0xB200 || $page === 0xB300) {
                /** @var array{simp: array<int, int>, trad: array<int, int>} $pua */
                $pua = require dirname(__DIR__, 2) . '/data/ArabicPua.php';
                foreach ($page === 0xB200 ? $pua['simp'] : $pua['trad'] as $cp => $from) {
                    $g = $map[$from] ?? null;
                    if (!isset($map[$cp]) && $g !== null) {
                        $map[$cp] = $g;
                    }
                }
            }
        }
        $this->cmap = $map;
    }

    /**
     * @harfbuzz -
     */
    protected function readHmtx(): void
    {
        // as HarfBuzz: no metrics, every advance is half an em
        if (!isset($this->tables['hhea']) || !isset($this->tables['hmtx'])) {
            for ($g = 0; $g < $this->numGlyphs; $g++) {
                $this->adv[$g] = intdiv((int) $this->upem, 2);
            }
            return;
        }
        $nh = $this->u16($this->t('hhea') + 34);
        $h = $this->t('hmtx');
        $last = 0;
        for ($g = 0; $g < $this->numGlyphs; $g++) {
            if ($g < $nh) {
                $last = $this->u16($h + (4 * $g));
            }
            $this->adv[$g] = $last;
        }
    }

    /**
     * @harfbuzz -
     */
    protected function readGdef(): void
    {
        $g = $this->t('GDEF');
        $minor = $this->u16($g + 2);
        $o = $this->u16($g + 4);
        if ($o !== 0) {
            $this->gclass = $this->classDef($g + $o);
        }
        $o = $this->u16($g + 10);
        if ($o !== 0) {
            $this->markAttach = $this->classDef($g + $o);
        }
        $o = $minor >= 2 ? $this->u16($g + 12) : 0;
        if ($o !== 0) {
            $ms = $g + $o;
            $n = $this->u16($ms + 2);
            for ($i = 0; $i < $n; $i++) {
                $this->markSets[$i] = array_fill_keys(
                    array_keys($this->coverage($ms + $this->u32($ms + 4 + (4 * $i)))),
                    true,
                );
            }
        }
    }

    /**
     * Text of each glyph, from the cmap and the GSUB substitutions: single and alternate substitutions keep the text of
     * the glyph they replace, a ligature has the text of its components in order, a multiple substitution gives the
     * text to its first glyph. Repeated until no glyph gets a text, so that substitutions of substituted glyphs are
     * reached. For the ToUnicode maps of PDFs: conjuncts, half forms, below forms and contextual forms get the
     * characters they stand for.
     * @return array<int, string> glyph id => text (UTF-8)
     * @harfbuzz -
     */
    public function glyphTexts(): array
    {
        $txt = [];
        if (is_array($this->cmap)) {
            $cps = array_keys($this->cmap);
            sort($cps);
            foreach ($cps as $u) {
                $c = mb_chr($u, 'UTF-8');
                if ($c !== false) { // not a surrogate
                    $txt[$this->cmap[$u] ?? 0] ??= $c;
                }
            }
        }
        $gsub = $this->gsub;
        if ($gsub === null) {
            return $txt;
        }
        $subs = [];
        for ($i = 0, $n = $this->u16($gsub['ll']); $i < $n; $i++) {
            foreach ($this->lookup($gsub, $i)['subs'] as $sub) {
                $subs[] = $sub;
            }
        }
        $set = static function (int $g, string $t) use (&$txt): void {
            if (!isset($txt[$g]) && $t !== '') {
                $txt[$g] = $t;
            }
        };
        for ($round = 0; $round < 8; $round++) {
            $before = count($txt);
            foreach ($subs as [$ty, $so]) {
                if ($ty < 1 || $ty > 4) {
                    continue;
                }
                $cov = $this->coverage($so + $this->u16($so + 2));
                $fmt = $this->u16($so);
                foreach ($cov as $g => $ci) {
                    if (!isset($txt[$g])) {
                        continue;
                    }
                    if ($ty === 1) {
                        $set(
                            $fmt === 1 ? ($g + $this->s16($so + 4)) & 0xFFFF : $this->u16($so + 6 + (2 * $ci)),
                            $txt[$g],
                        );
                    } elseif ($ty === 2) {
                        $seq = $so + $this->u16($so + 6 + (2 * $ci));
                        if ($this->u16($seq) >= 1) {
                            $set($this->u16($seq + 2), $txt[$g]);
                        }
                    } elseif ($ty === 3) {
                        $as = $so + $this->u16($so + 6 + (2 * $ci));
                        for ($k = 0, $m = $this->u16($as); $k < $m; $k++) {
                            $set($this->u16($as + 2 + (2 * $k)), $txt[$g]);
                        }
                    } else {
                        $ls = $so + $this->u16($so + 6 + (2 * $ci));
                        for ($k = 0, $m = $this->u16($ls); $k < $m; $k++) {
                            $lig = $ls + $this->u16($ls + 2 + (2 * $k));
                            $t = $txt[$g];
                            for ($c = 1, $cc = $this->u16($lig + 2); $c < $cc; $c++) {
                                $cg = $this->u16($lig + 4 + (2 * ($c - 1)));
                                if (!isset($txt[$cg])) {
                                    $t = null;
                                    break;
                                }
                                $t .= $txt[$cg];
                            }
                            if ($t !== null) {
                                $set($this->u16($lig), $t);
                            }
                        }
                    }
                }
            }
            if (count($txt) === $before) { // no glyph got a text
                break;
            }
        }
        return $txt;
    }

    /**
     * HarfBuzz hb_ot_layout_kern (kern table, when the chosen GPOS script has no kern feature or there is no GPOS):
     * pairs of glyphs found skipping marks, the value split between the first glyph's advance and the second's advance
     * and offset (cross-stream: the second glyph's y offset). OpenType kern (formats 0 and 2) and Apple kern format 0;
     * right to left the pairs are taken in visual order, as HarfBuzz reverses the buffer for non-backwards subtables.
     * @param list<Glyph> $buf
     * @param array<string, list<int>> $fpos
     * @harfbuzz hb-ot-layout.cc hb_ot_layout_kern
     */
    protected function applyKernTable(array &$buf, array $fpos, bool $rtl = false): void
    {
        if (!isset($this->tables['kern']) || isset($fpos['kern']) || !$this->kernApplies) {
            return;
        }
        $k = $this->t('kern');
        $len = strlen($this->d);
        $subs = [];
        if ($this->u16($k) === 0) {
            for ($i = 0, $n = $this->u16($k + 2), $o = $k + 4; $i < $n && ($o + 6) <= $len; $i++) {
                $sl = $this->u16($o + 2);
                $fmt = $this->u16($o + 4) >> 8;
                $cov = $this->u16($o + 4) & 0xFF;
                if ($cov & 0x01) {
                    $subs[] = [$fmt, $o, $o + 6, ($cov & 0x04) !== 0, $sl];
                }
                if ($sl < 6) {
                    break;
                }
                $o += $sl;
            }
        } elseif ($this->u32($k) === 0x0001_0000) {
            for ($i = 0, $n = $this->u32($k + 4), $o = $k + 8; $i < $n && ($o + 8) <= $len; $i++) {
                $sl = $this->u32($o);
                $cov = $this->u16($o + 4) >> 8;
                $fmt = $this->u16($o + 4) & 0xFF;
                if (!($cov & 0x80) && !($cov & 0x20)) {
                    $subs[] = [$fmt, $o, $o + 8, ($cov & 0x40) !== 0, $sl];
                }
                if ($sl < 8) {
                    break;
                }
                $o += $sl;
            }
        }
        if (!$subs) {
            return;
        }
        $lk = ['flag' => 0x08, 'markSet' => 0];
        $saved = [$this->curTags, $this->inGpos, $this->sylLimit, $this->autoZwj];
        $this->curTags = [];
        $this->inGpos = true;
        $this->sylLimit = false;
        $this->autoZwj = true; // HarfBuzz hb_kern_machine_t: a new apply context, auto_zwj true (not the last lookup's)
        if ($rtl) {
            $buf = array_reverse($buf);
        }
        $untouched = $buf; // a kern table found broken while reading is not used at all (HarfBuzz: it fails sanitize)
        try {
            foreach ($subs as [$fmt, $so, $body, $cross, $sl]) {
                if ($fmt !== 0 && $fmt !== 2 && $fmt !== 3) {
                    // format 1 (Apple state machine) not ported
                    continue;
                }
                for ($i = 0, $n = count($buf); $i < $n; $i++) {
                    $j = $this->nextIdx($buf, $i, $lk);
                    if ($j < 0) {
                        continue;
                    }
                    $v = $this->kernValue(
                        $fmt,
                        $so,
                        $body,
                        $sl,
                        // @mago-expect analysis:redundant-null-coalesce
                        ($buf[$i] ?? self::missing())['g'],
                        // @mago-expect analysis:redundant-null-coalesce
                        ($buf[$j] ?? self::missing())['g'],
                    );
                    if ($v) {
                        if ($cross) {
                            $buf[$j]['yo'] = $v;
                        } else {
                            $k1 = $v >> 1;
                            $k2 = $v - $k1;
                            $buf[$i]['xa'] += $k1;
                            $buf[$j]['xa'] += $k2;
                            $buf[$j]['xo'] += $k2;
                        }
                    }
                    $i = $j - 1;
                }
            }
        } catch (\RuntimeException $e) {
            $buf = $untouched;
        }
        if ($rtl) {
            $buf = array_reverse($buf);
        }
        [$this->curTags, $this->inGpos, $this->sylLimit, $this->autoZwj] = $saved;
    }

    /**
     * @harfbuzz hb-ot-kern-table.hh KernSubTable::get_kerning
     */
    protected function kernValue(int $fmt, int $so, int $body, int $sl, int $l, int $r): int
    {
        // glyphCount, kernValueCount, leftClassCount, rightClassCount, flags; values, left and right classes, indices
        if ($fmt === 3) {
            $gc = $this->u16($body);
            $kv = ord($this->d[$body + 2]);
            $lc = ord($this->d[$body + 3]);
            $rc = ord($this->d[$body + 4]);
            if ($l >= $gc || $r >= $gc) {
                return 0;
            }
            $vals = $body + 6;
            $lcl = $vals + (2 * $kv);
            $rcl = $lcl + $gc;
            $idx = $rcl + $gc;
            $a = ord($this->d[$lcl + $l] ?? "\0");
            $b = ord($this->d[$rcl + $r] ?? "\0");
            if ($a >= $lc || $b >= $rc) {
                return 0;
            }
            $i = ord($this->d[$idx + ($a * $rc) + $b] ?? "\xFF");
            return $i >= $kv ? 0 : $this->s16($vals + (2 * $i));
        }
        if ($fmt === 0) { // nPairs, searchRange, entrySelector, rangeShift, pairs (left, right, value) sorted
            $np = $this->u16($body);
            $key = ($l << 16) | $r;
            $m = self::bsearch(
                $np,
                fn(int $q): int => (
                    $key <=> (($this->u16($body + 8 + (6 * $q)) << 16) | $this->u16($body + 10 + (6 * $q)))
                ),
            );
            return $m === null ? 0 : $this->s16($body + 12 + (6 * $m));
        }
        // format 2: rowWidth, left and right class tables (first glyph, count, values), array; offsets from the
        // subtable
        $cls = function (int $off, int $g) use ($so): int {
            if (!$off) {
                return 0;
            }
            $t = $so + $off;
            $first = $this->u16($t);
            $n = $this->u16($t + 2);
            return ($g - $first) >= 0 && ($g - $first) < $n ? $this->u16($t + 4 + (2 * ($g - $first))) : 0;
        };
        $lv = $cls($this->u16($body + 2), $l);
        $rv = $cls($this->u16($body + 4), $r);
        // an offset from the subtable; before the array (a glyph in no class) or past the subtable: 0, as HarfBuzz
        $pos = $lv + $rv;
        return $pos >= $this->u16($body + 6) && ($pos + 2) <= $sl ? $this->s16($so + $pos) : 0;
    }

    /**
     * Glyph extents as HarfBuzz's OpenType font functions give them: from glyf, x bearing = lsb, y bearing = yMax,
     * height negative; from CFF, the bounds of the charstring's path; null without either
     *
     * @return ?Extents
     * @harfbuzz -
     */
    protected function glyphExtents(int $g): ?array
    {
        $memo = &$this->extentsMemo;
        $key = $g;
        if (array_key_exists($key, $memo)) {
            return $memo[$key];
        }
        if ($g >= $this->numGlyphs) {
            return $memo[$key] = null;
        }
        if (!isset($this->tables['glyf'])) { // CFF: bounds of the charstring's path (HarfBuzz cff1 get_extents)
            if (!isset($this->tables['CFF '])) {
                return $memo[$key] = null;
            }
            $this->cffExt ??= new CffExtents($this->d, $this->t('CFF '));
            return $memo[$key] = $this->cffExt->extents($g);
        }
        if (!isset($this->tables['loca'], $this->tables['head'])) {
            return $memo[$key] = null;
        }
        $long = $this->s16($this->t('head') + 50) !== 0;
        $loca = $this->t('loca');
        $o0 = $long ? $this->u32($loca + (4 * $g)) : 2 * $this->u16($loca + (2 * $g));
        $o1 = $long ? $this->u32($loca + (4 * $g) + 4) : 2 * $this->u16($loca + (2 * $g) + 2);
        if ($o1 <= $o0) {
            // empty glyph: zero extents
            return $memo[$key] = [0, 0, 0, 0];
        }
        $p = $this->t('glyf') + $o0;
        if (($p + 10) > strlen($this->d)) {
            return $memo[$key] = null;
        }
        $x0 = $this->s16($p + 2);
        $y0 = $this->s16($p + 4);
        $x1 = $this->s16($p + 6);
        $y1 = $this->s16($p + 8);
        $lsb = min($x0, $x1);
        if (isset($this->tables['hmtx'], $this->tables['hhea'])) {
            $nh = $this->u16($this->t('hhea') + 34);
            $h = $this->t('hmtx');
            $lsb = $g < $nh ? $this->s16($h + (4 * $g) + 2) : $this->s16($h + (4 * $nh) + (2 * ($g - $nh)));
        }
        // x_bearing, y_bearing, width, height
        return $memo[$key] = [$lsb, max($y0, $y1), max($x0, $x1) - min($x0, $x1), min($y0, $y1) - max($y0, $y1)];
    }

    /**
     * @harfbuzz -
     */
    protected static function unicodeToMacroman(int $u): int
    {
        /** @var ?array<int, int> $map */
        static $map = null;
        $map ??= array_flip(self::MACROMAN);
        return isset($map[$u]) ? 0x80 + $map[$u] : 0;
    }
}
