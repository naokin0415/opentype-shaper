<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/*
 * Parts of this file port the behavior of HarfBuzz (https://github.com/harfbuzz/harfbuzz), MIT ("Old MIT") license,
 * Copyright (c) the HarfBuzz authors. See LICENSE-HARFBUZZ.
 */
/**
 * The layout tables' structure, for OtShaper: GSUB and GPOS scripts, language systems, features and lookups, Coverage
 * and ClassDef tables, the language tags of a BCP 47 tag. A part of OtShaper, in a file of its own for reading.
 *
 * @phpstan-import-type Layout from OtShaper
 * @phpstan-import-type Lookup from OtShaper
 *
 * @internal
 * @phpstan-require-extends OtShaper
 */
trait OtShaperLayoutTables
{
    // Coverage table: gid => coverage index
    /**
     * @return array<int, int> glyph => coverage index
     *
     * @harfbuzz OT/Layout/Common/Coverage.hh Coverage::get_coverage
     */
    protected function coverage(int $o): array
    {
        if (isset($this->coverageCache[$o])) {
            return $this->coverageCache[$o];
        }
        $r = [];
        $f = $this->u16($o);
        $n = $this->u16($o + 2);
        if ($f === 1) {
            $a = [];
            for ($i = 0; $i < $n; $i++) {
                $a[] = $this->u16($o + 4 + (2 * $i));
            }
            foreach (array_unique($a) as $gid) {
                $k = self::bsearch($n, static fn(int $m): int => $gid <=> ($a[$m] ?? 0));
                if ($k !== null) {
                    $r[$gid] = $k;
                }
            }
        } else {
            $rg = [];
            for ($i = 0; $i < $n; $i++) {
                $rg[] = [$this->u16($o + 4 + (6 * $i)), $this->u16($o + 6 + (6 * $i)), $this->u16($o + 8 + (6 * $i))];
            }
            // as HarfBuzz: a range ending before it starts covers nothing, glyph ids beyond the font's never occur; the
            // expansion stays bounded (the lookup below is HarfBuzz's binary search, overlapping ranges included)
            $span = 0;
            foreach ($rg as [$st, $en]) {
                $en = min($en, $this->numGlyphs - 1);
                if ($en >= $st) {
                    $span += $en - $st + 1;
                }
            }
            if ($span > ((2 * $this->numGlyphs) + 256)) {
                self::corrupt();
            }
            foreach ($rg as [$st, $en]) {
                for ($gid = $st, $en = min($en, $this->numGlyphs - 1); $gid <= $en; $gid++) {
                    if (isset($r[$gid])) {
                        continue;
                    }
                    $k = self::bsearch($n, static fn(int $m): int => self::compareRange($gid, $rg[$m] ?? [0, -1, 0]));
                    if ($k !== null && isset($rg[$k])) {
                        $r[$gid] = $rg[$k][2] + $gid - $rg[$k][0];
                    }
                }
            }
        }
        return $this->coverageCache[$o] = $r;
    }

    /**
     * -1, 0 or 1: $gid before, in or after the range [first, last, ...]
     *
     * @param array{0: int, 1: int, 2: int} $range
     * @harfbuzz -
     */
    protected static function compareRange(int $gid, array $range): int
    {
        if ($gid < $range[0]) {
            return -1;
        }
        return $gid > $range[1] ? 1 : 0;
    }

    /**
     * Record with this tag in a list of (tag, offset16) records, by binary search as HarfBuzz (RecordArrayOf::bfind):
     * in a list that is not sorted, HarfBuzz may not find a tag, and neither does this. Returns the record's offset or
     * null.
     * @harfbuzz hb-open-type.hh SortedArrayOf::bfind
     */
    protected function tagRecord(int $start, int $count, string $tag): ?int
    {
        $i = self::bsearch($count, fn(int $k): int => strcmp($tag, substr($this->d, $start + (6 * $k), 4)));
        return $i === null ? null : $start + (6 * $i);
    }

