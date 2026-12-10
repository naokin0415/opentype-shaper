<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/*
 * Parts of this file port the behavior of HarfBuzz (https://github.com/harfbuzz/harfbuzz), MIT ("Old MIT") license,
 * Copyright (c) the HarfBuzz authors. See LICENSE-HARFBUZZ.
 */
/**
 * Which glyphs a lookup sees and matches, for OtShaper: the lookup flags (glyphs skipped), the skipping iterator,
 * ligature components, (chained) context rules. A part of OtShaper, in a file of its own for reading.
 *
 * mago analyzes a trait's method alone and as OtShaper's: for an index of a list the code has bounded, one says
 * possibly undefined, the other that "?? self::missing()" is redundant; the latter is expected where it says so.
 *
 * @phpstan-import-type Layout from OtShaper
 * @phpstan-import-type Lookup from OtShaper
 * @phpstan-import-type Glyph from OtShaper
 * @phpstan-import-type LookupFlags from OtShaper
 * @phpstan-import-type Matcher from OtShaper
 * @phpstan-import-type Rule from OtShaper
 *
 * @internal
 * @phpstan-require-extends OtShaper
 */
trait OtShaperMatching
{
    /**
     * @param Glyph $e
     * @param LookupFlags $lk
     * @harfbuzz hb-ot-layout-gsubgpos.hh hb_ot_apply_context_t::check_glyph_property
     */
    protected function ignored(array $e, array $lk): bool
    {
        $gid = $e['g'];
        $f = $lk['flag'];
        $c = $this->cls($e);
        if ($c === 3) {
            if ($f & 0x08) {
                return true;
            }
            $set = $this->markSets[$lk['markSet'] ?? -1] ?? null;
            if ($f & 0x10 && $set !== null && !isset($set[$gid])) {
                // an invalid set index unsets the flag (HarfBuzz sanitize_lookup_props)
                return true;
            }
            if ($f & 0xFF00 && ($this->markAttach[$gid] ?? 0) !== ($f >> 8)) {
                return true;
            }
        }
        if ($c === 1 && $f & 0x02) {
            return true;
        }
        if ($c === 2 && $f & 0x04) {
            return true;
        }
        return false;
    }

    /**
     * @harfbuzz hb-ot-layout.hh _hb_glyph_info_is_hidden
     */
    protected static function isHidden(int $u): bool
    {
        return $u === 0x034F || $u >= 0x180B && $u <= 0x180D || $u === 0x180F || $u >= 0xE_0020 && $u <= 0xE_007F;
    }

    /**
     * @param Glyph $e
     * @param LookupFlags $lk
     * @harfbuzz hb-ot-layout-gsubgpos.hh matcher_t::may_skip
     * @harfbuzz hb-ot-layout-gsubgpos.hh matcher_t::may_match
     */
    protected function skipKind(array $e, array $lk, bool $ctx): int
    {
        if ($this->ignored($e, $lk)) {
            return 2;
        }
        $u = $e['u'];
        if (
            !$e['sub']
            && self::isDefaultIgnorable($u)
            && (!self::isHidden($u) || ($e['cgjSkip'] ?? false) || $this->inGpos)
            && ($this->inGpos || $ctx && $this->autoZwnj || $u !== 0x200C)
            && ($ctx || $this->autoZwj || $u !== 0x200D)
        ) {
            return 1;
        }
        return 0;
    }

