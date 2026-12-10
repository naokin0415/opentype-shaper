<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/*
 * Parts of this file port the behavior of HarfBuzz (https://github.com/harfbuzz/harfbuzz), MIT ("Old MIT") license,
 * Copyright (c) the HarfBuzz authors. See LICENSE-HARFBUZZ.
 */
/**
 * Fallbacks, for OtShaper: marks positioned without GPOS, spaces without glyphs of their own, mark widths zeroed,
 * default ignorables hidden. A part of OtShaper, in a file of its own for reading.
 *
 * @phpstan-import-type Glyph from OtShaper
 * @phpstan-import-type Extents from OtShaper
 *
 * @internal
 * @phpstan-require-extends OtShaper
 */
trait OtShaperFallback
{
    // HarfBuzz _hb_ot_shape_fallback_spaces (before GPOS)
    /**
     * @param Glyph $b
     * @harfbuzz hb-ot-shape-fallback.cc _hb_ot_shape_fallback_spaces
     */
    protected function fallbackSpaceAdvance(array &$b): void
    {
        $t = $b['spf'] ?? null;
        if ($t === null || $t === 'space' || $b['lig']) {
            return;
        }
        if (is_int($t)) {
            $b['xa'] = intdiv($this->upem + intdiv($t, 2), $t);
        } elseif ($t === 'em418') {
            $b['xa'] = intdiv($this->upem * 4, 18);
        } elseif ($t === 'figure') {
            for ($c = 0x30; $c <= 0x39; $c++) {
                $g = $this->cmap[$c] ?? null;
                if ($g !== null) {
                    $b['xa'] = $this->adv[$g] ?? 0;
                    break;
                }
            }
        } elseif ($t === 'punct') {
            $g = $this->cmap[0x2E] ?? $this->cmap[0x2C] ?? null;
            if ($g !== null) {
                $b['xa'] = $this->adv[$g] ?? 0;
            }
        } elseif ($t === 'narrow') {
            $b['xa'] = intdiv($b['xa'], 2);
        }
    }

    /**
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-shape.cc hb_ot_hide_default_ignorables
     */
    protected function hideDefaultIgnorables(array &$buf): void
    {
        $space = $this->cmap[0x20] ?? null;
        $out = [];
        for ($i = 0, $n = count($buf); $i < $n; $i++) {
            $b = $buf[$i] ?? self::missing();
            if (!$b['sub'] && self::isDefaultIgnorable($b['u'])) {
                if ($space !== null) {
                    // only the glyph changes (HarfBuzz)
                    $b['g'] = $space;
                    $out[] = $b;
                    continue;
                }
                // no space glyph: deleted, its cluster merged as HarfBuzz delete_glyphs_inplace() does
                $cl = $b['cl'];
                if (($i + 1) < $n && ($buf[$i + 1] ?? self::missing())['cl'] === $cl) {
                    // the cluster survives
                    continue;
                }
                if ($out !== []) { // merge backward
                    $old = ($out[count($out) - 1] ?? self::missing())['cl'];
                    if ($cl < $old) {
                        for ($k = count($out) - 1; isset($out[$k]) && $out[$k]['cl'] === $old; $k--) {
                            $out[$k]['cl'] = $cl;
                        }
                    }
                    continue;
                }
                if (($i + 1) < $n) { // merge forward
                    $old = ($buf[$i + 1] ?? self::missing())['cl'];
                    $new = min($cl, $old);
                    for ($k = $i + 1; isset($buf[$k]) && $buf[$k]['cl'] === $old; $k++) {
                        $buf[$k]['cl'] = $new;
                    }
                }
                continue;
            }
            $out[] = $b;
        }
        $buf = $out;
    }

    /**
     * HarfBuzz adjust_mark_positioning_when_zeroing: mark offsets are moved by their advance only without GPOS and
     * without a kern table with cross-stream kerning (has_cross_stream), and only left to right
     * @harfbuzz hb-buffer.cc hb_buffer_t::clear_positions
     */
    protected function adjustMarksWhenZeroing(bool $anyDirection = false): bool
    {
        if ($this->gpos && !$this->gposDisabled || !$anyDirection && $this->rtl) {
            // plan.apply_gpos
            return false;
        }
        if (!isset($this->tables['kern']) || !$this->kernApplies) {
            return true;
        }
        $k = $this->t('kern');
        if ($this->u16($k) === 0) { // OpenType kern: coverage byte 0x04 (cross-stream)
            for ($i = 0, $n = $this->u16($k + 2), $o = $k + 4; $i < $n && ($o + 6) <= strlen($this->d); $i++) {
                if ($this->u16($o + 4) & 0x04) {
                    return false;
                }
                $len = $this->u16($o + 2);
                if ($len < 6) {
                    break;
                }
                $o += $len;
            }
        } elseif ($this->u32($k) === 0x0001_0000) { // Apple kern: coverage 0x40 (cross-stream)
            for ($i = 0, $n = $this->u32($k + 4), $o = $k + 8; $i < $n && ($o + 8) <= strlen($this->d); $i++) {
                if ($this->u16($o + 4) & 0x4000) {
                    return false;
                }
                $len = $this->u32($o);
                if ($len < 8) {
                    break;
                }
                $o += $len;
            }
        }
        return true;
    }