    /**
     * Script table offset for a script tag (ScriptList::find_index), or null
     *
     * @param ?Layout $t
     *
     * @harfbuzz hb-ot-layout.cc hb_ot_layout_table_find_script
     */
    protected function scriptOffset(?array $t, string $tag): ?int
    {
        if ($t === null) {
            return null;
        }
        $r = $this->tagRecord($t['sl'] + 2, $this->u16($t['sl']), str_pad($tag, 4));
        return $r === null ? null : $t['sl'] + $this->u16($r + 4);
    }

    /**
     * Binary search as in HarfBuzz (hb_bsearch): which of several equal entries is found depends on the probe order
     *
     * @param \Closure(int): int $cmp
     * @harfbuzz hb-algs.hh hb_bsearch_impl
     */
    protected static function bsearch(int $len, \Closure $cmp): ?int
    {
        $min = 0;
        $max = $len - 1;
        while ($min <= $max) {
            $mid = intdiv($min + $max, 2);
            $c = $cmp($mid);
            if ($c < 0) {
                $max = $mid - 1;
            } elseif ($c > 0) {
                $min = $mid + 1;
            } else {
                return $mid;
            }
        }
        return null;
    }

    /**
     * Class definition table: gid => class (missing = 0)
     *
     * @return array<int, int>
     * @harfbuzz hb-ot-layout-common.hh ClassDef::get_class
     */
    protected function classDef(int $o): array
    {
        if (isset($this->classCache[$o])) {
            return $this->classCache[$o];
        }
        $r = [];
        $f = $this->u16($o);
        if ($f === 1) {
            $s = $this->u16($o + 2);
            $n = $this->u16($o + 4);
            for ($i = 0; $i < $n; $i++) {
                $r[$s + $i] = $this->u16($o + 6 + (2 * $i));
            }
        } else {
            $n = $this->u16($o + 2);
            $span = 0;
            for ($i = 0; $i < $n; $i++) {
                $s = $this->u16($o + 4 + (6 * $i));
                $e = $this->u16($o + 6 + (6 * $i));
                $c = $this->u16($o + 8 + (6 * $i));
                // as HarfBuzz: a range ending before it starts is empty, glyph ids beyond the font's never occur; the
                // expansion stays bounded
                if ($e >= $this->numGlyphs) {
                    $e = $this->numGlyphs - 1;
                }
                if ($e < $s || $c === 0) {
                    continue;
                }
                if (($span += $e - $s + 1) > ((2 * $this->numGlyphs) + 256)) {
                    self::corrupt();
                }
                for ($gid = $s; $gid <= $e; $gid++) {
                    $r[$gid] = $c;
                }
            }
        }
        return $this->classCache[$o] = $r;
    }

    /**
     * GSUB or GPOS: its lists, and the features shaping uses
     *
     * @param list<string> $features
     *
     * @return Layout
     * @harfbuzz -
     */
    protected function readLayout(string $tag, array $features): array
    {
        $b = $this->t($tag);
        $sl = $b + $this->u16($b + 4);
        $fl = $b + $this->u16($b + 6);
        $ll = $b + $this->u16($b + 8);
        $scripts = [];
        for ($i = 0, $n = $this->u16($sl); $i < $n; $i++) {
            $scripts[substr($this->d, $sl + 2 + (6 * $i), 4)] = $sl + $this->u16($sl + 6 + (6 * $i));
        }
        return [
            'base' => $b,
            'll' => $ll,
            'scriptOffsets' => $scripts,
            'features' => $features,
            'tags' => array_keys($scripts),
            'isGpos' => $tag === 'GPOS',
            'sl' => $sl,
            'fl' => $fl,
        ];
    }

