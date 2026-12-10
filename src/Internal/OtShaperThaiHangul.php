<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/*
 * Parts of this file port the behavior of HarfBuzz (https://github.com/harfbuzz/harfbuzz), MIT ("Old MIT") license,
 * Copyright (c) the HarfBuzz authors. See LICENSE-HARFBUZZ.
 */
/**
 * The Thai and Lao shaper and the Hangul shaper's preprocessing, for OtShaper (shaped with the default shaper's
 * features). A part of OtShaper, in a file of its own for reading.
 *
 * mago analyzes a trait's method alone and as OtShaper's: for an index of a list the code has bounded, one says
 * possibly undefined, the other that "?? self::missing()" is redundant; the latter is expected where it says so.
 *
 * @phpstan-import-type Glyph from OtShaper
 *
 * @internal
 * @phpstan-require-extends OtShaper
 */
trait OtShaperThaiHangul
{
    /**
     * HarfBuzz preprocess_text_hangul: conjoining jamo L V (T) become the precomposed syllable when the font has it, an
     * LV syllable takes a following T the same way; otherwise syllables the font lacks (or LV followed by T) are
     * decomposed into jamo, which get the ljmo, vjmo and tjmo features ('hj'). A tone mark (U+302E, U+302F) moves to
     * the start of the syllable before it unless its glyph has no width; after no syllable it gets a dotted circle.
     * @param list<Glyph> $in
     * @return list<Glyph>
     * @harfbuzz hb-ot-shaper-hangul.cc preprocess_text_hangul
     */
    protected function hangulPreprocess(array $in): array
    {
        $isL = static fn(int $u): bool => $u >= 0x1100 && $u <= 0x115F || $u >= 0xA960 && $u <= 0xA97C;
        $isV = static fn(int $u): bool => $u >= 0x1160 && $u <= 0x11A7 || $u >= 0xD7B0 && $u <= 0xD7C6;
        $isT = static fn(int $u): bool => $u >= 0x11A8 && $u <= 0x11FF || $u >= 0xD7CB && $u <= 0xD7FB;
        $combL = static fn(int $u): bool => $u >= 0x1100 && $u <= 0x1112;
        $combV = static fn(int $u): bool => $u >= 0x1161 && $u <= 0x1175;
        $combT = static fn(int $u): bool => $u >= 0x11A8 && $u <= 0x11C2;
        $has = fn(int $u): bool => isset($this->cmap[$u]);
        $zeroWidth = fn(int $u): bool => isset($this->cmap[$u]) && ($this->adv[$this->cmap[$u] ?? -1] ?? 0) === 0;
        /** @var list<Glyph> $out */
        $out = [];
        $n = count($in);
        $idx = 0;
        $start = 0;
        $end = 0;
        while ($idx < $n) {
            $u = ($in[$idx] ?? self::missing())['u'];
            if ($u === 0x302E || $u === 0x302F) {
                if ($start < $end && $end === count($out)) {
                    $out[] = $in[$idx++];
                    if (!$zeroWidth($u)) {
                        $this->mergeOutClusters($out, $in, $idx, $start, $end + 1);
                        $tone = $out[$end] ?? self::missing();
                        array_splice($out, $end, 1);
                        array_splice($out, $start, 0, [$tone]);
                    }
                } elseif ($has(0x25CC)) {
                    self::replaceGlyphs($in, $out, $idx, 1, $zeroWidth($u) ? [0x25CC, $u] : [$u, 0x25CC]);
                } else {
                    $out[] = $in[$idx++];
                }
                $start = count($out);
                $end = $start;
                continue;
            }
            $start = count($out);
            if ($isL($u) && ($idx + 1) < $n) {
                $l = $u;
                $v = ($in[$idx + 1] ?? self::missing())['u'];
                if ($isV($v)) {
                    $t = 0;
                    $tindex = 0;
                    if (($idx + 2) < $n) {
                        $t = ($in[$idx + 2] ?? self::missing())['u'];
                        if ($isT($t)) {
                            $tindex = $t - 0x11A7;
                        } else {
                            $t = 0;
                        }
                    }
                    if ($combL($l) && $combV($v) && ($t === 0 || $combT($t))) {
                        $sy = 0xAC00 + (($l - 0x1100) * 588) + (($v - 0x1161) * 28) + $tindex;
                        if ($has($sy)) {
                            self::replaceGlyphs($in, $out, $idx, $t ? 3 : 2, [$sy]);
                            $end = $start + 1;
                            continue;
                        }
                    }
                    $in[$idx]['hj'] = 'ljmo';
                    $out[] = $in[$idx++];
                    $in[$idx]['hj'] = 'vjmo';
                    $out[] = $in[$idx++];
                    if ($t) {
                        $in[$idx]['hj'] = 'tjmo';
                        $out[] = $in[$idx++];
                        $end = $start + 3;
                    } else {
                        $end = $start + 2;
                    }
                    $this->mergeOutClusters($out, $in, $idx, $start, $end);
                    continue;
                }
            } elseif ($u >= 0xAC00 && $u <= 0xD7A3) {
                $hasS = $has($u);
                $li = intdiv($u - 0xAC00, 588);
                $ni = ($u - 0xAC00) % 588;
                $vi = intdiv($ni, 28);
                $ti = $ni % 28;
                if (!$ti && ($idx + 1) < $n && $combT(($in[$idx + 1] ?? self::missing())['u'])) {
                    $ns = $u + ($in[$idx + 1] ?? self::missing())['u'] - 0x11A7;
                    if ($has($ns)) {
                        self::replaceGlyphs($in, $out, $idx, 2, [$ns]);
                        $end = $start + 1;
                        continue;
                    }
                }
                $next = $in[$idx + 1] ?? null;
                if (!$hasS || !$ti && $next !== null && $isT($next['u'])) {
                    $dec = [0x1100 + $li, 0x1161 + $vi, 0x11A7 + $ti];
                    if ($has($dec[0]) && $has($dec[1]) && (!$ti || $has($dec[2]))) {
                        $len = $ti ? 3 : 2;
                        self::replaceGlyphs($in, $out, $idx, 1, array_slice($dec, 0, $len));
                        if ($hasS) { // with a T after the syllable (the condition above)
                            $out[] = $in[$idx] ?? self::missing();
                            $idx++;
                            $len++;
                        }
                        $end = $start + $len;
                        foreach (['ljmo', 'vjmo', 'tjmo'] as $k => $hj) {
                            if (($start + $k) < $end && isset($out[$start + $k])) {
                                $out[$start + $k]['hj'] = $hj;
                            }
                        }
                        $this->mergeOutClusters($out, $in, $idx, $start, $end);
                        continue;
                    }
                }
                if ($hasS) {
                    $end = $start + 1;
                }
            }
            $out[] = $in[$idx++];
        }
        return $out;
    }