    /**
     * @param list<Glyph> $buf
     * @param LookupFlags $lk
     * @param null|callable(int): bool $matcher
     * @harfbuzz hb-ot-layout-gsubgpos.hh skipping_iterator_t::next
     * @harfbuzz hb-ot-layout-gsubgpos.hh skipping_iterator_t::prev
     */
    protected function stepIdx(array &$buf, int $i, array $lk, int $dir, ?callable $matcher, bool $ctx): int
    {
        $n = count($buf);
        $syl = ($buf[$i] ?? self::missing())['syl'];
        for ($j = $i + $dir; $j >= 0 && $j < $n; $j += $dir) {
            // per-syllable features: matching stays in the syllable, input and context alike (HarfBuzz 12.2.0: the
            // iterators take the current glyph's syllable)
            // HarfBuzz skipping_iterator_t: may_skip first (SKIP_YES: skipped wherever it is); then may_match, where a
            // glyph of another syllable or without the feature's mask does not match (MATCH_NO), and the scan goes on
            // past it if it may be skipped (SKIP_MAYBE)
            // @mago-expect analysis:redundant-null-coalesce
            $skip = $this->skipKind($buf[$j] ?? self::missing(), $lk, $ctx);
            if ($skip === 2) {
                continue;
            }
            $sylOk = !($this->sylLimit && $buf[$j]['syl'] !== $syl && !($this->sylZeroFree && $syl === 0));
            $maskOk =
                $sylOk
                && (
                    $ctx
                    || $this->curTags === []
                    || isset($this->curTags['*all'])
                    || array_intersect_key($this->curTags, $buf[$j]['m']) !== []
                );
            if ($maskOk && ($matcher === null ? $skip === 0 : $matcher($buf[$j]['g']))) {
                return $j;
            }
            if ($skip === 0) {
                return -1;
            }
        }
        return -1;
    }

    /** HarfBuzz lig_props: ligature id; component (0 for a ligature itself; a multiplied glyph's index); number of
     * components
     * @param Glyph $b
     * @harfbuzz hb-ot-layout.hh _hb_glyph_info_get_lig_id
     */
    protected function ligId(array $b): int
    {
        return $b['ligid'] ?? 0;
    }

    /**
     * @param Glyph $b
     * @harfbuzz hb-ot-layout.hh _hb_glyph_info_get_lig_comp
     */
    protected function ligComp(array $b): int
    {
        if ($b['ligbase'] ?? false) {
            return 0;
        }
        return $b['ligcomp'] ?? ($b['mult'] ? $b['mcomp'] ?? 0 : 0);
    }

    /**
     * @param Glyph $b
     * @harfbuzz hb-ot-layout.hh _hb_glyph_info_get_lig_num_comps
     */
    protected function numComps(array $b): int
    {
        return ($b['ligbase'] ?? false) && $this->cls($b) === 2 ? $b['ligcomps'] ?? 1 : 1;
    }

    /**
     * HarfBuzz match_input, for each input glyph after the first: if the first glyph is attached to a ligature
     * component, the others must be attached to the same one (unless that ligature's base is skipped by this lookup);
     * if not, they must not be attached to another ligature's component. $ligbase: 0 not checked, 1 may not skip, 2 may
     * skip.
     * @param list<Glyph> $buf
     * @param LookupFlags $lk
     * @harfbuzz hb-ot-layout-gsubgpos.hh match_input
     */
    protected function ligCompatible(array &$buf, int $i, int $j, array $lk, int &$ligbase): bool
    {
        // @mago-expect analysis:redundant-null-coalesce
        $firstId = $this->ligId($buf[$i] ?? self::missing());
        $firstComp = $this->ligComp($buf[$i]);
        // @mago-expect analysis:redundant-null-coalesce
        $thisId = $this->ligId($buf[$j] ?? self::missing());
        $thisComp = $this->ligComp($buf[$j]);
        if ($firstId && $firstComp) {
            if ($firstId !== $thisId || $firstComp !== $thisComp) {
                if ($ligbase === 0) {
                    $found = null;
                    // @mago-expect analysis:redundant-null-coalesce
                    for ($q = $i - 1; $q >= 0 && $this->ligId($buf[$q] ?? self::missing()) === $firstId; $q--) {
                        // @mago-expect analysis:redundant-null-coalesce
                        if ($this->ligComp($buf[$q] ?? self::missing()) === 0) {
                            $found = $q;
                            break;
                        }
                    }
                    $ligbase =
                        // @mago-expect analysis:redundant-null-coalesce
                        $found !== null && $this->skipKind($buf[$found] ?? self::missing(), $lk, false) === 2 ? 2 : 1;
                }
                if ($ligbase === 1) {
                    return false;
                }
            }
        } elseif ($thisId && $thisComp && $thisId !== $firstId) {
            return false;
        }
        return true;
    }

