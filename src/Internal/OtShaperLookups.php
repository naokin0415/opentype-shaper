<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/*
 * Parts of this file port the behavior of HarfBuzz (https://github.com/harfbuzz/harfbuzz), MIT ("Old MIT") license,
 * Copyright (c) the HarfBuzz authors. See LICENSE-HARFBUZZ.
 */
/**
 * Applying the lookups, for OtShaper: the stages of features, GSUB and GPOS subtables, value records, cursive
 * attachment and the propagation of attachment offsets. A part of OtShaper, in a file of its own for reading.
 *
 * @phpstan-import-type Layout from OtShaper
 * @phpstan-import-type Lookup from OtShaper
 * @phpstan-import-type Glyph from OtShaper
 *
 * @internal
 * @phpstan-require-extends OtShaper
 */
trait OtShaperLookups
{
    /**
     * Apply the lookups of a stage (features => lookups) in lookup order; a glyph is processed only if its mask has
     * one of the features
     *
     * @param ?Layout $t
     * @param array<string, list<int|string>> $featLookups
     * @param list<string> $features
     * @param list<Glyph> $buf
     * @param list<string> $perSyllable
     * @harfbuzz hb-ot-layout.cc hb_ot_map_t::apply
     * @harfbuzz hb-ot-layout.cc apply_string
     */
    protected function applyStage(
        ?array $t,
        array $featLookups,
        array $features,
        array &$buf,
        array $perSyllable = [],
    ): void {
        if ($t === null) { // the font has no GSUB or GPOS table: no features
            return;
        }
        // the required feature: GSUB's in stage 0 (preShaperStages, as HarfBuzz), GPOS's with the GPOS features
        if (isset($featLookups['*req']) && $t['isGpos']) {
            $features[] = '*req';
        }
        $byLookup = [];
        foreach ($features as $tag) {
            foreach ($featLookups[$tag] ?? [] as $li) {
                $byLookup[$li][$tag] = true;
            }
        }
        // HarfBuzz looks every enabled feature up in both tables: the common features named for GPOS (abvm, blwm, mark,
        // mkmk, curs, dist, kern) are applied from GSUB too when a font has them there, globally, in the last stage
        // (the one with calt)
        if (!$t['isGpos'] && in_array('calt', $features, true)) {
            foreach (['abvm', 'blwm', 'mark', 'mkmk', 'curs', 'dist', 'kern'] as $tag) {
                foreach ($featLookups[$tag] ?? [] as $li) {
                    $byLookup[$li][$tag] = true;
                    $byLookup[$li]['*all'] = true;
                }
            }
        }
        ksort($byLookup);
        $isGsub = !$t['isGpos'];
        foreach ($byLookup as $li => $tags) {
            if ($isGsub && $this->bufferFailed) {
                break;
            }
            $before = $buf; // copy on write: free unless the pass must be undone
            $lk = $this->lookup($t, $li);
            $first = $lk['first'];
            $this->sylLimit = array_intersect_key($tags, array_flip($perSyllable)) !== [];
            $this->curTags = $tags;
            $this->inGpos = $t['isGpos'];
            $this->autoZwj = array_intersect_key($tags, array_flip($this->manualZwj)) === [];
            $this->autoZwnj = array_intersect_key($tags, array_flip($this->manualZwnj)) === [];
            if ($lk['reverse']) {
                for ($i = count($buf) - 1; $i >= 0; $i--) {
                    if (
                        isset($first[($buf[$i] ?? self::missing())['g']])
                        && (
                            isset($tags['*req'])
                            || isset($tags['*all'])
                            || array_intersect_key($tags, $buf[$i]['m']) !== []
                        )
                        && !$this->ignored($buf[$i], $lk)
                    ) {
                        $this->applyAt($t, $lk, $buf, $i);
                    }
                }
                continue;
            }
            for ($i = 0; $i < count($buf);) {
                $g = ($buf[$i] ?? self::missing())['g'];
                if (
                    !isset($first[$g])
                    || !isset($tags['*req'])
                    && !isset($tags['*all'])
                    && array_intersect_key($tags, $buf[$i]['m']) === []
                    || $this->ignored($buf[$i], $lk)
                ) {
                    $i++;
                    continue;
                }
                $adv = $this->applyAt($t, $lk, $buf, $i);
                if ($this->bufferFailed) {
                    break;
                }
                $i += $adv === null ? 1 : self::stepAfter($adv);
            }
            if ($isGsub && $this->bufferFailed) {
                // HarfBuzz: the failed pass is not synced
                $buf = $before;
                break;
            }
        }
        $this->sylLimit = false;
        $this->curTags = [];
    }