    /**
     * Lookups of the given features for the first of these scripts that the table has, in the language of the text
     *
     * @param ?Layout $t
     * @param list<string> $scriptTags
     *
     * @return list<int>
     * @harfbuzz -
     */
    protected function scriptLookups(?array $t, array $scriptTags): array
    {
        if ($t === null) {
            return [];
        }
        $key = ($t['isGpos'] ? 'P' : 'S') . implode(',', $scriptTags);
        if (isset($this->layoutCache[$key])) {
            return $this->layoutCache[$key];
        }
        $fl = $t['fl'];
        $features = $t['features'];
        $r = [];
        foreach ($scriptTags as $st) {
            $so = $this->scriptOffset($t, $st);
            if ($so === null) {
                continue;
            }
            $ls = $this->langSysOffset($so);
            if ($ls === null) {
                continue;
            }
            $req = $this->u16($ls + 2);
            $fi = [];
            if ($req !== 0xFFFF) {
                $fi[] = $req;
            }
            for ($i = 0, $n = $this->u16($ls + 4); $i < $n; $i++) {
                $fi[] = $this->u16($ls + 6 + (2 * $i));
            }
            $set = [];
            foreach ($fi as $f) {
                $ftag = substr($this->d, $fl + 2 + (6 * $f), 4);
                if (!in_array($ftag, $features, true) && $f !== $req) {
                    // the required feature always applies
                    continue;
                }
                $fo = $fl + $this->u16($fl + 6 + (6 * $f));
                for ($j = 0, $m = $this->u16($fo + 2); $j < $m; $j++) {
                    $set[$this->u16($fo + 4 + (2 * $j))] = true;
                }
            }
            ksort($set);
            $r = array_keys($set);
            break;
        }
        return $this->layoutCache[$key] = $r;
    }

    /**
     * @param Layout $t
     *
     * @return Lookup
     * @harfbuzz -
     */
    protected function lookup(array $t, int|string $idx): array
    {
        $key = ($t['isGpos'] ? 'P' : 'S') . (string) $idx;
        if (isset($this->lookupCache[$key])) {
            return $this->lookupCache[$key];
        }
        $idx = (int) $idx;
        $lo = $t['ll'] + $this->u16($t['ll'] + 2 + (2 * $idx));
        $type = $this->u16($lo);
        $flag = $this->u16($lo + 2);
        $n = $this->u16($lo + 4);
        $subs = [];
        for ($i = 0; $i < $n; $i++) {
            $so = $lo + $this->u16($lo + 6 + (2 * $i));
            $ty = $type;
            if ($t['isGpos'] && $type === 9 || !$t['isGpos'] && $type === 7) {
                $ty = $this->u16($so + 2);
                $so += $this->u32($so + 4);
            }
            // subtables of unknown types are ignored, as in HarfBuzz (GSUB 1-6 and 8, GPOS 1-8 after extensions)
            if ($ty < 1 || ($t['isGpos'] ? $ty > 8 : $ty > 8 || $ty === 7)) {
                continue;
            }
            $subs[] = [$ty, $so];
        }
        $markSet = ($flag & 0x10) !== 0 ? $this->u16($lo + 6 + (2 * $n)) : null;
        $first = [];
        foreach ($subs as [$ty, $so]) {
            $first += $this->firstCoverage($ty, $so, $t['isGpos']);
        }
        // reverse chaining single substitution: applied from the end
        $reverse = !$t['isGpos'] && ($subs[0][0] ?? 0) === 8;
        return $this->lookupCache[$key] = [
            'flag' => $flag,
            'markSet' => $markSet,
            'subs' => $subs,
            'first' => $first,
            'reverse' => $reverse,
        ];
    }

    /**
     * Glyphs that can start a match of this subtable (for a quick check)
     *
     * @return array<int, int>
     * @harfbuzz -
     */
    protected function firstCoverage(int $ty, int $so, bool $isGpos): array
    {
        $ctx = $isGpos ? [7, 8] : [5, 6];
        if (in_array($ty, $ctx, true) && $this->u16($so) === 3) {
            $chain = $ty === $ctx[1];
            $o = $so + 2;
            if ($chain) {
                $o += 2 + (2 * $this->u16($o));
            }
            $n = $this->u16($o);
            $o += $chain ? 2 : 4;
            return $n !== 0 ? $this->coverage($so + $this->u16($o)) : [];
        }
        return $this->coverage($so + $this->u16($so + 2));
    }