    /**
     * @param list<Glyph> $buf
     * @param LookupFlags $lk
     * @param null|callable(int): bool $matcher
     * @harfbuzz hb-ot-layout-gsubgpos.hh skipping_iterator_t::next
     */
    protected function nextIdx(array &$buf, int $i, array $lk, ?callable $matcher = null, bool $ctx = false): int
    {
        return $this->stepIdx($buf, $i, $lk, 1, $matcher, $ctx);
    }

    /**
     * @param list<Glyph> $buf
     * @param LookupFlags $lk
     * @param null|callable(int): bool $matcher
     * @harfbuzz hb-ot-layout-gsubgpos.hh skipping_iterator_t::prev
     */
    protected function prevIdx(array &$buf, int $i, array $lk, ?callable $matcher = null, bool $ctx = false): int
    {
        return $this->stepIdx($buf, $i, $lk, -1, $matcher, $ctx);
    }

    // Base for mark attachment (HarfBuzz MarkBasePos / MarkLigPos): the previous glyph that is not a mark, skipping
    // joiners; for mark-to-base, a non-first glyph of a multiple substitution not covered as a base is skipped
    // (HarfBuzz issue 4124)
    /**
     * @param list<Glyph> $buf
     * @param ?array<int, int> $baseCov
     * @harfbuzz OT/Layout/GPOS/MarkBasePosFormat1.hh MarkBasePosFormat1_2::apply
     */
    protected function markBaseIdx(array &$buf, int $i, ?array $baseCov = null): int
    {
        $lk = ['flag' => 0x08, 'markSet' => null];
        for ($j = $i - 1; $j >= 0; $j--) {
            // @mago-expect analysis:redundant-null-coalesce
            $skip = $this->skipKind($buf[$j] ?? self::missing(), $lk, false);
            if ($skip !== 0) {
                continue;
            }
            if (
                $baseCov !== null
                && !$this->acceptBase($buf, $j)
                && !isset($baseCov[($buf[$j] ?? self::missing())['g']])
            ) {
                continue;
            }
            return $j;
        }
        return -1;
    }

    /**
     * @param list<Glyph> $buf
     * @harfbuzz OT/Layout/GPOS/MarkBasePosFormat1.hh MarkBasePosFormat1_2::accept
     */
    protected function acceptBase(array &$buf, int $j): bool
    {
        // HarfBuzz MarkBasePos accept(): only the first glyph of a multiple substitution, unless a mark is in the
        // sequence
        $b = $buf[$j] ?? self::missing();
        if (!$b['mult'] || $this->ligComp($b) === 0 || $j === 0) {
            return true;
        }
        $p = $buf[$j - 1] ?? self::missing();
        return (
            $this->cls($p) === 3
            || !$p['mult']
            || $this->ligId($b) !== $this->ligId($p)
            || $this->ligComp($b) !== ($this->ligComp($p) + 1)
        );
    }

    // Contextual / chaining contextual lookups (formats 1, 2, 3)
    /**
     * @param Lookup $lk
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-layout-gsubgpos.hh ChainContextFormat2_5::_apply
     * @harfbuzz hb-ot-layout-gsubgpos.hh ContextFormat2_5::_apply
     */
    protected function context(bool $chain, int $so, array $lk, array &$buf, int $i, bool $isGpos): ?int
    {
        $t = $isGpos ? $this->gpos : $this->gsub;
        $g = ($buf[$i] ?? self::missing())['g'];
        $rules = $this->contextRules($chain, $so, $g);
        if ($rules === null || $t === null) {
            return null;
        }
        return $this->applyRules($rules, $t, $lk, $buf, $i, $isGpos);
    }