    /**
     * Would the feature's lookups substitute exactly this glyph sequence (no context with zeroContext)?
     *
     * @param array<string, list<int>> $featLookups
     * @param list<int> $glyphs
     * @harfbuzz hb-ot-layout.cc hb_ot_layout_lookup_would_substitute
     */
    protected function wouldSubstitute(array $featLookups, string $tag, array $glyphs): bool
    {
        $gsub = $this->gsub;
        if ($gsub === null) {
            return false;
        }
        foreach ($featLookups[$tag] ?? [] as $li) {
            $lk = $this->lookup($gsub, $li);
            foreach ($lk['subs'] as [$ty, $so]) {
                $cov = $this->firstCoverage($ty, $so, false);
                if (!isset($cov[$glyphs[0] ?? self::missing()])) {
                    continue;
                }
                if (in_array($ty, [1, 2, 3, 8], true) && count($glyphs) === 1) {
                    // HarfBuzz would_apply: single, multiple, alternate, reverse chaining
                    return true;
                }
                if ($ty === 4) {
                    $ls = $so + $this->u16($so + 6 + (2 * ($cov[$glyphs[0]] ?? self::missing())));
                    for ($k = 0, $n = $this->u16($ls); $k < $n; $k++) {
                        $lig = $ls + $this->u16($ls + 2 + (2 * $k));
                        $cc = $this->u16($lig + 2);
                        if ($cc !== count($glyphs)) {
                            continue;
                        }
                        $ok = true;
                        for ($m = 1; $m < $cc; $m++) {
                            if ($this->u16($lig + 4 + (2 * ($m - 1))) !== ($glyphs[$m] ?? self::missing())) {
                                $ok = false;
                                break;
                            }
                        }
                        if ($ok) {
                            return true;
                        }
                    }
                }
                if (in_array($ty, [5, 6], true) && $this->wouldApplyContext($ty === 6, $so, $glyphs)) {
                    return true;
                }
            }
        }
        return false;
    }

