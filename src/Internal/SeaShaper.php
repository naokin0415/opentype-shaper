<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/*
 * Parts of this file port the behavior of HarfBuzz (https://github.com/harfbuzz/harfbuzz), MIT ("Old MIT") license,
 * Copyright (c) the HarfBuzz authors. See LICENSE-HARFBUZZ.
 */
/**
 * SeaShaper - pure-PHP shaping of Khmer and Myanmar. Behavior follows HarfBuzz 12.3.2's Khmer and Myanmar shapers
 * (MIT license); categories come from HarfBuzz's table (data/IndicData.php).
 *
 * @internal
 *
 * @phpstan-import-type Glyph from OtShaper
 * @phpstan-import-type Layout from OtShaper
 * @phpstan-import-type Lookup from OtShaper
 * @phpstan-import-type LookupFlags from OtShaper
 * @phpstan-import-type ShapeResult from OtShaper
 */
abstract class SeaShaper extends IndicShaper
{
    const KHMER_SPLIT = [
        0x17BE => [0x17C1, 0x17BE],
        0x17BF => [0x17C1, 0x17BF],
        0x17C0 => [0x17C1, 0x17C0],
        0x17C4 => [0x17C1, 0x17C4],
        0x17C5 => [0x17C1, 0x17C5],
    ];
    // HarfBuzz category names (data/IndicData.php) => one letter for the syllable patterns
    const LETTERS = [
        'C' => 'C',
        'R' => 'R',
        'V' => 'V',
        'H' => 'H',
        'J' => 'J',
        'Z' => 'Z',
        'P' => 'G',
        'D' => 'O',
        'N' => 'N',
        'S' => 'S',
        'A' => 'A',
        's' => 's',
        '?VAbv' => 'b',
        '?VBlw' => 'w',
        '?VPre' => 'p',
        '?VPst' => 't',
        '?Robatic' => 'x',
        '?Xgroup' => 'g',
        '?Ygroup' => 'Y',
        '?As' => 'a',
        '?MH' => 'h',
        '?MR' => 'r',
        '?MW' => 'W',
        '?MY' => 'y',
        '?PT' => 'T',
        '?VS' => 'v',
        '?ML' => 'l',
        'Q' => 'Q',
    ];

    /**
     * @harfbuzz -
     */
    public static function seaScript(string $text): ?string
    {
        $u = self::firstScriptedChar($text); // as HarfBuzz: the script of the first character with one
        if ($u === null) {
            return null;
        }
        $k = self::scriptKeyOf($u);
        return $k === 'khmr' || $k === 'mymr' ? $k : null;
    }

    /**
     * @harfbuzz hb-ot-shaper-khmer.cc set_khmer_properties
     * @harfbuzz hb-ot-shaper-myanmar.cc set_myanmar_properties
     */
    private function letter(int $u): string
    {
        $c = self::$data['cat'][$u] ?? 'X';
        return self::LETTERS[$c] ?? 'X';
    }

    /**
     * @param array<string, string> $pats
     * @return list<array{0: int, 1: int, 2: string}>
     * @harfbuzz -
     */
    private static function longest(string $str, array $pats): array
    {
        return self::scanSyllables($str, $pats);
    }