    /** HarfBuzz hb_ot_layout_table_select_script: the script's tags in order, then DFLT, dflt, latn (each table on its
     * own)
     * @param ?Layout $t
     * @param list<string> $tags
     * @return array<string, list<int>>
     * @harfbuzz hb-ot-layout.cc hb_ot_layout_table_select_script
     */
    protected function pickScriptFeatures(?array $t, array $tags): array
    {
        if (!$t) {
            return [];
        }
        // the first script the table has, even one without features (an empty DFLT is chosen, as HarfBuzz does)
        foreach (array_merge($tags, ['DFLT', 'dflt', 'latn']) as $st) {
            if ($this->scriptOffset($t, str_pad($st, 4)) !== null) {
                return $this->featureLookups($t, str_pad($st, 4));
            }
        }
        return [];
    }

    /**
     * Language of the text (BCP 47, e.g. 'mr'): its OpenType language system tags, in HarfBuzz's order
     * (hb_ot_tags_from_language; data/LanguageTags.php). Other tags than before reset the cached feature lookups.
     * @harfbuzz hb-ot-tag.cc hb_ot_tags_from_language
     */
    public function setLanguage(?string $bcp47): void
    {
        $tags = self::languageTags($bcp47);
        if ($tags !== $this->langTags) {
            $this->langTags = $tags;
            $this->scr = null;
            $this->layoutCache = [];
        }
    }

    /**
     * The OpenType language system tags of a BCP 47 language tag, as HarfBuzz hb_ot_tags_from_language: first the tags
     * matched on several subtags (hb_ot_tags_from_complex_language, e.g. zh-Hant-HK and zh-HK -> ZHH, zh-TW -> ZHT,
     * zh-MO -> ZHTM ZHH), then the extended language subtag if there is one (zh-yue -> yue), then the first subtag; a
     * 3-letter subtag not in the table becomes a tag itself.
     *
     * @return list<string>
     * @harfbuzz hb-ot-tag.cc hb_ot_tags_from_language
     */
    public static function languageTags(?string $bcp47): array
    {
        /** @var ?array<string, list<string>> $table */
        static $table = null;
        /** @var ?list<array{0: list<array{0: string, 1: int|string, 2?: string}>, 1: list<string>}> $complex */
        static $complex = null;
        $lang = strtolower(str_replace('_', '-', trim((string) $bcp47)));
        if ($lang === '') {
            return [];
        }
        if ($table === null || $complex === null) {
            /** @var array<string, list<string>> $d */
            $d = require dirname(__DIR__, 2) . '/data/LanguageTags.php';
            /** @var list<array{0: list<array{0: string, 1: int|string, 2?: string}>, 1: list<string>}> $c */
            $c = require dirname(__DIR__, 2) . '/data/LanguageTagsComplex.php';
            [$table, $complex] = [$d, $c];
        }
        // subtag_matches: the subtag (with its '-') occurs, followed by the end or a character that is not alphanumeric
        $subtag = static function (string $in, string $sub): bool {
            $at = strpos($in, $sub);
            while ($at !== false) {
                $next = $in[$at + strlen($sub)] ?? '';
                if ($next === '' || !ctype_alnum($next)) {
                    return true;
                }
                $at = strpos($in, $sub, $at + strlen($sub));
            }
            return false;
        };
        $dash = strpos($lang, '-');
        $p = $dash === false ? null : substr($lang, $dash);
        $pRules = strlen($lang) >= 7 && $p !== null && strlen($p) >= 5;
        foreach ($complex as [$conditions, $tags]) {
            foreach ($conditions as $c) {
                $ok = match ($c[0]) {
                    'p' => $pRules && $subtag($p, (string) $c[1]),
                    'first' => $lang[0] === $c[1],
                    'lang' => str_starts_with(substr($lang, (int) $c[1]), $c[2] ?? '')
                        && in_array(substr($lang, (int) $c[1] + strlen($c[2] ?? ''), 1), ['', '-'], true),
                    'ncmp' => substr($lang, (int) $c[1], strlen($c[2] ?? '')) === ($c[2] ?? ''),
                    'cmp' => substr($lang, (int) $c[1]) === ($c[2] ?? ''),
                    'sub' => $subtag($lang, (string) $c[1]),
                    default => false,
                };
                if (!$ok) {
                    continue 2;
                }
            }
            return $tags;
        }
        $first = $dash === false ? $lang : substr($lang, 0, $dash);
        if ($dash !== false && strlen($lang) >= 6) {
            $rest = substr($lang, $dash + 1);
            $extEnd = strpos($rest, '-');
            $ext = $extEnd === false ? $rest : substr($rest, 0, $extEnd);
            if (strlen($ext) === 3 && ctype_alpha($ext[0])) {
                $first = $ext; // an extended language subtag (zh-yue)
            }
        }
        return $table[$first] ?? (strlen($first) === 3 ? [strtoupper($first) . ' '] : []);
    }