    // HarfBuzz would_apply for (chaining) contextual lookups with zero context: no backtrack/lookahead, exact input
    // length
    /**
     * @param list<int> $glyphs
     * @harfbuzz hb-ot-layout-gsubgpos.hh context_would_apply_lookup
     */
    protected function wouldApplyContext(bool $chain, int $so, array $glyphs): bool
    {
        $rules = $this->contextRules($chain, $so, $glyphs[0] ?? self::missing());
        if (!$rules) {
            return false;
        }
        foreach ($rules as $rule) {
            [$bt, $in, $la] = $rule;
            $cds = $rule[5] ?? null;
            if ($this->zeroContext && ($bt !== [] || $la !== []) || (count($in) + 1) !== count($glyphs)) {
                continue;
            }
            if (isset($rule[6]) && !isset($rule[6][$glyphs[0]])) {
                continue;
            }
            $ok = true;
            foreach ($in as $k => $m) {
                $gid = $glyphs[$k + 1] ?? self::missing();
                if (!$this->matches($m, $gid, $cds)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    /**
     * Try the subtables at position $i; returns how far to advance (null = no match)
     *
     * @param Layout $t
     * @param Lookup $lk
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-layout.cc apply_forward
     */
    protected function applyAt(array $t, array $lk, array &$buf, int $i): ?int
    {
        foreach ($lk['subs'] as [$type, $so]) {
            $r = $t['isGpos'] ? $this->gposSub($type, $so, $lk, $buf, $i) : $this->gsubSub($type, $so, $lk, $buf, $i);
            if ($r !== null) {
                return $r;
            }
        }
        return null;
    }

    /**
     * @param Lookup $lk
     * @param list<Glyph> $buf
     * @harfbuzz OT/Layout/GSUB/SubstLookupSubTable.hh SubstLookupSubTable::dispatch
     */
    protected function gsubSub(int $type, int $so, array $lk, array &$buf, int $i): ?int
    {
        $g = ($buf[$i] ?? self::missing())['g'];
        switch ($type) {
            case 1:
                $cov = $this->coverage($so + $this->u16($so + 2));
                if (!isset($cov[$g])) {
                    return null;
                }
                if ($this->u16($so) !== 1 && $cov[$g] >= $this->u16($so + 4)) {
                    // HarfBuzz: index beyond the substitutes
                    return null;
                }
                $buf[$i]['g'] = $this->u16($so) === 1
                    ? ($g + $this->s16($so + 4)) & 0xFFFF
                    : $this->u16($so + 6 + (2 * $cov[$g]));
                $buf[$i]['sub'] = true;
                return 1;
            case 2:
                $cov = $this->coverage($so + $this->u16($so + 2));
                if (!isset($cov[$g])) {
                    return null;
                }
                $seq = $so + $this->u16($so + 6 + (2 * $cov[$g]));
                $n = $this->u16($seq);
                $new = [];
                self::$mseq++;
                for ($k = 0; $k < $n; $k++) {
                    // one glyph: replace_glyph keeps the glyph's flags (HarfBuzz)
                    $x = $buf[$i];
                    $x['g'] = $this->u16($seq + 2 + (2 * $k));
                    $x['sub'] = true;
                    if ($n > 1) {
                        $x['mult'] = true;
                        $x['mseq'] = self::$mseq;
                        $x['mcomp'] = $k;
                    }
                    $new[] = $x;
                }
                if ((count($buf) - 1 + $n) > $this->maxLen) {
                    // HarfBuzz: enlarge() fails past max_len
                    $this->bufferFailed = true;
                    return null;
                }
                array_splice($buf, $i, 1, $new);
                // 0: the glyph was deleted (an empty sequence, as Uniscribe and HarfBuzz allow); the next glyph is now
                // at $i
                return $n;
            case 3: // alternate: features are applied with value 1, so the first alternate (as HarfBuzz does)
                $cov = $this->coverage($so + $this->u16($so + 2));
                if (!isset($cov[$g])) {
                    return null;
                }
                $as = $so + $this->u16($so + 6 + (2 * $cov[$g]));
                if ($this->u16($as) < 1) {
                    return null;
                }
                $buf[$i]['g'] = $this->u16($as + 2);
                $buf[$i]['sub'] = true;
                return 1;
            case 4:
                $cov = $this->coverage($so + $this->u16($so + 2));
                if (!isset($cov[$g])) {
                    return null;
                }
                $ls = $so + $this->u16($so + 6 + (2 * $cov[$g]));
                for ($k = 0, $n = $this->u16($ls); $k < $n; $k++) {
                    $lig = $ls + $this->u16($ls + 2 + (2 * $k));
                    $cc = $this->u16($lig + 2);
                    $pos = [$i];
                    $j = $i;
                    $ok = true;
                    // HarfBuzz match_input: components attached to ligature components must belong to the same one as
                    // the first
                    $ligbase = 0;
                    $total = 0;
                    for ($m = 1; $m < $cc; $m++) {
                        $want = $this->u16($lig + 4 + (2 * ($m - 1)));
                        $j = $this->nextIdx($buf, $j, $lk, static fn(int $gg): bool => $gg === $want);
                        if ($j < 0) {
                            $ok = false;
                            break;
                        }
                        $pos[] = $j;
                        if (!$this->ligCompatible($buf, $i, $j, $lk, $ligbase)) {
                            $ok = false;
                            break;
                        }
                        $total += $this->numComps($buf[$j] ?? self::missing());
                    }
                    if (!$ok) {
                        continue;
                    }
                    $total += $this->numComps($buf[$i] ?? self::missing());
                    $this->mergeClusterRange($buf, $pos[0], end($pos) + 1); // merge clusters
                    // HarfBuzz ligate_input: a ligature of marks only, or of a base glyph and marks only, gets no
                    // ligature id; marks between the components (and those after, if the last component was a ligature)
                    // get the new component numbers
                    $firstCls = $this->cls($buf[$pos[0] ?? self::missing()] ?? self::missing());
                    $markLig = $firstCls === 3;
                    $baseLig = $firstCls === 1;
                    foreach (array_slice($pos, 1) as $p) {
                        if ($this->cls($buf[$p] ?? self::missing()) !== 3) {
                            $markLig = false;
                            $baseLig = false;
                            break;
                        }
                    }
                    $isLig = !$markLig && !$baseLig;
                    $lid = $isLig ? ++self::$ligSeq : 0;
                    // HarfBuzz ligate_input: a ligature (with an id) whose first character is a nonspacing mark becomes
                    // a letter (Lo): no longer a mark for fallback positioning, its modified combining class reads 0
                    if ($isLig && \OpenTypeShaper\Unicode::gc(($buf[$i] ?? self::missing())['u']) === 'Mn') {
                        $buf[$i]['gcLo'] = true;
                        $buf[$i]['fcc'] = 0;
                    }
                    $lastId = $this->ligId($buf[$i] ?? self::missing());
                    $lastNum = $this->numComps($buf[$i]);
                    $soFar = $lastNum;
                    for ($m = 1; $m < $cc; $m++) {
                        if ($isLig) {
                            for ($p = ($pos[$m - 1] ?? self::missing()) + 1; $p < ($pos[$m] ?? self::missing()); $p++) {
                                $tc = $this->ligComp($buf[$p] ?? self::missing());
                                if (!$tc) {
                                    $tc = $lastNum;
                                }
                                $buf[$p]['ligid'] = $lid;
                                $buf[$p]['ligcomp'] = $soFar - $lastNum + min($tc, $lastNum);
                                // set_lig_props_for_mark replaces all lig props
                                unset($buf[$p]['ligbase'], $buf[$p]['ligcomps']);
                            }
                        }
                        $last = $buf[$pos[$m] ?? self::missing()] ?? self::missing();
                        $lastId = $this->ligId($last);
                        $lastNum = $this->numComps($last);
                        $soFar += $lastNum;
                    }
                    if (!$markLig && $lastId) {
                        for ($p = end($pos) + 1, $nb = count($buf); $p < $nb; $p++) {
                            if ($this->ligId($buf[$p] ?? self::missing()) !== $lastId) {
                                break;
                            }
                            $tc = $this->ligComp($buf[$p]);
                            if (!$tc) {
                                break;
                            }
                            $buf[$p]['ligid'] = $lid;
                            $buf[$p]['ligcomp'] = $soFar - $lastNum + min($tc, $lastNum);
                            // set_lig_props_for_mark replaces all lig props
                            unset($buf[$p]['ligbase'], $buf[$p]['ligcomps']);
                        }
                    }
                    if ($isLig) {
                        $buf[$i]['ligid'] = $lid;
                        $buf[$i]['ligcomps'] = $total;
                        $buf[$i]['ligbase'] = true;
                        unset($buf[$i]['ligcomp']);
                    }
                    if (!$this->hasClasses) {
                        $allMarks = true;
                        foreach ($pos as $p) {
                            if (($buf[$p]['gc'] ?? 1) !== 3) {
                                $allMarks = false;
                            }
                        }
                        if (!$allMarks) {
                            $buf[$i]['gc'] = 2;
                        }
                    }
                    $buf[$i]['g'] = $this->u16($lig);
                    $buf[$i]['sub'] = true;
                    $buf[$i]['lig'] = true;
                    $buf[$i]['mult'] = false;
                    foreach (array_reverse(array_slice($pos, 1)) as $p) {
                        array_splice($buf, $p, 1);
                    }
                    return 1;
                }
                return null;
            case 8: // reverse chaining contextual single substitution (format 1)
                $cov = $this->coverage($so + $this->u16($so + 2));
                if (!isset($cov[$g])) {
                    return null;
                }
                if ($this->depth > 0) {
                    // HarfBuzz: no chaining to this type (not applied from a context lookup)
                    return null;
                }
                $o = $so + 4;
                $nb = $this->u16($o);
                $bt = [];
                for ($k = 0; $k < $nb; $k++) {
                    $bt[] = $this->coverage($so + $this->u16($o + 2 + (2 * $k)));
                }
                $o += 2 + (2 * $nb);
                $nl = $this->u16($o);
                $la = [];
                for ($k = 0; $k < $nl; $k++) {
                    $la[] = $this->coverage($so + $this->u16($o + 2 + (2 * $k)));
                }
                $o += 2 + (2 * $nl);
                if ($cov[$g] >= $this->u16($o)) {
                    return null;
                }
                $j = $i;
                foreach ($bt as $c) {
                    $j = $this->prevIdx($buf, $j, $lk, static fn(int $gg): bool => isset($c[$gg]), true);
                    if ($j < 0) {
                        return null;
                    }
                }
                $j = $i;
                foreach ($la as $c) {
                    $j = $this->nextIdx($buf, $j, $lk, static fn(int $gg): bool => isset($c[$gg]), true);
                    if ($j < 0) {
                        return null;
                    }
                }
                $buf[$i]['g'] = $this->u16($o + 2 + (2 * $cov[$g]));
                $buf[$i]['sub'] = true;
                return 1;
            case 5:
            case 6:
                return $this->context($type === 6, $so, $lk, $buf, $i, false);
        }
        // lookup() keeps subtables of known types only, so this is not reached
        // @codeCoverageIgnoreStart
        return null;

        // @codeCoverageIgnoreEnd
    }

    /**
     * @param Lookup $lk
     * @param list<Glyph> $buf
     * @harfbuzz OT/Layout/GPOS/PosLookupSubTable.hh PosLookupSubTable::dispatch
     */
    protected function gposSub(int $type, int $so, array $lk, array &$buf, int $i): ?int
    {
        $g = ($buf[$i] ?? self::missing())['g'];
        switch ($type) {
            case 1:
                $cov = $this->coverage($so + $this->u16($so + 2));
                if (!isset($cov[$g])) {
                    return null;
                }
                $vf = $this->u16($so + 4);
                if ($this->u16($so) !== 1 && $cov[$g] >= $this->u16($so + 6)) {
                    // HarfBuzz: index beyond the values
                    return null;
                }
                $vr = $this->u16($so) === 1 ? $so + 6 : $so + 8 + ($cov[$g] * self::vrSize($vf));
                $this->applyValue($buf[$i], $vf, $vr);
                return 1;
            case 2:
                $cov = $this->coverage($so + $this->u16($so + 2));
                if (!isset($cov[$g])) {
                    return null;
                }
                $j = $this->nextIdx($buf, $i, $lk);
                if ($j < 0) {
                    return null;
                }
                $g2 = ($buf[$j] ?? self::missing())['g'];
                $vf1 = $this->u16($so + 4);
                $vf2 = $this->u16($so + 6);
                $s1 = self::vrSize($vf1);
                $s2 = self::vrSize($vf2);
                if ($this->u16($so) === 1) {
                    $ps = $so + $this->u16($so + 10 + (2 * $cov[$g]));
                    $n = $this->u16($ps);
                    $rs = 2 + $s1 + $s2;
                    $k = self::bsearch($n, fn(int $m): int => $g2 <=> $this->u16($ps + 2 + ($m * $rs)));
                    if ($k === null) {
                        return null;
                    }
                    $rec = $ps + 2 + ($k * $rs) + 2;
                } else {
                    $c1 = $this->classDef($so + $this->u16($so + 8))[$g] ?? 0;
                    $cd2 = $this->classDef($so + $this->u16($so + 10));
                    $c2 = $cd2[$g2] ?? 0;
                    $n2 = $this->u16($so + 14);
                    if ($c1 >= $this->u16($so + 12) || $c2 >= $n2) {
                        // HarfBuzz: classes beyond the counts
                        return null;
                    }
                    $rec = $so + 16 + ((($c1 * $n2) + $c2) * ($s1 + $s2));
                }
                $this->applyValue($buf[$i], $vf1, $rec);
                $this->applyValue($buf[$j], $vf2, $rec + $s1);
                return $vf2 !== 0 ? $j - $i + 1 : 1;
            case 3: // cursive attachment (HarfBuzz CursivePosFormat1; horizontal, left to right)
                $cov = $this->coverage($so + $this->u16($so + 2));
                if (!isset($cov[$g])) {
                    return null;
                }
                $entry = $this->u16($so + 6 + (4 * $cov[$g]));
                if (!$entry) {
                    return null;
                }
                $j = $this->prevIdx($buf, $i, $lk);
                if ($j < 0) {
                    return null;
                }
                $gj = ($buf[$j] ?? self::missing())['g'];
                if (!isset($cov[$gj])) {
                    return null;
                }
                $exit = $this->u16($so + 6 + (4 * $cov[$gj]) + 2);
                if (!$exit) {
                    return null;
                }
                $exitX = $this->s16($so + $exit + 2);
                $exitY = $this->s16($so + $exit + 4);
                $entryX = $this->s16($so + $entry + 2);
                $entryY = $this->s16($so + $entry + 4);
                if ($this->rtl) { // HarfBuzz CursivePosFormat1, HB_DIRECTION_RTL
                    $d = $exitX + $buf[$j]['xo'];
                    $buf[$j]['xa'] -= $d;
                    $buf[$j]['xo'] -= $d;
                    $buf[$i]['xa'] = $entryX + ($buf[$i] ?? self::missing())['xo'];
                } else {
                    $buf[$j]['xa'] = $exitX + $buf[$j]['xo'];
                    $d = $entryX + ($buf[$i] ?? self::missing())['xo'];
                    $buf[$i]['xa'] -= $d;
                    $buf[$i]['xo'] -= $d;
                }
                // cross direction: the child aligns itself against its parent (without RightToLeft: the current glyph
                // is the child)
                if ($lk['flag'] & 1) {
                    $child = $j;
                    $parent = $i;
                    $yOff = $entryY - $exitY;
                } else {
                    $child = $i;
                    $parent = $j;
                    $yOff = $exitY - $entryY;
                }
                $this->reverseCursive($buf, $child, $parent);
                $buf[$child]['catt'] = $parent;
                $buf[$child]['yo'] = $yOff;
                if (($buf[$parent]['catt'] ?? null) === $child) {
                    $buf[$parent]['catt'] = null;
                    $buf[$parent]['yo'] = 0;
                }
                return 1;
            case 4:
            case 6:
                $mcov = $this->coverage($so + $this->u16($so + 2));
                if (!isset($mcov[$g])) {
                    return null;
                }
                if ($type === 4) {
                    $j = $this->markBaseIdx($buf, $i, $this->coverage($so + $this->u16($so + 4)));
                } else {
                    $lk2 = $lk;
                    $lk2['flag'] = $lk['flag'] & ~0x0E; // keep mark filtering, do not skip marks
                    $j = $this->prevIdx($buf, $i, $lk2);
                    if ($j >= 0 && $this->cls($buf[$j] ?? self::missing()) !== 3) {
                        $j = -1;
                    }
                    // HarfBuzz MarkMarkPos: both marks on the same ligature component (or neither on a ligature),
                    // unless one of them is itself a ligature of marks
                    if ($j >= 0) {
                        $id1 = $this->ligId($buf[$i] ?? self::missing());
                        $id2 = $this->ligId($buf[$j] ?? self::missing());
                        $c1 = $this->ligComp($buf[$i]);
                        $c2 = $this->ligComp($buf[$j]);
                        $good = $id1 === $id2 ? $id1 === 0 || $c1 === $c2 : $id1 > 0 && !$c1 || $id2 > 0 && !$c2;
                        if (!$good) {
                            $j = -1;
                        }
                    }
                }
                if ($j < 0) {
                    return null;
                }
                $bcov = $this->coverage($so + $this->u16($so + 4));
                $gj = ($buf[$j] ?? self::missing())['g'];
                if (!isset($bcov[$gj])) {
                    return null;
                }
                $classCount = $this->u16($so + 6);
                $ma = $so + $this->u16($so + 8);
                $ba = $so + $this->u16($so + 10);
                $mrec = $ma + 2 + (4 * $mcov[$g]);
                $mclass = $this->u16($mrec);
                $mAnchor = $ma + $this->u16($mrec + 2);
                $bAnchorOff = $this->u16($ba + 2 + (2 * (($bcov[$gj] * $classCount) + $mclass)));
                if (!$bAnchorOff) {
                    return null;
                }
                $bAnchor = $ba + $bAnchorOff;
                $buf[$i]['xo'] = $this->s16($bAnchor + 2) - $this->s16($mAnchor + 2);
                $buf[$i]['yo'] = $this->s16($bAnchor + 4) - $this->s16($mAnchor + 4);
                $buf[$i]['att'] = $j;
                return 1;
            case 5: // mark-to-ligature: attach to the last component of the preceding ligature
                $mcov = $this->coverage($so + $this->u16($so + 2));
                if (!isset($mcov[$g])) {
                    return null;
                }
                $j = $this->markBaseIdx($buf, $i);
                if ($j < 0) {
                    return null;
                }
                $lcov = $this->coverage($so + $this->u16($so + 4));
                $gj = ($buf[$j] ?? self::missing())['g'];
                if (!isset($lcov[$gj])) {
                    return null;
                }
                $classCount = $this->u16($so + 6);
                $ma = $so + $this->u16($so + 8);
                $la = $so + $this->u16($so + 10);
                $mrec = $ma + 2 + (4 * $mcov[$g]);
                $mclass = $this->u16($mrec);
                $mAnchor = $ma + $this->u16($mrec + 2);
                $attach = $la + $this->u16($la + 2 + (2 * $lcov[$gj]));
                $comps = $this->u16($attach);
                if ($comps === 0) {
                    return null;
                }
                $mid = $this->ligId($buf[$i] ?? self::missing());
                $mcomp = $this->ligComp($buf[$i]);
                $comp = $mid && $mid === ($buf[$j]['ligid'] ?? -1) && $mcomp > 0 ? min($comps, $mcomp) - 1 : $comps - 1;
                $aOff = $this->u16($attach + 2 + (2 * (($comp * $classCount) + $mclass)));
                if (!$aOff) {
                    return null;
                }
                $lAnchor = $attach + $aOff;
                $buf[$i]['xo'] = $this->s16($lAnchor + 2) - $this->s16($mAnchor + 2);
                $buf[$i]['yo'] = $this->s16($lAnchor + 4) - $this->s16($mAnchor + 4);
                $buf[$i]['att'] = $j;
                return 1;
            case 7:
            case 8:
                return $this->context($type === 8, $so, $lk, $buf, $i, true);
        }
        // lookup() keeps subtables of known types only, so this is not reached
        // @codeCoverageIgnoreStart
        return null;

        // @codeCoverageIgnoreEnd
    }

    /**
     * @harfbuzz OT/Layout/GPOS/ValueFormat.hh ValueFormat::get_len
     */
    protected static function vrSize(int $vf): int
    {
        $n = 0;
        for ($b = 0; $b < 8; $b++) {
            if ($vf & (1 << $b)) {
                $n += 2;
            }
        }
        return $n;
    }

    /**
     * @param Glyph $b
     * @harfbuzz OT/Layout/GPOS/ValueFormat.hh ValueFormat::apply_value
     */
    protected function applyValue(array &$b, int $vf, int $o): void
    {
        if ($vf & 1) {
            $b['xo'] += $this->s16($o);
            $o += 2;
        }
        if ($vf & 2) {
            $b['yo'] += $this->s16($o);
            $o += 2;
        }
        if ($vf & 4) {
            $b['xa'] += $this->s16($o);
            $o += 2;
        }
    }

    // HarfBuzz reverse_cursive_minor_offset: if the child was already attached to another glyph, reverse that chain
    /**
     * @param list<Glyph> $buf
     * @harfbuzz OT/Layout/GPOS/CursivePosFormat1.hh reverse_cursive_minor_offset
     */
    protected function reverseCursive(array &$buf, int $i, int $newParent): void
    {
        $j = $buf[$i]['catt'] ?? null;
        if ($j === null) {
            return;
        }
        $buf[$i]['catt'] = null;
        if ($j === $newParent) {
            return;
        }
        $this->reverseCursive($buf, $j, $newParent);
        $buf[$j]['yo'] = -($buf[$i] ?? self::missing())['yo'];
        $buf[$j]['catt'] = $i;
    }

    /**
     * Mark attachment: offsets relative to the base, minus the advances between base and mark (left to right)
     *
     * @param list<Glyph> $buf
     * @harfbuzz OT/Layout/GPOS/GPOS.hh GPOS::position_finish_offsets
     */
    protected function propagateAttachments(array &$buf): void
    {
        // HarfBuzz order: default-ignorable characters get no advance and no horizontal offset before attachment
        // offsets are resolved; the vertical offset stays (HarfBuzz 12 hb_ot_zero_width_default_ignorables, horizontal
        // text)
        foreach ($buf as &$z) {
            if (!$z['sub'] && self::isDefaultIgnorable($z['u'])) {
                $z['xa'] = 0;
                $z['xo'] = 0;
            }
        }
        unset($z);
        // HarfBuzz propagate_attachment_offsets: each attachment is resolved once, its parent first, at most 64 deep
        // (HB_MAX_NESTING_LEVEL: deeper, the offsets of the parent are not added); in buffer order, backward for right
        // to left
        $n = count($buf);
        if (!$this->rtl) {
            for ($i = 0; $i < $n; $i++) {
                if (self::attachmentPending($buf, $i)) {
                    $this->propagateAttachment($buf, $i, 64);
                }
            }
        } else {
            for ($i = $n - 1; $i >= 0; $i--) {
                if (self::attachmentPending($buf, $i)) {
                    $this->propagateAttachment($buf, $i, 64);
                }
            }
        }
    }

    /**
     * @param list<Glyph> $buf
     * @harfbuzz -
     */
    protected static function attachmentPending(array $buf, int $i): bool
    {
        $b = $buf[$i] ?? self::missing();
        return ($b['catt'] ?? null) !== null || $b['att'] !== null;
    }

    /**
     * Resolves the attachment of glyph $i (its parent's first, $level more levels at most)
     *
     * @param list<Glyph> $buf
     * @harfbuzz OT/Layout/GPOS/GPOS.hh propagate_attachment_offsets
     */
    protected function propagateAttachment(array &$buf, int $i, int $level): void
    {
        $b = $buf[$i] ?? self::missing();
        $cursive = ($b['catt'] ?? null) !== null;
        $j = $cursive ? $b['catt'] : $b['att'];
        $b['catt'] = null;
        $b['att'] = null;
        $buf[$i] = $b;
        if ($j === null || $j < 0 || $j >= count($buf) || $level === 0) {
            return;
        }
        if (self::attachmentPending($buf, $j)) {
            $this->propagateAttachment($buf, $j, $level - 1); // changes glyphs of the chain from $j, not $i
        }
        $p = $buf[$j] ?? self::missing();
        $b['yo'] += $p['yo'];
        if (!$cursive) { // cursive chain: only the vertical offset follows the parent
            $b['xo'] += $p['xo'];
            if ($j < $i) {
                if ($this->rtl) {
                    for ($k = $j + 1; $k <= $i; $k++) {
                        $b['xo'] += ($buf[$k] ?? self::missing())['xa'];
                    }
                } else {
                    for ($k = $j; $k < $i; $k++) {
                        $b['xo'] -= ($buf[$k] ?? self::missing())['xa'];
                    }
                }
            }
        }
        $buf[$i] = $b;
    }
}