    /**
     * @return ShapeResult
     * @harfbuzz hb-ot-shape.cc hb_ot_shape_internal
     */
    public function shape(string $text): array
    {
        $scr = self::seaScript($text);
        if ($scr === null) {
            return parent::shape($text);
        }
        // Myanmar fonts made for 'mymr' (before the shaping specification), DFLT or latn: default shaper
        if ($scr === 'mymr') {
            $chosen = $this->chosenGsubScript(['mym2', 'mymr']);
            if (in_array($chosen, ['mymr', 'DFLT', 'latn'], true)) {
                return $this->shapeAsDefault($text, ['mym2', 'mymr']);
            }
        }
        if ($scr === 'khmr') {
            $this->manualZwj = ['pref', 'blwf', 'abvf', 'pstf', 'cfar', 'pres', 'abvs', 'blws', 'psts', 'mark', 'mkmk'];
            $this->manualZwnj = $this->manualZwj;
        } else {
            $this->manualZwj = ['rphf', 'pref', 'blwf', 'pstf', 'pres', 'abvs', 'blws', 'psts', 'mark', 'mkmk'];
            $this->manualZwnj = [];
        }
        if ($this->scr !== $scr) {
            $this->scr = $scr;
            $tags = $scr === 'khmr' ? ['khmr'] : ['mym2'];
            $this->fsub = $this->pickScriptFeatures($this->gsub, $tags);
            $this->fpos = $this->pickScriptFeatures($this->gpos, $tags);
        }
        $buf = $this->normalize($text, $scr === 'khmr' ? self::KHMER_SPLIT : []);
        foreach ($buf as &$b) {
            $this->mapGlyph($b);
            $b['c'] = $this->letter($b['u']);
            $b['lig'] = false;
            $b['sub'] = false;
            $b['mult'] = false;
            $b['p'] = 0;
            $b['m'] = ['ccmp' => true, 'locl' => true];
        }
        unset($b);
        $cats = implode('', array_column($buf, 'c'));
        if ($scr === 'khmr') {
            $x = '(?:[JZ]*g)*';
            $cn = '(?:[CRV](?:[JZ]?x)?)';
            $tail = "{$x}p?{$x}w?{$x}(?:[JZ]?b)?{$x}t?{$x}(?:H[CRV])?Y*";
            $broken = "x?(?:H{$cn})*(?:H|{$tail})";
            $sylls = self::longest($cats, ['cons' => "(?:{$cn}|G|O){$broken}", 'broken' => $broken]);
        } else {
            $medial = 'y?a?r?(?:(?:Wh?l?|hl?|l)a?)?';
            // HarfBuzz 10.2.0: tone marks (SM, SMPst, or a pwo tone group) in any order
            $main = '(?:pv?)*b*w*A*(?:Na?)?';
            $post = 'th?l?a*b*A*(?:Na?)?';
            $tone = '(?:[SQ]|TA*N?a?)';
            $complex = "a*{$medial}{$main}(?:{$post})*{$tone}*[JZ]?";
            $tail = "(?:H[CRV]v?)*(?:H|{$complex})";
            $sylls = self::longest($cats, [
                'cons' => "(?:RaH|s)?[CRVGO]v?{$tail}",
                'j' => '[JZQ]',
                'broken' => "(?:RaH)?v?{$tail}",
            ]);
        }
        // broken clusters: insert a dotted circle
        $dc = $this->cmap[0x25CC] ?? 0;
        if ($dc) {
            $types = [];
            foreach ($sylls as [, , $t]) {
                $types[] = $t;
            }
            $dcs = self::dottedCircleSyllables($types);
            $shift = 0; // dotted circles inserted before the syllable
            $with = [];
            foreach ($sylls as $k => [$s, $e, $t]) {
                $s += $shift;
                $e += $shift;
                if ($t === 'broken' && isset($dcs[$k])) {
                    $x = self::at($buf, $s);
                    $x['u'] = 0x25CC;
                    $x['g'] = $dc;
                    $x['c'] = 'O';
                    $x['dc'] = true;
                    $x['sub'] = false;
                    array_splice($buf, $s, 0, [$x]);
                    $e++;
                    $shift++;
                }
                $with[] = [$s, $e, $t];
            }
            $sylls = $with;
        }
        $out = [];
        $this->preShaperStages($buf, $this->fsub, false); // rvrn, required feature, ltra/ltrm, fractions (HarfBuzz)
        $pendingAfter = [];
        $this->edgeMerges = [];
        foreach ($sylls as $sid => [$s, $e, $type]) {
            $sb = array_slice($buf, $s, $e - $s);
            $this->edgeMerges = $pendingAfter;
            $carry = $this->applyEdgeMergesAfter($sb);
            foreach ($sb as &$b) {
                $b['syl'] = $sid;
            }
            unset($b);
            if ($scr === 'khmr') {
                if ($type !== 'other') {
                    $this->khmerReorder($sb);
                }
                // locl, ccmp come after the reordering for Khmer (pauses: setup, reorder, then locl/ccmp + basic
                // features)
                $this->applyStage(
                    $this->gsub,
                    $this->fsub,
                    ['locl', 'ccmp', 'pref', 'blwf', 'abvf', 'pstf', 'cfar'],
                    $sb,
                    ['locl', 'ccmp', 'pref', 'blwf', 'abvf', 'pstf', 'cfar'],
                );
            } else {
                $this->applyStage($this->gsub, $this->fsub, ['locl', 'ccmp'], $sb, ['locl', 'ccmp']);
                if ($type !== 'other' && $type !== 'j') {
                    $this->myanmarReorder($sb);
                }
                foreach (['rphf', 'pref', 'blwf', 'pstf'] as $f) {
                    foreach ($sb as &$b) {
                        $b['m'][$f] = true;
                    }
                    unset($b);
                    $this->applyStage($this->gsub, $this->fsub, [$f], $sb, [$f]);
                }
            }
            $pendingAfter = array_merge(
                $carry,
                array_values(array_filter($this->edgeMerges, static fn(array $m): bool => $m[0] === 'after')),
            );
            $this->edgeMerges = array_values(array_filter(
                $this->edgeMerges,
                static fn(array $m): bool => $m[0] === 'before',
            ));
            $this->applyEdgeMergesBefore($out);
            foreach ($sb as $b) {
                $out[] = $b;
            }
        }
        $buf = $out;
        // Khmer: 'clig' is required; 'liga' stays on (HarfBuzz)
        $final = ['pres', 'abvs', 'blws', 'psts', 'calt', 'clig', 'liga', 'rclt', 'rlig'];
        foreach ($buf as &$b) {
            foreach ($final as $f) {
                $b['m'][$f] = true;
            }
        }
        unset($b);
        $this->applyStage($this->gsub, $this->fsub, $final, $buf);
        foreach ($buf as &$b) {
            $b['xa'] = $this->adv[$b['g']] ?? 0;
            $this->fallbackSpaceAdvance($b);
            $b['m'] = array_fill_keys(self::GPOS, true);
        }
        unset($b);
        // zero mark widths (early); without GPOS the mark keeps its place (HarfBuzz zero_mark_widths_by_gdef)
        if ($scr === 'mymr') {
            $adjust = $this->adjustMarksWhenZeroing();
            foreach ($buf as &$b) {
                if ($this->cls($b) === 3) {
                    if ($adjust) {
                        $b['xo'] -= $b['xa'];
                    }
                    $b['xa'] = 0;
                }
            }
            unset($b);
        }
        $this->applyStage($this->gpos, $this->fpos, self::GPOS, $buf);
        // no kern table: this shaper has no fallback positioning (HarfBuzz 12.2.0)
        $this->propagateAttachments($buf);
        $this->hideDefaultIgnorables($buf);
        $r = [];
        foreach ($buf as $b) {
            $r[] = [$b['g'], $b['xo'], $b['yo'], $b['xa'], $b['cl']];
        }
        return ['upem' => $this->upem, 'glyphs' => $r];
    }