    /**
     * @return ?list<Rule>
     * @harfbuzz hb-ot-layout-gsubgpos.hh ChainRuleSet::apply
     * @harfbuzz hb-ot-layout-gsubgpos.hh RuleSet::apply
     */
    protected function contextRules(bool $chain, int $so, int $g): ?array
    {
        $f = $this->u16($so);
        $ck = "r{$so}:" . ($f === 3 ? '' : $g);
        if (array_key_exists($ck, $this->rulesCache)) {
            return $this->rulesCache[$ck];
        }
        // each: [backtrack matchers, input matchers (after first), lookahead matchers, records offset, count]
        $rules = [];
        if ($f === 3) {
            $o = $so + 2;
            $cnt = 0;
            $bt = [];
            if ($chain) {
                $n = $this->u16($o);
                for ($k = 0; $k < $n; $k++) {
                    $bt[] = ['cov', $so + $this->u16($o + 2 + (2 * $k)), []];
                }
                $o += 2 + (2 * $n);
            }
            $n = $this->u16($o);
            if (!$chain) {
                $cnt = $this->u16($o + 2);
                $o += 4;
            } else {
                $o += 2;
            }
            $in = [];
            for ($k = 0; $k < $n; $k++) {
                $in[] = ['cov', $so + $this->u16($o + (2 * $k)), []];
            }
            $o += 2 * $n;
            $la = [];
            if ($chain) {
                $m = $this->u16($o);
                for ($k = 0; $k < $m; $k++) {
                    $la[] = ['cov', $so + $this->u16($o + 2 + (2 * $k)), []];
                }
                $o += 2 + (2 * $m);
            }
            $cnt = $chain ? $this->u16($o) : $cnt;
            $recs = $chain ? $o + 2 : $o;
            $rules[] = [
                $bt,
                array_slice($in, 1),
                $la,
                $recs,
                $cnt,
                null,
                $this->coverage(($in[0] ?? self::corrupt())[1]), // no input glyph: an invalid subtable
            ];
        } elseif ($f === 1 || $f === 2) {
            $cov = $this->coverage($so + $this->u16($so + 2));
            if (!isset($cov[$g])) {
                return $this->rulesCache[$ck] = null;
            }
            $bcd = null;
            $icd = null;
            $lcd = null;
            if ($f === 1) {
                $setIdx = $cov[$g];
                $setsOff = $so + 6;
                $cnt = $this->u16($so + 4);
            } else {
                // a null offset is an empty class definition (every glyph in class 0), as HarfBuzz's Null(ClassDef)
                $cdAt = fn(int $off): array => $off ? $this->classDef($so + $off) : [];
                $bcd = $chain ? $cdAt($this->u16($so + 4)) : null;
                $icd = $cdAt($this->u16($so + ($chain ? 6 : 4)));
                $lcd = $chain ? $cdAt($this->u16($so + 8)) : null;
                $setIdx = $icd[$g] ?? 0;
                $setsOff = $so + ($chain ? 12 : 8);
                $cnt = $this->u16($so + ($chain ? 10 : 6));
            }
            if ($setIdx >= $cnt) {
                return $this->rulesCache[$ck] = null;
            }
            $setO = $this->u16($setsOff + (2 * $setIdx));
            if (!$setO) {
                return $this->rulesCache[$ck] = null;
            }
            $set = $so + $setO;
            for ($r = 0, $nr = $this->u16($set); $r < $nr; $r++) {
                $ro = $set + $this->u16($set + 2 + (2 * $r));
                $o = $ro;
                $bt = [];
                $la = [];
                $in = [];
                $cntR = 0;
                $kind = static fn(string $which): string => $f === 1 ? 'gid' : $which;
                if ($chain) {
                    $n = $this->u16($o);
                    for ($k = 0; $k < $n; $k++) {
                        $bt[] = [$kind('bcls'), $this->u16($o + 2 + (2 * $k)), []];
                    }
                    $o += 2 + (2 * $n);
                }
                $n = $this->u16($o);
                if (!$chain) {
                    $cntR = $this->u16($o + 2);
                    $o += 4;
                } else {
                    $o += 2;
                }
                for ($k = 1; $k < $n; $k++) {
                    $in[] = [$kind('icls'), $this->u16($o), []];
                    $o += 2;
                }
                if ($chain) {
                    $m = $this->u16($o);
                    for ($k = 0; $k < $m; $k++) {
                        $la[] = [$kind('lcls'), $this->u16($o + 2 + (2 * $k)), []];
                    }
                    $o += 2 + (2 * $m);
                    $cntR = $this->u16($o);
                    $o += 2;
                }
                $rules[] = [$bt, $in, $la, $o, $cntR, $f === 2 ? [$bcd, $icd, $lcd] : null];
            }
        } else {
            return $this->rulesCache[$ck] = null;
        }
        // pre-resolve coverage matchers to maps
        foreach ($rules as &$rule) {
            $rule[0] = $this->resolveMatchers($rule[0]);
            $rule[1] = $this->resolveMatchers($rule[1]);
            $rule[2] = $this->resolveMatchers($rule[2]);
        }
        unset($rule);
        return $this->rulesCache[$ck] = $rules;
    }