    /**
     * HarfBuzz recategorize_combining_class (hb-ot-shape-fallback.cc)
     *
     * @harfbuzz hb-ot-shape-fallback.cc recategorize_combining_class
     */
    protected static function recategorizeClass(int $u, int $k): int
    {
        if ($k >= 200) {
            return $k;
        }
        if (($u & ~0xFF) === 0x0E00) {
            if ($k === 0) {
                if (in_array($u, [0x0E31, 0x0E34, 0x0E35, 0x0E36, 0x0E37, 0x0E47, 0x0E4C, 0x0E4D, 0x0E4E], true)) {
                    $k = 232;
                } elseif (in_array($u, [0x0EB1, 0x0EB4, 0x0EB5, 0x0EB6, 0x0EB7, 0x0EBB, 0x0ECC, 0x0ECD], true)) {
                    $k = 230;
                } elseif ($u === 0x0EBC) {
                    $k = 220;
                }
            } elseif ($u === 0x0E3A) {
                $k = 222;
            }
        }
        static $m = [
            22 => 220,
            15 => 220,
            16 => 220,
            17 => 220,
            23 => 220,
            18 => 220,
            19 => 220,
            20 => 220,
            21 => 220,
            24 => 220,
            25 => 220,
            13 => 214,
            10 => 232,
            11 => 228,
            14 => 228,
            26 => 230,
            28 => 230,
            29 => 230,
            31 => 230,
            32 => 230,
            27 => 230,
            34 => 230,
            35 => 230,
            36 => 230,
            30 => 220,
            33 => 220,
            3 => 222,
            107 => 232,
            118 => 220,
            122 => 230,
            129 => 220,
            132 => 230,
            131 => 220,
        ];
        return $m[$k] ?? $k;
    }

    /**
     * HarfBuzz _hb_ot_shape_fallback_mark_position: without GPOS mark positioning, marks are placed around their base
     * by the glyphs' extents and the marks' (recategorized) combining classes. $buf in logical order with positions
     * resolved.
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-shape-fallback.cc _hb_ot_shape_fallback_mark_position
     * @harfbuzz hb-ot-shape-fallback.cc position_cluster_impl
     */
    protected function fallbackMarkPosition(array &$buf, bool $adjust, bool $rtl): void
    {
        $isMark = /** @param Glyph $b */ static fn(array $b): bool => !($b['vsCf'] ?? false)
        && !($b['gcLo'] ?? false)
        && self::isUnicodeMark($b['u']);
        // HarfBuzz 12: hidden and default-ignorable glyphs (CGJ, ZWJ, variation selectors) neither end a cluster nor a
        // run of marks
        $pass = /** @param Glyph $b */ static fn(array $b): bool => (
            self::isHidden($b['u']) && !($b['cgjSkip'] ?? false)
            || !$b['sub'] && self::isDefaultIgnorable($b['u'])
        );
        $n = count($buf);
        $start = 0;
        for ($i = 1; $i <= $n; $i++) {
            if ($i < $n && ($isMark($buf[$i] ?? self::missing()) || $pass($buf[$i]))) {
                continue;
            }
            // position_cluster
            if (($i - $start) >= 2) {
                for ($b = $start; $b < $i; $b++) {
                    if (!$isMark($buf[$b] ?? self::missing())) {
                        $j = $b + 1;
                        while ($j < $i && ($isMark($buf[$j] ?? self::missing()) || $pass($buf[$j]))) {
                            $j++;
                        }
                        $this->positionAroundBase($buf, $b, $j, $adjust, $rtl);
                        $b = $j - 1;
                    }
                }
            }
            $start = $i;
        }
    }