    /**
     * @param list<Glyph> $sb
     * @harfbuzz hb-ot-shaper-khmer.cc reorder_consonant_syllable
     */
    private function khmerReorder(array &$sb): void
    {
        $start = 0;
        $end = count($sb);
        // Setup masks.
        // Post-base
        for ($i = $start + 1; $i < $end && isset($sb[$i]); $i++) {
            $sb[$i]['m']['blwf'] = true;
            $sb[$i]['m']['abvf'] = true;
            $sb[$i]['m']['pstf'] = true;
        }
        $coengs = 0;
        for ($i = $start + 1; $i < $end; $i++) {
            // When a COENG + (Cons | IndV) combination are found (and subscript count is less than two) the character
            // combination is handled according to the subscript type of the character following the COENG.
            // ...
            // Subscript Type 2 - The COENG + RO characters are reordered to immediately before the base glyph. Then the
            // COENG + RO characters are assigned to have the 'pref' OpenType feature applied to them.
            $c = self::at($sb, $i)['c'];
            if ($c === 'H' && $coengs <= 2 && ($i + 1) < $end) {
                $coengs++;
                if (self::at($sb, $i + 1)['c'] === 'R') {
                    $sb[$i]['m']['pref'] = true;
                    $sb[$i + 1]['m']['pref'] = true;
                    // Move the Coeng,Ro sequence to the start.
                    $this->mergeClusterRange($sb, $start, $i + 2);
                    $t = array_splice($sb, $i, 2);
                    array_splice($sb, $start, 0, $t);
                    // Mark the subsequent stuff with 'cfar'.  Used in Khmer.
                    if (isset($this->fsub['cfar'])) {
                        for ($j = $i + 2; $j < $end && isset($sb[$j]); $j++) {
                            $sb[$j]['m']['cfar'] = true;
                        }
                    }
                    $coengs = 2; // Done.
                }
            } elseif ($c === 'p') { // Reorder left matra piece.
                // Move to the start.
                $this->mergeClusterRange($sb, $start, $i + 1);
                self::moveGlyph($sb, $i, $start);
            }
        }
    }