    /**
     * Coverage matchers resolved to glyph sets ('cov' => 'set')
     *
     * @param list<Matcher> $ms
     * @return list<Matcher>
     * @harfbuzz -
     */
    protected function resolveMatchers(array $ms): array
    {
        $r = [];
        foreach ($ms as $m) {
            $r[] = $m[0] === 'cov' ? ['set', $m[1], $this->coverage($m[1])] : $m;
        }
        return $r;
    }

    /**
     * Whether glyph $gid passes a context rule's test; $cds: the rule's class definitions (format 2)
     *
     * @param Matcher $m
     * @param ?array{0: ?array<int, int>, 1: ?array<int, int>, 2: ?array<int, int>} $cds
     * @harfbuzz hb-ot-layout-gsubgpos.hh match_class
     * @harfbuzz hb-ot-layout-gsubgpos.hh match_coverage
     * @harfbuzz hb-ot-layout-gsubgpos.hh match_glyph
     */
    protected function matches(array $m, int $gid, ?array $cds): bool
    {
        return match ($m[0]) {
            'set' => isset($m[2][$gid]),
            'cov' => isset($this->coverage($m[1])[$gid]),
            'gid' => $gid === $m[1],
            'bcls' => ($cds[0][$gid] ?? 0) === $m[1],
            'icls' => ($cds[1][$gid] ?? 0) === $m[1],
            'lcls' => ($cds[2][$gid] ?? 0) === $m[1],
            default => self::missing(),
        };
    }