    /**
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-shape-fallback.cc position_around_base
     */
    protected function positionAroundBase(array &$buf, int $base, int $end, bool $adjust, bool $rtl): void
    {
        $be = $this->glyphExtents(($buf[$base] ?? self::missing())['g']);
        if ($be === null) { // zero_mark_advances
            for ($i = $base + 1; $i < $end; $i++) {
                if (!($buf[$i]['gcLo'] ?? false) && \OpenTypeShaper\Unicode::gc($buf[$i]['u']) === 'Mn') {
                    if ($adjust) {
                        $buf[$i]['xo'] -= $buf[$i]['xa'];
                    }
                    $buf[$i]['xa'] = 0;
                }
            }
            return;
        }
        $be[1] += $buf[$base]['yo'];
        $be[0] = 0;
        $be[2] = $this->adv[$buf[$base]['g']] ?? 0;
        $lid = $this->ligId($buf[$base]);
        $nc = $this->numComps($buf[$base]);
        $xo = 0;
        $yo = 0;
        if (!$rtl) {
            $xo -= $buf[$base]['xa'];
        }
        $ce = $be;
        $lastComp = -1;
        $lastCls = 255;
        $cl = $be;
        for ($i = $base + 1; $i < $end; $i++) {
            $k = $buf[$i]['fcc'] ?? 0;
            if ($k) {
                if ($nc > 1) {
                    $tid = $this->ligId($buf[$i] ?? self::missing());
                    $tc = $this->ligComp($buf[$i]) - 1;
                    if (!$lid || $lid !== $tid || $tc >= $nc) {
                        $tc = $nc - 1;
                    }
                    if ($lastComp !== $tc) {
                        $lastComp = $tc;
                        $lastCls = 255;
                        $ce = $be;
                        $ce[0] += !$rtl ? intdiv($tc * $ce[2], $nc) : intdiv(($nc - 1 - $tc) * $ce[2], $nc);
                        $ce[2] = intdiv($ce[2], $nc);
                    }
                }
                if ($lastCls !== $k) {
                    $lastCls = $k;
                    $cl = $ce;
                }
                $this->positionMark($buf[$i], $cl, $k, $rtl);
                $buf[$i]['xa'] = 0;
                $buf[$i]['xo'] += $xo;
                $buf[$i]['yo'] += $yo;
            } else {
                if (!$rtl) {
                    $xo -= ($buf[$i] ?? self::missing())['xa'];
                } else {
                    $xo += ($buf[$i] ?? self::missing())['xa'];
                }
            }
        }
    }

    /**
     * @param Glyph $m
     * @param Extents $be
     * @harfbuzz hb-ot-shape-fallback.cc position_mark
     */
    protected function positionMark(array &$m, array &$be, int $k, bool $rtl): void
    {
        $me = $this->glyphExtents($m['g']);
        if ($me === null) {
            return;
        }
        $gap = intdiv($this->upem, 16);
        $m['xo'] = 0;
        $m['yo'] = 0;
        if ($k === 233 || $k === 234) {
            $m['xo'] += !$rtl ? $be[0] + $be[2] - intdiv($me[2], 2) - $me[0] : $be[0] - intdiv($me[2], 2) - $me[0];
        } elseif (in_array($k, [200, 218, 228], true)) {
            $m['xo'] += $be[0] - $me[0];
        } elseif (in_array($k, [216, 222, 232], true)) {
            $m['xo'] += $be[0] + $be[2] - $me[2] - $me[0];
        } else {
            $m['xo'] += $be[0] + intdiv($be[2] - $me[2], 2) - $me[0];
        }
        if (in_array($k, [233, 218, 220, 222, 200, 202], true)) {
            if ($k !== 200 && $k !== 202) {
                $be[3] -= $gap;
            }
            $m['yo'] = $be[1] + $be[3] - $me[1];
            if ($gap > 0 === $m['yo'] > 0) {
                $be[3] -= $m['yo'];
                $m['yo'] = 0;
            }
            $be[3] += $me[3];
        } elseif (in_array($k, [234, 228, 230, 232, 214, 216], true)) {
            if ($k !== 214 && $k !== 216) {
                $be[1] += $gap;
                $be[3] -= $gap;
            }
            $m['yo'] = $be[1] - ($me[1] + $me[3]);
            if ($gap > 0 !== $m['yo'] > 0) {
                $c = intdiv(-$m['yo'], 2);
                $be[1] += $c;
                $be[3] -= $c;
                $m['yo'] += $c;
            }
            $be[1] -= $me[3];
            $be[3] += $me[3];
        }
    }

    /** Marks' combining classes as HarfBuzz keeps them for fallback positioning, then the fallback itself when the plan
     * has it
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-shape-fallback.cc _hb_ot_shape_fallback_mark_position_recategorize_marks
     */
    protected function maybeFallbackMarks(array &$buf, bool $rtl): void
    {
        if (!$this->adjustMarksWhenZeroing(true)) {
            // plan.fallback_mark_positioning: no GPOS, no cross-stream kern
            return;
        }
        foreach ($buf as &$b) {
            if (($b['vsCf'] ?? false) || ($b['gcLo'] ?? false) || !self::isUnicodeMark($b['u'])) {
                $b['fcc'] = 0;
                continue;
            }
            $c = $b['cc'] ?? self::hbMcc($b['u']);
            $b['fcc'] = \OpenTypeShaper\Unicode::gc($b['u']) === 'Mn' ? self::recategorizeClass($b['u'], $c) : $c;
        }
        unset($b);
        $this->fallbackMarkPosition($buf, $this->adjustMarksWhenZeroing(), $rtl);
    }
}