    /**
     * @param list<Glyph> $sb
     * @harfbuzz hb-ot-shaper-myanmar.cc initial_reordering_consonant_syllable
     */
    private function myanmarReorder(array &$sb): void
    {
        $start = 0;
        $end = count($sb);
        $base = $end;
        $hasReph = false;
        $limit = $start;
        if (
            ($start + 3) <= $end
            && self::at($sb, $start)['c'] === 'R'
            && self::at($sb, $start + 1)['c'] === 'a'
            && self::at($sb, $start + 2)['c'] === 'H'
        ) {
            $limit += 3;
            $base = $start;
            $hasReph = true;
        }
        if (!$hasReph) {
            $base = $limit;
        }
        for ($i = $limit; $i < $end; $i++) {
            if (str_contains('CsRVGO', self::at($sb, $i)['c'])) { // is_consonant_myanmar
                $base = $i;
                break;
            }
        }
        // Reorder!
        $i = $start;
        for (; $i < ($start + ($hasReph ? 3 : 0)); $i++) {
            $sb[$i]['p'] = self::P_AFTER_MAIN;
        }
        for (; $i < $base; $i++) {
            $sb[$i]['p'] = self::P_PRE_C;
        }
        if ($i < $end) {
            $sb[$i]['p'] = self::P_BASE_C;
            $i++;
        }
        $pos = self::P_AFTER_MAIN;
        // The following loop may be ugly, but it implements all of Myanmar reordering!
        for (; $i < $end && isset($sb[$i]); $i++) {
            $c = $sb[$i]['c'];
            if ($c === 'r') { // Pre-base reordering
                $sb[$i]['p'] = self::P_PRE_C;
                continue;
            }
            if ($c === 'p') { // Left matra
                $sb[$i]['p'] = self::P_PRE_M;
                continue;
            }
            if ($c === 'v') {
                $sb[$i]['p'] = self::at($sb, $i - 1)['p'];
                continue;
            }
            if ($pos === self::P_AFTER_MAIN && $c === 'w') {
                $pos = self::P_BELOW_C;
                $sb[$i]['p'] = $pos;
                continue;
            }
            if ($pos === self::P_BELOW_C && $c === 'A') {
                $sb[$i]['p'] = self::P_BEFORE_SUB;
                continue;
            }
            if ($pos === self::P_BELOW_C && $c === 'w') {
                $sb[$i]['p'] = $pos;
                continue;
            }
            if ($pos === self::P_BELOW_C) { // and not A (the test before)
                $pos = self::P_AFTER_SUB;
                $sb[$i]['p'] = $pos;
                continue;
            }
            $sb[$i]['p'] = $pos;
        }
        // Sit tight, rock 'n roll!
        // (hb_buffer_t::sort: insertion sort, merging the clusters of moved ranges)
        for ($i = $start + 1; $i < $end; $i++) {
            $p = self::at($sb, $i)['p'];
            $j = $i;
            while ($j > $start && self::at($sb, $j - 1)['p'] > $p) {
                $j--;
            }
            if ($j === $i) {
                continue;
            }
            $this->mergeClusterRange($sb, $j, $i + 1);
            self::moveGlyph($sb, $i, $j);
        }
        // Flip left-matra sequence.
        $first = $end;
        $last = $end;
        for ($i = $start; $i < $end; $i++) {
            if (self::at($sb, $i)['p'] === self::P_PRE_M) {
                if ($first === $end) {
                    $first = $i;
                }
                $last = $i;
            }
        }
        // https://github.com/harfbuzz/harfbuzz/issues/3863
        if ($first < $last) {
            // No need to merge clusters, done already?
            $this->reverse($sb, $first, $last + 1);
            // Reverse back VS, etc.
            $i = $first;
            for ($j = $i; $j <= $last; $j++) {
                if (self::at($sb, $j)['c'] === 'p') {
                    $this->reverse($sb, $i, $j + 1);
                    $i = $j + 1;
                }
            }
        }
    }
}