    /**
     * @param list<Rule> $rules
     * @param Layout $t
     * @param Lookup $lk
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-layout-gsubgpos.hh chain_context_apply_lookup
     * @harfbuzz hb-ot-layout-gsubgpos.hh apply_lookup
     */
    protected function applyRules(array $rules, array $t, array $lk, array &$buf, int $i, bool $isGpos): ?int
    {
        foreach ($rules as $rule) {
            [$bt, $in, $la, $recs, $cnt] = $rule;
            $cds = $rule[5] ?? null;
            if (isset($rule[6]) && !isset($rule[6][($buf[$i] ?? self::missing())['g']])) {
                // format 3: first input glyph
                continue;
            }
            $pos = [$i];
            $j = $i;
            $ok = true;
            $ligbase = 0; // the input as HarfBuzz match_input, with its ligature-component conditions
            foreach ($in as $m) {
                $j = $this->nextIdx($buf, $j, $lk, fn(int $gg): bool => $this->matches($m, $gg, $cds));
                if ($j < 0 || !$this->ligCompatible($buf, $i, $j, $lk, $ligbase)) {
                    $ok = false;
                    break;
                }
                $pos[] = $j;
            }
            if (!$ok) {
                continue;
            }
            $j = $i;
            foreach ($bt as $m) {
                $j = $this->prevIdx($buf, $j, $lk, fn(int $gg): bool => $this->matches($m, $gg, $cds), true);
                if ($j < 0) {
                    $ok = false;
                    break;
                }
            }
            if (!$ok) {
                continue;
            }
            $j = end($pos);
            foreach ($la as $m) {
                $j = $this->nextIdx($buf, $j, $lk, fn(int $gg): bool => $this->matches($m, $gg, $cds), true);
                if ($j < 0) {
                    $ok = false;
                    break;
                }
            }
            if (!$ok) {
                continue;
            }
            // apply nested lookups
            // HarfBuzz apply_lookup: when a nested lookup changes the glyph count, glyphs it added become new match
            // positions right after the current one (so later records may address them), removed ones drop the
            // positions after it
            $before = count($buf);
            $endX = ($pos[count($pos) - 1] ?? self::missing()) + 1;
            $count = count($pos);
            for ($k = 0; $k < $cnt; $k++) {
                $seqIdx = $this->u16($recs + (4 * $k));
                $nested = $this->u16($recs + (4 * $k) + 2);
                if ($seqIdx >= $count || ($pos[$seqIdx] ?? self::missing()) >= count($buf)) {
                    continue;
                }
                $nlk = $this->lookup($t, $nested);
                $p = $pos[$seqIdx] ?? self::missing();
                // like HarfBuzz 12 (hb_ot_apply_context_t::recurse): beyond 64 levels or the operation limit the buffer
                // fails: the pass being applied is undone and no further lookup is applied
                if ($this->depth >= 64 || --$this->opsLeft < 0) {
                    $this->bufferFailed = true;
                    break;
                }
                $this->depth++;
                foreach ($nlk['subs'] as [$ty, $o2]) {
                    $r = $isGpos ? $this->gposSub($ty, $o2, $nlk, $buf, $p) : $this->gsubSub($ty, $o2, $nlk, $buf, $p);
                    if ($r !== null) {
                        break;
                    }
                }
                $this->depth--;
                $delta = count($buf) - $before;
                $before = count($buf);
                if (!$delta) {
                    continue;
                }
                $endX += $delta;
                if ($endX < $pos[$seqIdx]) {
                    $delta += $pos[$seqIdx] - $endX;
                    $endX = $pos[$seqIdx];
                }
                $next = $seqIdx + 1;
                if ($delta > 0) {
                    if (($delta + $count) > 64) {
                        break;
                    }
                } else {
                    $delta = max($delta, $next - $count);
                    $next -= $delta;
                }
                $tail = array_slice($pos, $next, $count - $next);
                foreach ($tail as $q => $v) {
                    $pos[$next + $delta + $q] = $v;
                }
                $next += $delta;
                $count += $delta;
                for ($q = $seqIdx + 1; $q < $next; $q++) {
                    $pos[$q] = ($pos[$q - 1] ?? self::missing()) + 1;
                }
                for (; $next < $count && isset($pos[$next]); $next++) {
                    $pos[$next] += $delta;
                }
                ksort($pos);
                $pos = array_slice($pos, 0, $count);
            }
            return max(1, $endX - $i); // continue after the matched range, including glyphs added by nested lookups
        }
        return null;
    }

    /**
     * Does the pattern match the whole subject? Long subjects exhaust PCRE's JIT stack; they are matched again without
     * the JIT (a pattern with other delimiters is compiled anew) and a recursion limit to fit
     *
     * @harfbuzz -
     */
    protected static function wholeMatch(string $p, string $subject): bool
    {
        $r = preg_match('/^(?:' . $p . ')$/', $subject);
        if ($r !== false) {
            return $r === 1;
        }
        $jit = ini_get('pcre.jit');
        $rec = ini_get('pcre.recursion_limit');
        // the PCRE settings are changed for this match only (no other way to match without the JIT)
        // @mago-expect lint:no-ini-set
        ini_set('pcre.jit', '0');
        // @mago-expect lint:no-ini-set
        ini_set('pcre.recursion_limit', (string) max((int) $rec, 64 * strlen($subject)));
        try {
            $r = preg_match('~^(?:' . $p . ')$~', $subject);
        } finally {
            // @mago-expect lint:no-ini-set
            ini_set('pcre.jit', (string) $jit);
            // @mago-expect lint:no-ini-set
            ini_set('pcre.recursion_limit', (string) $rec);
        }
        if ($r === false) {
            throw new \RuntimeException('syllable too long to match: ' . preg_last_error_msg());
        }
        return $r === 1;
    }
}