    // SARA AM (U+0E33 / U+0EB3) -> NIKHAHIT + SARA AA, NIKHAHIT moved before the preceding above-base marks
    /**
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-shaper-thai.cc preprocess_text_thai
     */
    protected function thaiPreprocess(array &$buf): void
    {
        /** @var list<Glyph> $out */
        $out = [];
        for ($idx = 0, $n = count($buf); $idx < $n; $idx++) {
            $b = $buf[$idx] ?? self::missing();
            $u = $b['u'];
            if ($u !== 0x0E33 && $u !== 0x0EB3) {
                $out[] = $b;
                continue;
            }
            $nik = $u === 0x0E33 ? 0x0E4D : 0x0ECD;
            $aa = $u === 0x0E33 ? 0x0E32 : 0x0EB2;
            $start = count($out);
            while ($start > 0 && self::isAboveBaseMark(($out[$start - 1] ?? self::missing())['u'])) {
                $start--;
            }
            $moved = array_slice($out, $start);
            $out = array_slice($out, 0, $start);
            $out[] = self::rec($nik, $b['cl']);
            foreach ($moved as $m) {
                $out[] = $m;
            }
            $out[] = self::rec($aa, $b['cl']);
            // reordered range, or NIKHAHIT (a mark) with the previous cluster (HarfBuzz merge_out_clusters)
            if ($moved) {
                $this->mergeOutClusters($out, $buf, $idx + 1, $start, count($out));
            } elseif ($start > 0) {
                $this->mergeOutClusters($out, $buf, $idx + 1, $start - 1, count($out));
            }
        }
        $buf = $out;
        if ($this->scriptOf($buf) === 'thai' && !$this->hasScript($this->gsub, 'thai')) {
            $this->thaiPua($buf);
        }
    }