    /**
     * Does the font have a GSUB language system for one of these OpenType language tags in this script (e.g. the
     * localized forms, locl, of Han characters in Noto Sans CJK: script 'hani', languages JAN, KOR, ZHS, ZHT, ZHH)?
     *
     * @param list<string> $languageTags
     * @harfbuzz hb-ot-layout.cc hb_ot_layout_script_select_language
     */
    public function hasLanguageSystem(string $scriptTag, array $languageTags): bool
    {
        $so = $this->scriptOffset($this->gsub, $scriptTag);
        if ($so === null) {
            return false;
        }
        foreach ($languageTags as $tag) {
            if ($this->tagRecord($so + 4, $this->u16($so + 2), str_pad($tag, 4)) !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * HarfBuzz hb_ot_layout_script_select_language: the first of the text's language tags, else 'dflt', else the
     * default
     *
     * @harfbuzz hb-ot-layout.cc hb_ot_layout_script_select_language
     */
    protected function langSysOffset(int $so): ?int
    {
        $n = $this->u16($so + 2);
        foreach (array_merge($this->langTags, ['dflt']) as $want) {
            if (($r = $this->tagRecord($so + 4, $n, $want)) !== null) {
                return $so + $this->u16($r + 4);
            }
        }
        $dl = $this->u16($so);
        return $dl ? $so + $dl : null;
    }

    /**
     * Lookups of each feature for a script's default language system: tag => [lookup indexes]
     *
     * @param ?Layout $t
     * @return array<string, list<int>>
     * @harfbuzz hb-ot-map.cc hb_ot_map_builder_t::compile
     */
    protected function featureLookups(?array $t, string $script): array
    {
        if (!$t) {
            // the font has no GSUB or GPOS table
            return [];
        }
        $fl = $t['fl'];
        $so = $this->scriptOffset($t, $script);
        if ($so === null || ($ls = $this->langSysOffset($so)) === null) {
            return [];
        }
        $fi = [];
        $req = $this->u16($ls + 2);
        if ($req !== 0xFFFF) {
            $fi[] = $req;
        }
        for ($i = 0, $n = $this->u16($ls + 4); $i < $n; $i++) {
            $fi[] = $this->u16($ls + 6 + (2 * $i));
        }
        $r = [];
        foreach ($fi as $f) {
            $tag = substr($this->d, $fl + 2 + (6 * $f), 4);
            $fo = $fl + $this->u16($fl + 6 + (6 * $f));
            for ($j = 0, $m = $this->u16($fo + 2); $j < $m; $j++) {
                $r[$tag][] = $this->u16($fo + 4 + (2 * $j));
            }
            // the required feature applies to every glyph; with a tag no shaper asks for, in the first stage (HarfBuzz
            // stage 0)
            if ($f === $req && !in_array($tag, self::REQUESTED_TAGS, true)) {
                for ($j = 0, $m = $this->u16($fo + 2); $j < $m; $j++) {
                    $r['*req'][] = $this->u16($fo + 4 + (2 * $j));
                }
            }
        }
        return $r;
    }
}