    /**
     * @return 'NC'|'AC'|'RC'|'DC'|'X'
     * @harfbuzz hb-ot-shaper-thai.cc get_consonant_type
     */
    protected static function thaiConsonantType(int $u): string
    {
        if ($u === 0x0E1B || $u === 0x0E1D || $u === 0x0E1F) {
            return 'AC';
        }
        if ($u === 0x0E0D || $u === 0x0E10) {
            return 'RC';
        }
        if ($u === 0x0E0E || $u === 0x0E0F) {
            return 'DC';
        }
        return $u >= 0x0E01 && $u <= 0x0E2E ? 'NC' : 'X';
    }

    /**
     * @return null|0|1|2
     * @harfbuzz hb-ot-shaper-thai.cc get_mark_type
     */
    protected static function thaiMarkType(int $u): ?int
    {
        if ($u === 0x0E31 || $u >= 0x0E34 && $u <= 0x0E37 || $u === 0x0E47 || $u === 0x0E4D || $u === 0x0E4E) {
            // above vowel
            return 0;
        }
        if ($u >= 0x0E38 && $u <= 0x0E3A) {
            // below vowel
            return 1;
        }
        if ($u >= 0x0E48 && $u <= 0x0E4C) {
            // tone
            return 2;
        }
        return null;
    }

    /**
     * @harfbuzz hb-ot-shaper-thai.cc thai_pua_shape
     */
    protected function thaiPuaShape(int $u, string $action): int
    {
        if ($action === 'NOP' || !isset(OtShaper::THAI_PUA[$action][$u])) {
            return $u;
        }
        [$win, $mac] = OtShaper::THAI_PUA[$action][$u];
        if (isset($this->cmap[$win])) {
            return $win;
        }
        return isset($this->cmap[$mac]) ? $mac : $u;
    }

    /**
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-shaper-thai.cc do_thai_pua_shaping
     */
    protected function thaiPua(array &$buf): void
    {
        $above = self::THAI_ABOVE_START['X'];
        $below = self::THAI_BELOW_START['X'];
        $base = 0;
        foreach ($buf as $i => $b) {
            $mt = self::thaiMarkType($b['u']);
            if ($mt === null) {
                $ct = self::thaiConsonantType($b['u']);
                $above = self::THAI_ABOVE_START[$ct] ?? self::missing();
                $below = self::THAI_BELOW_START[$ct] ?? self::missing();
                $base = $i;
                continue;
            }
            [$aa, $an] = self::THAI_ABOVE[$above][$mt] ?? self::missing();
            [$ba, $bn] = self::THAI_BELOW[$below][$mt] ?? self::missing();
            $above = $an;
            $below = $bn;
            $action = $aa !== 'NOP' ? $aa : $ba;
            $k = $action === 'RD' ? $base : $i;
            // @mago-expect analysis:redundant-null-coalesce
            $new = $this->thaiPuaShape(($buf[$k] ?? self::missing())['u'], $action);
            if ($new !== $buf[$k]['u']) {
                $buf[$k]['u0'] ??= $buf[$k]['u'];
                $buf[$k]['u'] = $new;
            }
        }
    }
}
