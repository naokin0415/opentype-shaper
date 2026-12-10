<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/*
 * Parts of this file port the behavior of HarfBuzz (https://github.com/harfbuzz/harfbuzz), MIT ("Old MIT") license,
 * Copyright (c) the HarfBuzz authors. See LICENSE-HARFBUZZ.
 */
/**
 * IndicShaper - pure-PHP shaping of the Indic scripts: Devanagari, Bengali, Gurmukhi, Gujarati, Oriya, Tamil,
 * Telugu, Kannada, Malayalam. Behavior follows HarfBuzz 12.3.2's Indic shaper (MIT license); the category and position
 * table (data/IndicData.php) is taken from HarfBuzz.
 *
 * @internal
 *
 * @phpstan-import-type Glyph from OtShaper
 * @phpstan-import-type Layout from OtShaper
 * @phpstan-import-type Lookup from OtShaper
 * @phpstan-import-type LookupFlags from OtShaper
 * @phpstan-import-type ShapeResult from OtShaper
 * @phpstan-type IndicData array{cat: array<int, string>, pos: array<int, int>, dec: array<int, list<int>>, comp: array<string, int>, ccc: array<int, int>, gc: array<int, string>}
 *     data/IndicData.php: shaping category, position, decompositions, compositions, combining classes, general
 *     categories
 */
abstract class IndicShaper extends OtShaper
{
    const
        P_START = 0,
        P_RA_REPH = 1,
        P_PRE_M = 2,
        P_PRE_C = 3,
        P_BASE_C = 4,
        P_AFTER_MAIN = 5,
        P_ABOVE_C = 6,
        P_BEFORE_SUB = 7,
        P_BELOW_C = 8,
        P_AFTER_SUB = 9,
        P_BEFORE_POST = 10,
        P_POST_C = 11,
        P_AFTER_POST = 12,
        P_SMVD = 14,
        P_END = 15
    ;

    // script => [OpenType tags (new, old), virama, reph position, reph mode, blwf mode]
    const SCRIPTS = [
        'deva' => [['dev2', 'deva'], 0x094D, 'before_post', 'implicit', 'pre_and_post'],
        'beng' => [['bng2', 'beng'], 0x09CD, 'after_sub', 'implicit', 'pre_and_post'],
        'guru' => [['gur2', 'guru'], 0x0A4D, 'before_sub', 'implicit', 'pre_and_post'],
        'gujr' => [['gjr2', 'gujr'], 0x0ACD, 'before_post', 'implicit', 'pre_and_post'],
        'orya' => [['ory2', 'orya'], 0x0B4D, 'after_main', 'implicit', 'pre_and_post'],
        'taml' => [['tml2', 'taml'], 0x0BCD, 'after_post', 'implicit', 'pre_and_post'],
        'telu' => [['tel2', 'telu'], 0x0C4D, 'after_post', 'explicit', 'post_only'],
        'knda' => [['knd2', 'knda'], 0x0CCD, 'after_post', 'implicit', 'post_only'],
        'mlym' => [['mlm2', 'mlym'], 0x0D4D, 'after_main', 'log_repha', 'pre_and_post'],
    ];
    const BASIC = ['nukt', 'akhn', 'rphf', 'rkrf', 'pref', 'blwf', 'abvf', 'half', 'pstf', 'vatu', 'cjct'];
    // 'liga' is disabled for the Indic scripts (HarfBuzz override_features_indic)
    const GLOBAL = [
        'nukt',
        'akhn',
        'rkrf',
        'vatu',
        'cjct',
        'pres',
        'abvs',
        'blws',
        'psts',
        'haln',
        'calt',
        'clig',
        'rclt',
        'rlig',
    ];
    const FINAL = ['init', 'pres', 'abvs', 'blws', 'psts', 'haln', 'calt', 'clig', 'rclt', 'rlig'];
    const GPOS = ['dist', 'abvm', 'blwm', 'kern', 'mark', 'mkmk', 'curs'];

    /** @var ?IndicData */
    protected static ?array $data = null;
    /** @var array<string, list<int>> GSUB lookups by feature */
    protected array $fsub = [];
    /** @var array<string, list<int>> GPOS lookups by feature */
    protected array $fpos = [];
    /** @var array{0: list{string, string}, 1: int, 2: string, 3: string, 4: string} the script's row of SCRIPTS */
    protected array $cfg = self::SCRIPTS['deva'];
    /** @var array<int, int> consonant glyph => position */
    private array $consPos = [];
    private int $virama = 0;
    protected bool $oldSpec = false;
    // script of the vowel constraints when it differs from the shaper's tag (Indic3 fonts: dev3 uses deva's)
    protected ?string $vcKey = null;

    /**
     * @harfbuzz -
     */
    public function __construct(string $path)
    {
        parent::__construct($path);
        if (self::$data === null) {
            /** @var IndicData $d */
            $d = require dirname(__DIR__, 2) . '/data/IndicData.php';
            self::$data = $d;
        }
    }

    /**
     * @harfbuzz hb-ot-shaper-indic.cc data_create_indic
     */
    private function setupScript(string $scr): void
    {
        if ($this->scr === $scr) {
            return;
        }
        $this->scr = $scr;
        $cfg = self::SCRIPTS[$scr] ?? self::missing();
        $this->cfg = $cfg;
        $this->consPos = [];
        [$new, $old] = $cfg[0];
        // new-style tag (dev2, ...) if the font has it, otherwise the old one: HarfBuzz then uses the old-spec rules.
        // HarfBuzz: old spec unless the script chosen in GSUB (the first present of the new tag, the old one, DFLT,
        // dflt, latn) ends with '2' -- so a font without the script's tags, or without GSUB, is shaped with the
        // old-spec rules
        $chosen = null;
        $gsub = $this->gsub;
        if ($gsub !== null) {
            foreach ([$new, $old, 'DFLT', 'dflt', 'latn'] as $st) {
                if ($this->scriptOffset($gsub, $st) !== null) {
                    $chosen = $st;
                    break;
                }
            }
        }
        $this->oldSpec = $chosen === null || $chosen[3] !== '2';
        // a font without the script's tags: its default script (DFLT, dflt, latn), as HarfBuzz
        // hb_ot_layout_table_select_script
        $this->fsub = $this->pickScriptFeatures($this->gsub, [$new, $old]); // HarfBuzz: the first script the table has
        $this->fpos = $this->pickScriptFeatures($this->gpos, [$new, $old]);
        $this->zeroContext = !$this->oldSpec && $scr !== 'mlym';
        $this->virama = $this->cmap[$cfg[1]] ?? 0;
    }

    /**
     * @harfbuzz -
     */
    public static function scriptOfText(string $text): ?string
    {
        $u = self::firstScriptedChar($text); // as HarfBuzz: the script of the first character with one
        if ($u === null) {
            return null;
        }
        $k = self::scriptKeyOf($u);
        return $k !== null && isset(self::SCRIPTS[$k]) ? $k : null;
    }

    /**
     * @harfbuzz hb-ot-shaper-indic.cc set_indic_properties
     */
    private static function cat(int $u): string
    {
        return self::$data['cat'][$u] ?? 'X';
    }

    /**
     * @harfbuzz hb-ot-shaper-indic.cc is_consonant
     */
    private static function isCons(string $c): bool
    {
        return str_contains('CsRcVPD', $c);
    }

    // General categories: the script data's table for these scripts, otherwise the bundled Unicode 17.0 data (Unicode
    // class)

    /**
     * @harfbuzz -
     */
    protected static function isMarkGc(int $u): bool
    {
        static $c = [];
        return $c[$u] ??= isset(self::$data['gc'][$u])
            ? self::$data['gc'][$u][0] === 'M'
            : \OpenTypeShaper\Unicode::isMark($u);
    }

    // HarfBuzz: previous char's general category in FORMAT..NON_SPACING_MARK (format, unassigned, private use,
    // surrogate, letters, marks)
    /**
     * @harfbuzz -
     */
    private static function blocksInit(int $u): bool
    {
        static $c = [];
        return $c[$u] ??= isset(self::$data['gc'][$u])
            ? in_array(self::$data['gc'][$u][0], ['L', 'M'], true)
            || in_array(self::$data['gc'][$u], ['Cf', 'Cn', 'Co'], true)
            : ($g = \OpenTypeShaper\Unicode::gc($u))
            && (in_array($g[0], ['L', 'M'], true) || in_array($g, ['Cf', 'Cn', 'Co'], true));
    }

    /**
     * @harfbuzz hb-ot-shaper-indic.cc consonant_position_from_face
     */
    private function consonantPosition(int $g): int
    {
        if (isset($this->consPos[$g])) {
            return $this->consPos[$g];
        }
        $v = $this->virama;
        $p = self::P_BASE_C;
        if ($v) {
            $w = fn(string $f): bool => (
                $this->wouldSubstitute($this->fsub, $f, [$v, $g]) || $this->wouldSubstitute($this->fsub, $f, [$g, $v])
            );
            if ($w('blwf') || $w('vatu')) {
                $p = self::P_BELOW_C;
            } elseif ($w('pstf') || $w('pref')) {
                $p = self::P_POST_C;
            }
        }
        return $this->consPos[$g] = $p;
    }

    // ---------------------------------------------------------------- normalization ("composed diacritics", Indic)
    /**
     * @param array<int, list<int>> $extraDecomp
     * @return list<Glyph>
     * @harfbuzz hb-ot-shape-normalize.cc _hb_ot_shape_normalize
     * @harfbuzz hb-ot-shaper-indic.cc decompose_indic
     * @harfbuzz hb-ot-shaper-indic.cc compose_indic
     * @harfbuzz hb-ot-shaper-vowel-constraints.cc _hb_preprocess_text_vowel_constraints
     */
    protected function normalize(string $text, array $extraDecomp = [], bool $use = false): array
    {
        $D = self::$data ?? self::missing();
        $buf = [];
        // clusters: one per grapheme (HarfBuzz hb_form_clusters)
        $raw = [];
        foreach (\OpenTypeShaper\Unicode::codepoints($text) as [$u, $byte]) {
            $raw[] = self::rec($u, $byte);
        }
        $this->formClusters($raw, self::isMarkGc(...));
        // prohibited vowel sequences: insert a dotted circle (HarfBuzz vowel constraints)
        /** @var ?array<string, array<int, array<int, true|list<int>>>> $vc */
        static $vc = null;
        if ($vc === null) {
            /** @var array<string, array<int, array<int, true|list<int>>>> $d */
            $d = require dirname(__DIR__, 2) . '/data/VowelConstraints.php';
            $vc = $d;
        }
        $rules = $vc[$this->vcKey ?? $this->scr ?? ''] ?? [];
        $tmp = [];
        for ($i = 0, $n = count($raw); $i < $n; $i++) {
            $tmp[] = self::at($raw, $i);
            $r = ($i + 1) < $n ? $rules[self::at($raw, $i)['u']][self::at($raw, $i + 1)['u']] ?? null : null;
            if ($r === null) {
                continue;
            }
            if (is_array($r)) { // a prohibited sequence of three
                if (!(($i + 2) < $n && self::at($raw, $i + 2)['u'] === ($r[0] ?? null))) {
                    continue;
                }
                $tmp[] = self::at($raw, ++$i);
            }
            // HarfBuzz _output_with_dotted_circle: the dotted circle, then the next character, which is not checked
            // itself (hb_buffer_t::output_glyph: the circle keeps the Unicode properties of the character it precedes,
            // 'u0': a nonspacing matra makes it a mark for fonts without GDEF glyph classes)
            $next = self::at($raw, $i + 1);
            $tmp[] = [...self::rec(0x25CC, $next['cl']), 'u0' => $next['u']];
            $tmp[] = self::at($raw, ++$i);
        }
        $raw = $tmp;
        // decomposition as HarfBuzz (mode "composed diacritics, no short circuit"): the shaper's own decompositions,
        // then Unicode's
        $dec = static function (int $u) use ($D, $extraDecomp, $use): ?array {
            if (!$use && in_array($u, [0x0931, 0x09DC, 0x09DD, 0x0B94], true)) {
                // HarfBuzz decompose_indic (not the USE shaper's)
                return null;
            }
            return $extraDecomp[$u] ?? $D['dec'][$u] ?? self::norm()['dec'][$u] ?? null;
        };
        $decomp = function (int $u) use ($dec): ?array {
            $d = $dec($u);
            if ($d !== null && count($d) > 2) {
                // the shaper's 3-part splits
                foreach ($d as $p) {
                    if (!isset($this->cmap[$p])) {
                        return null;
                    }
                }
                return $d;
            }
            return $this->hbDecompose($u, false, $dec);
        };
        // HarfBuzz gives up decomposing a cluster (a character and the marks after it) that contains a variation
        // selector
        $keep = [];
        for ($i = 0, $n = count($raw); $i < $n; $i = $j) {
            $vs = false;
            for ($j = $i; $j < $n && ($j === $i || self::isMarkGc(self::at($raw, $j)['u'])); $j++) {
                $vs = $vs || self::isVariationSelector(self::at($raw, $j)['u']);
            }
            if ($vs) {
                for ($k = $i; $k < $j; $k++) {
                    $keep[$k] = true;
                }
            }
        }
        $hadMark = false;
        foreach ($raw as $k => $r) {
            // HarfBuzz all_simple
            if ($k > 0 && self::isMarkGc($r['u'])) {
                $hadMark = true;
                break;
            }
        }
        foreach ($raw as $ri => $r) {
            if (isset($keep[$ri])) {
                // nominal glyphs only (no space fallback)
                $buf[] = [...self::rec($r['u'], $r['cl']), 'noFb' => true];
                continue;
            }
            foreach ($decomp($r['u']) ?? [$r['u']] as $p) {
                $buf[] = isset($r['u0']) ? [...self::rec($p, $r['cl']), 'u0' => $r['u0']] : self::rec($p, $r['cl']);
            }
        }
        $this->applyVariationSequences($buf);
        // canonical ordering of marks by combining class
        // Telugu length marks (classes 84 and 91) sort before the virama, as in HarfBuzz's modified combining classes
        // (4, 5); the other classes of the script data already give HarfBuzz's order
        // HarfBuzz sorts by its modified combining classes in every shaper (Hebrew, Arabic, Syriac, Telugu, Thai, Lao,
        // Tibetan renumbered; U+0F39, U+0FC6, U+1A60 special), also for marks of other scripts in the text
        // (the script data's own classes, data/UseData.php's Sinhala and Tibetan ones, are HarfBuzz's already; Telugu's
        // not)
        $n = count($buf);
        $ccc = static function (int $u) use ($D): int {
            $c = $D['ccc'][$u] ?? null;
            if ($c !== null) {
                return $c === 84 || $c === 91 ? self::MODIFIED_CCC[$c] ?? $c : $c;
            }
            if ($u === 0x1A60 || $u === 0x0FC6) {
                return 254;
            }
            if ($u === 0x0F39) {
                return 127;
            }
            $c = self::norm()['ccc'][$u] ?? 0;
            return self::MODIFIED_CCC[$c] ?? $c;
        };
        for ($i = 0; $i < $n; $i++) {
            if ($ccc(self::at($buf, $i)['u']) === 0) {
                continue;
            }
            $j = $i;
            while ($j < $n && $ccc(self::at($buf, $j)['u']) !== 0) {
                $j++;
            }
            if (($j - $i) > self::MAX_COMBINING_MARKS) {
                // HarfBuzz leaves longer runs as they are
                $i = $j;
                continue;
            }
            if (($j - $i) > 1) {
                $run = array_slice($buf, $i, $j - $i);
                $sorted = $run;
                usort($sorted, static fn(array $a, array $b): int => $ccc($a['u']) <=> $ccc($b['u'])); // stable (PHP 8)
                if ($sorted !== $run) {
                    $m = min(array_column($run, 'cl'));
                    foreach ($sorted as &$s) {
                        $s['cl'] = $m;
                    }
                    unset($s);
                }
                array_splice($buf, $i, $j - $i, $sorted);
            }
            $i = $j;
        }
        $this->markSkippableCgj($buf, $ccc);
        // recompose (HarfBuzz third round; the Indic compose callback never composes onto a mark, so split matras stay
        // apart). HarfBuzz reorders and recomposes only when the text had a mark before decomposition ("all_simple")
        if (!$hadMark) {
            return $buf;
        }
        return $this->recompose(
            $buf,
            static function (int $a, int $b) use ($D, $use): ?int {
                if (self::isMarkGc($a)) {
                    return null;
                }
                if (!$use && $a === 0x09AF && $b === 0x09BC) {
                    // compose_indic
                    return 0x09DF;
                }
                return $D['comp']["{$a},{$b}"] ?? self::norm()['comp']["{$a},{$b}"] ?? null;
            },
            $ccc,
            self::isMarkGc(...),
        );
    }

    // ---------------------------------------------------------------- syllables (HarfBuzz indic machine)
    /**
     * @return list<array{0: int, 1: int, 2: string}>
     * @harfbuzz hb-ot-shaper-indic-machine.hh find_syllables_indic
     */
    private static function syllables(string $cats): array
    {
        $c = '[CR]';
        $n = '(?:(?:Z?r)?(?:NN?)?)';
        $z = '[JZ]';
        $reph = '(?:RH|F)';
        // Q: SMPst (superscript and subscript digits, HarfBuzz 10.2.0), a syllable modifier only after a syllable
        $cn = "(?:{$c}J?{$n})";
        $matra = "(?:{$z}*(?:M|[SQ]?m)N?H?)";
        $tail = "(?:{$z}?[SQ][SQ]?Z?)?A*";
        $halant = "(?:{$z}?H(?:JN?)?)";
        $finalHalant = "(?:{$halant}|HZ)";
        $hm = "(?:{$finalHalant}|{$matra}*)";
        $cst = "(?:{$halant}{$cn})*c?{$hm}{$tail}";
        $pats = [
            'cons' => "[Fs]?{$cn}{$cst}",
            'vowel' => "{$reph}?V{$n}(?:J|{$cst})",
            'stand' => "(?:[Fs]?P|{$reph}?D){$n}{$cst}",
            'symbol' => "yN?{$tail}",
            'other' => 'Q', // SMPst alone: no dotted circle
            'broken' => "{$reph}?{$n}{$cst}",
        ];
        return self::scanSyllables($cats, $pats);
    }

    /**
     * HarfBuzz sends fonts with an Indic3 script tag (dev3, ...) to the Universal Shaping Engine (UseShaper)
     *
     * @return ShapeResult
     * @harfbuzz hb-ot-shaper.hh hb_ot_shaper_categorize
     */
    abstract protected function shapeIndic3(string $text, string $tag, string $scr): array;

    // ---------------------------------------------------------------- shaping
    /**
     * @return ShapeResult
     * @harfbuzz hb-ot-shape.cc hb_ot_shape_internal
     */
    public function shape(string $text): array
    {
        $scr = self::scriptOfText($text);
        if ($scr === null) {
            return parent::shape($text);
        }
        $new =
            [
                'deva' => 'dev2',
                'beng' => 'bng2',
                'guru' => 'gur2',
                'gujr' => 'gjr2',
                'orya' => 'ory2',
                'taml' => 'tml2',
                'telu' => 'tel2',
                'knda' => 'knd2',
                'mlym' => 'mlm2',
            ][$scr] ?? null;
        // HarfBuzz looks for the Indic3 tag (dev3, ...: then the USE shaper), dev2, deva
        $tags = $new ? [substr($new, 0, 3) . '3', $new, $scr] : [$scr];
        $chosen = $this->chosenGsubScript($tags);
        if ($chosen === 'DFLT' || $chosen === 'latn') {
            // font made for DFLT or latn (GPOS chooses its script from the script's tags on its own)
            return $this->shapeAsDefault($text, $tags);
        }
        if ($chosen !== null && $chosen[3] === '3') {
            // Indic3 tag: the USE shaper
            return $this->shapeIndic3($text, $chosen, $scr);
        }
        $this->manualZwj = [
            'nukt',
            'akhn',
            'rphf',
            'rkrf',
            'pref',
            'blwf',
            'abvf',
            'half',
            'pstf',
            'vatu',
            'cjct',
            'init',
            'pres',
            'abvs',
            'blws',
            'psts',
            'haln',
            'mark',
            'mkmk',
        ];
        $this->manualZwnj = $this->manualZwj;
        $this->setupScript($scr);
        $buf = $this->normalize($text);
        foreach ($buf as &$b) {
            $this->mapGlyph($b);
            $b['c'] = self::cat($b['u']);
            $b['p'] = self::$data['pos'][$b['u']] ?? self::P_END;
            $b['lig'] = false;
            $b['sub'] = false;
            $b['mult'] = false;
            $b['m'] = array_fill_keys(array_merge(['ccmp', 'locl'], self::GLOBAL), true);
        }
        unset($b);
        $sylls = self::syllables(implode('', array_map(static fn($b) => strlen($b['c']) === 1 ? $b['c'] : 'X', $buf)));
        // broken clusters: insert a dotted circle (if the font has one)
        $dc = $this->cmap[0x25CC] ?? 0;
        if ($dc) {
            $types = [];
            foreach ($sylls as [, , $t]) {
                $types[] = $t;
            }
            $dcs = self::dottedCircleSyllables($types);
            // HarfBuzz hb_syllabic_insert_dotted_circles, forward as HarfBuzz's output buffer: a dotted circle at the
            // start of each broken syllable that gets one (dottedCircleSyllables)
            $shift = 0; // dotted circles inserted before the syllable
            $with = [];
            foreach ($sylls as $k => [$s, $e, $t]) {
                $s += $shift;
                $e += $shift;
                if ($t === 'broken') {
                    if (isset($dcs[$k])) {
                        $x = $buf[$s] ?? self::missing();
                        $at = $x['c'] === 'F' ? $s + 1 : $s; // Insert dottedcircle after possible Repha.
                        $x['u'] = 0x25CC;
                        $x['g'] = $dc;
                        $x['c'] = 'D';
                        $x['p'] = self::P_BASE_C;
                        $x['dc'] = true;
                        $x['sub'] = false;
                        array_splice($buf, $at, 0, [$x]);
                        $e++;
                        $shift++;
                    }
                    // reordered like a standalone cluster (also without the dotted circle), as in HarfBuzz
                    $t = 'stand';
                }
                $with[] = [$s, $e, $t];
            }
            $sylls = $with;
        }
        foreach ($buf as &$b) {
            if ($b['p'] === self::P_BASE_C && self::isCons($b['c'])) {
                $b['p'] = $this->consonantPosition($b['g']);
            }
        }
        unset($b);
        // As in HarfBuzz: each stage runs over the whole text. Input glyphs of the Indic features stay within their
        // syllable, context glyphs do not. Reorderings run syllable by syllable between the stages.
        foreach ($sylls as $sid => [$s, $e, $type]) {
            for ($k = $s; $k < $e; $k++) {
                $buf[$k]['syl'] = $sid;
            }
        }
        $types = [];
        foreach ($sylls as [, , $t]) {
            $types[] = $t;
        }
        $this->preShaperStages($buf, $this->fsub, false); // rvrn, required feature, ltra/ltrm, fractions (HarfBuzz)
        $this->applyStage($this->gsub, $this->fsub, ['locl', 'ccmp'], $buf, ['locl', 'ccmp']);
        $buf = $this->eachSyllable(self::bySyllable($buf, $types), false, $buf);
        foreach (self::BASIC as $f) {
            $this->applyStage($this->gsub, $this->fsub, [$f], $buf, [$f]);
        }
        $buf = $this->eachSyllable(self::bySyllable($buf, $types), true, $buf);
        // last stage on the whole text: Indic features stay within their syllable, the others (calt, liga, ...) do not
        $this->applyStage($this->gsub, $this->fsub, self::FINAL, $buf, [
            'init',
            'pres',
            'abvs',
            'blws',
            'psts',
            'haln',
        ]);
        foreach ($buf as &$b) {
            $b['xa'] = $this->adv[$b['g']] ?? 0;
            $this->fallbackSpaceAdvance($b);
            $b['m'] = array_fill_keys(self::GPOS, true);
        }
        unset($b);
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

    // Syllable ranges [start, end, type] from the syllable numbers of the glyphs (substitutions may change lengths)
    /**
     * @param list<Glyph> $buf
     * @param list<string> $types
     * @return array<int, array{0: int, 1: int, 2: string}>
     * @harfbuzz hb-ot-layout.hh _hb_next_syllable
     */
    private static function bySyllable(array $buf, array $types): array
    {
        $r = [];
        $count = count($buf);
        for ($start = 0; $start < $count; $start = $end) { // foreach_syllable
            $end = self::nextSyllable($buf, $start);
            $sid = self::at($buf, $start)['syl'];
            $r[$sid] = [$start, $end, $types[$sid] ?? self::missing()];
        }
        return $r;
    }

    /**
     * Reorders each syllable of $buf in order, the initial ($final false) or the final reordering; cluster merges that
     * reach past a syllable continue into its neighbors (already processed ones before it, not yet processed ones after
     * it), as one buffer would in HarfBuzz
     *
     * @param array<int, array{0: int, 1: int, 2: string}> $sylls
     * @param list<Glyph> $buf
     * @return list<Glyph>
     * @harfbuzz hb-ot-shaper-indic.cc initial_reordering_indic
     * @harfbuzz hb-ot-shaper-indic.cc final_reordering_indic
     */
    private function eachSyllable(array $sylls, bool $final, array $buf): array
    {
        $out = [];
        $pendingAfter = [];
        $this->edgeMerges = [];
        foreach ($sylls as [$s, $e, $type]) {
            $sb = array_slice($buf, $s, $e - $s);
            $this->edgeMerges = $pendingAfter;
            $carry = $this->applyEdgeMergesAfter($sb);
            if ($final) {
                // word start for 'init': the glyph before the syllable after the previous syllables were reordered
                // (HarfBuzz)
                $last = $out[count($out) - 1] ?? null;
                $this->finalReorder($sb, $last === null ? null : $last['u']);
            } elseif (in_array($type, ['cons', 'vowel', 'stand', 'broken'], true)) {
                // broken clusters are reordered like standalone ones even when the font has no dotted circle (HarfBuzz)
                $this->initialReorder($sb);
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
        $this->edgeMerges = [];
        return $out;
    }

    /**
     * @param list<Glyph> $sb
     * @harfbuzz hb-buffer.hh hb_buffer_t::merge_clusters
     */
    private function mc(array &$sb, int $a, int $z): void
    {
        $this->mergeClusterRange($sb, $a, $z);
    }

    /**
     * @param Glyph $b
     * @harfbuzz hb-ot-shaper-indic.cc is_halant
     */
    private function isHalant(array $b): bool
    {
        return $b['c'] === 'H' && !$b['lig'];
    }

    /**
     * @param Glyph $b
     * @harfbuzz hb-ot-shaper-indic.cc is_one_of
     */
    private function ligNoMult(array $b): bool
    {
        return $b['lig'] && !$b['mult'];
    }

    // HarfBuzz is_one_of(): a ligated glyph is none of the categories ("if it ligated, all bets are off")
    /**
     * @param Glyph $b
     * @harfbuzz hb-ot-shaper-indic.cc is_one_of
     */
    private function oneOf(array $b, string $cats): bool
    {
        return !$b['lig'] && str_contains($cats, $b['c']);
    }

    /**
     * oneOf() for the glyph at $i of the syllable (false past its end)
     *
     * @param list<Glyph> $sb
     * @harfbuzz hb-ot-shaper-indic.cc is_one_of
     */
    private function oneOfAt(array $sb, int $i, string $cats): bool
    {
        $b = $sb[$i] ?? null;
        return $b !== null && $this->oneOf($b, $cats);
    }

    /**
     * isHalant() for the glyph at $i of the syllable (false past its end)
     *
     * @param list<Glyph> $sb
     * @harfbuzz hb-ot-shaper-indic.cc is_halant
     */
    private function halantAt(array $sb, int $i): bool
    {
        $b = $sb[$i] ?? null;
        return $b !== null && $this->isHalant($b);
    }

    /**
     * @param list<Glyph> $sb
     * @harfbuzz hb-buffer.hh hb_buffer_t::reverse_range
     */
    protected function reverse(array &$sb, int $a, int $z): void
    {
        $r = array_reverse(array_slice($sb, $a, $z - $a));
        array_splice($sb, $a, $z - $a, $r);
    }

    /**
     * @param list<Glyph> $sb
     * @harfbuzz hb-ot-shaper-indic.cc initial_reordering_consonant_syllable
     * @harfbuzz hb-ot-shaper-indic.cc initial_reordering_standalone_cluster
     */
    private function initialReorder(array &$sb): void
    {
        $start = 0;
        $end = count($sb);
        [, , $rephPos, $rephMode, $blwfMode] = $this->cfg;
        if (
            $this->scr === 'knda'
            && ($start + 3) <= $end
            && $this->oneOf(self::at($sb, 0), 'R')
            && $this->oneOf(self::at($sb, 1), 'H')
            && $this->oneOf(self::at($sb, 2), 'J')
        ) {
            $this->mc($sb, 1, 3);
            [$sb[1], $sb[2]] = [self::at($sb, 2), self::at($sb, 1)];
        }
        $base = $end;
        $hasReph = false;
        $limit = $start;
        if (
            isset($this->fsub['rphf'])
            && ($start + 3) <= $end
            && (
                $rephMode === 'implicit'
                && !$this->oneOf(self::at($sb, 2), 'JZ')
                || $rephMode === 'explicit'
                && self::at($sb, 2)['c'] === 'J'
            )
        ) {
            if ($this->wouldSubstitute($this->fsub, 'rphf', [
                self::at($sb, 0)['g'],
                self::at($sb, 1)['g'],
            ]) || $rephMode === 'explicit' && $this->wouldSubstitute($this->fsub, 'rphf', [
                self::at($sb, 0)['g'],
                self::at($sb, 1)['g'],
                self::at($sb, 2)['g'],
            ])) {
                $limit += 2;
                while ($limit < $end && $this->oneOf(self::at($sb, $limit), 'JZ')) {
                    $limit++;
                }
                $base = $start;
                $hasReph = true;
            }
        } elseif ($rephMode === 'log_repha' && self::at($sb, 0)['c'] === 'F') {
            $limit += 1;
            while ($limit < $end && $this->oneOf(self::at($sb, $limit), 'JZ')) {
                $limit++;
            }
            $base = $start;
            $hasReph = true;
        }
        $i = $end;
        $seenBelow = false;
        do {
            $i--;
            if ($this->oneOf(self::at($sb, $i), 'CsRcVPD')) {
                if (
                    self::at($sb, $i)['p'] !== self::P_BELOW_C
                    && (self::at($sb, $i)['p'] !== self::P_POST_C || $seenBelow)
                ) {
                    $base = $i;
                    break;
                }
                if (self::at($sb, $i)['p'] === self::P_BELOW_C) {
                    $seenBelow = true;
                }
                $base = $i;
            } elseif ($start < $i && self::at($sb, $i)['c'] === 'J' && self::at($sb, $i - 1)['c'] === 'H') {
                break;
            }
        } while ($i > $limit);
        if ($hasReph && $base === $start && ($limit - $base) <= 2) {
            $hasReph = false;
        }
        for ($k = $start; $k < $base; $k++) {
            self::setPos($sb, $k, min(self::P_PRE_C, self::at($sb, $k)['p']));
        }
        if ($base < $end) {
            self::setPos($sb, $base, self::P_BASE_C);
        }
        if ($hasReph) {
            self::setPos($sb, $start, self::P_RA_REPH);
        }
        if ($this->oldSpec) {
            $noDouble = $this->scr === 'knda';
            for ($i = $base + 1; $i < $end; $i++) {
                if (self::at($sb, $i)['c'] === 'H') {
                    for ($j = $end - 1; $j > $i; $j--) {
                        if ($this->oneOf(self::at($sb, $j), 'CsRcVPD') || $noDouble && self::at($sb, $j)['c'] === 'H') {
                            break;
                        }
                    }
                    if (self::at($sb, $j)['c'] !== 'H' && $j > $i) {
                        self::moveGlyph($sb, $i, $j);
                    }
                    break;
                }
            }
        }
        $last = self::P_START;
        for ($k = $start; $k < $end; $k++) {
            if (str_contains('JZNrcH', self::at($sb, $k)['c'])) {
                self::setPos($sb, $k, $last);
                if (self::at($sb, $k)['c'] === 'H' && self::at($sb, $k)['p'] === self::P_PRE_M) {
                    for ($j = $k; $j > $start; $j--) {
                        if (self::at($sb, $j - 1)['p'] !== self::P_PRE_M) {
                            self::setPos($sb, $k, self::at($sb, $j - 1)['p']);
                            break;
                        }
                    }
                }
            } elseif (self::at($sb, $k)['p'] !== self::P_SMVD) {
                if (self::at($sb, $k)['c'] === 'm' && $k > $start && self::at($sb, $k - 1)['c'] === 'S') {
                    self::setPos($sb, $k - 1, self::at($sb, $k)['p']);
                }
                $last = self::at($sb, $k)['p'];
            }
        }
        $lastI = $base;
        for ($k = $base + 1; $k < $end; $k++) {
            if ($this->oneOf(self::at($sb, $k), 'CsRcVPD')) {
                for ($j = $lastI + 1; $j < $k; $j++) {
                    if (self::at($sb, $j)['p'] < self::P_SMVD) {
                        self::setPos($sb, $j, self::at($sb, $k)['p']);
                    }
                }
                $lastI = $k;
            } elseif (self::at($sb, $k)['c'] === 'M' || self::at($sb, $k)['c'] === 'm') {
                $lastI = $k;
            }
        }
        // stable sort by position
        foreach ($sb as $k => &$b) {
            $b['o'] = $k;
        }
        unset($b);
        usort($sb, static fn(array $a, array $b): int => $a['p'] <=> $b['p']); // stable (PHP 8)
        $firstL = $end;
        $lastL = $end;
        $base = $end;
        for ($k = $start; $k < $end; $k++) {
            if (self::at($sb, $k)['p'] === self::P_BASE_C) {
                $base = $k;
                break;
            }
            if (self::at($sb, $k)['p'] === self::P_PRE_M) {
                if ($firstL === $end) {
                    $firstL = $k;
                }
                $lastL = $k;
            }
        }
        if ($firstL < $lastL) { // several left matras: keep their logical order
            $this->reverse($sb, $firstL, $lastL + 1);
            $i = $firstL;
            for ($j = $i; $j <= $lastL; $j++) {
                if (self::at($sb, $j)['c'] === 'M' || self::at($sb, $j)['c'] === 'm') {
                    $this->reverse($sb, $i, $j + 1);
                    $i = $j + 1;
                }
            }
        }
        $seen = [];
        if ($this->oldSpec || ($end - $start) > 127) {
            // HarfBuzz: also for syllables over 127 glyphs
            if ($base < $end) {
                $this->mc($sb, $base, $end);
            }
            $seen = array_fill(0, $end, true);
        }
        for ($k = $base; $k < $end; $k++) {
            if (isset($seen[$k])) {
                continue;
            }
            $min = $k;
            $max = $k;
            $j = self::at($sb, $k)['o'] ?? self::missing(); // original position, kept before the sort
            while ($j !== $k) {
                $min = min($min, $j);
                $max = max($max, $j);
                $seen[$j] = true;
                $j = self::at($sb, $j)['o'] ?? self::missing();
            }
            $seen[$k] = true;
            $this->mc($sb, max($base, $min), $max + 1);
        }
        for ($k = $start; $k < $end && self::at($sb, $k)['p'] === self::P_RA_REPH; $k++) {
            $sb[$k]['m']['rphf'] = true;
        }
        for ($k = $start; $k < $base; $k++) {
            $sb[$k]['m']['half'] = true;
            if (!$this->oldSpec && $blwfMode === 'pre_and_post') {
                $sb[$k]['m']['blwf'] = true;
            }
        }
        for ($k = $base + 1; $k < $end; $k++) {
            $sb[$k]['m']['blwf'] = true;
            $sb[$k]['m']['abvf'] = true;
            $sb[$k]['m']['pstf'] = true;
        }
        if ($this->oldSpec && $this->scr === 'deva') {
            for ($k = $start; ($k + 1) < $base; $k++) {
                if (
                    self::at($sb, $k)['c'] === 'R'
                    && self::at($sb, $k + 1)['c'] === 'H'
                    && (($k + 2) === $base || self::at($sb, $k + 2)['c'] !== 'J')
                ) {
                    $sb[$k]['m']['blwf'] = true;
                    $sb[$k + 1]['m']['blwf'] = true;
                }
            }
        }
        if (isset($this->fsub['pref']) && ($base + 2) < $end) {
            for ($k = $base + 1; ($k + 1) < $end; $k++) {
                if ($this->wouldSubstitute($this->fsub, 'pref', [self::at($sb, $k)['g'], self::at($sb, $k + 1)['g']])) {
                    $sb[$k]['m']['pref'] = true;
                    $sb[$k + 1]['m']['pref'] = true;
                    break;
                }
            }
        }
        for ($k = $start + 1; $k < $end; $k++) {
            if ($this->oneOf(self::at($sb, $k), 'JZ')) {
                $nonJoiner = self::at($sb, $k)['c'] === 'Z';
                $j = $k;
                do {
                    $j--;
                    if ($nonJoiner) {
                        unset($sb[$j]['m']['half']);
                    }
                } while ($j > $start && !$this->oneOf(self::at($sb, $j), 'CsRcVPD'));
            }
        }
    }

    /**
     * @param list<Glyph> $sb
     * @harfbuzz hb-ot-shaper-indic.cc final_reordering_syllable_indic
     */
    private function finalReorder(array &$sb, ?int $prevU): void
    {
        $start = 0;
        $end = count($sb);
        [, , $rephPos] = $this->cfg;
        $scr = $this->scr;
        if ($this->virama) {
            foreach ($sb as &$b) {
                if ($b['g'] === $this->virama && $b['lig'] && $b['mult']) {
                    $b['c'] = 'H';
                    $b['lig'] = false;
                    $b['mult'] = false;
                }
            }
        }
        unset($b);
        $tryPref = isset($this->fsub['pref']);
        for ($base = $start; $base < $end; $base++) {
            if (self::at($sb, $base)['p'] >= self::P_BASE_C) {
                if ($tryPref && ($base + 1) < $end) {
                    for ($i = $base + 1; $i < $end; $i++) {
                        if (self::at($sb, $i)['m']['pref'] ?? false) {
                            if (!(self::at($sb, $i)['sub'] && $this->ligNoMult(self::at($sb, $i)))) {
                                $base = $i;
                                while ($base < $end && $this->halantAt($sb, $base)) {
                                    $base++;
                                }
                                if ($base < $end) {
                                    self::setPos($sb, $base, self::P_BASE_C);
                                }
                                $tryPref = false;
                            }
                            break;
                        }
                    }
                    if ($base === $end) {
                        break;
                    }
                }
                if ($scr === 'mlym') {
                    for ($i = $base + 1; $i < $end; $i++) {
                        while ($i < $end && $this->oneOfAt($sb, $i, 'JZ')) {
                            $i++;
                        }
                        if ($i === $end || !$this->halantAt($sb, $i)) {
                            break;
                        }
                        $i++;
                        while ($i < $end && $this->oneOfAt($sb, $i, 'JZ')) {
                            $i++;
                        }
                        if (
                            $i < $end
                            && $this->oneOfAt($sb, $i, 'CsRcVPD')
                            && self::at($sb, $i)['p'] === self::P_BELOW_C
                        ) {
                            $base = $i;
                            self::setPos($sb, $base, self::P_BASE_C);
                        }
                    }
                }
                if ($start < $base && self::at($sb, $base)['p'] > self::P_BASE_C) {
                    $base--;
                }
                break;
            }
        }
        if ($base === $end && $start < $base && $this->oneOfAt($sb, $base - 1, 'J')) {
            $base--;
        }
        if ($base < $end) {
            while ($start < $base && $this->oneOfAt($sb, $base, 'NH')) {
                $base--;
            }
        }
        // pre-base matras
        if (($start + 1) < $end && $start < $base) {
            $newPos = $base === $end ? $base - 2 : $base - 1;
            if ($scr !== 'mlym' && $scr !== 'taml') {
                while (true) {
                    while ($newPos > $start && !$this->oneOfAt($sb, $newPos, 'MmH')) {
                        $newPos--;
                    }
                    if ($this->halantAt($sb, $newPos) && self::at($sb, $newPos)['p'] !== self::P_PRE_M) {
                        if (($newPos + 1) < $end && self::at($sb, $newPos + 1)['c'] === 'J' && $newPos > $start) {
                            $newPos--;
                            continue;
                        }
                    } else {
                        $newPos = $start;
                    }
                    break;
                }
            }
            if ($start < $newPos && self::at($sb, $newPos)['p'] !== self::P_PRE_M) {
                for ($i = $newPos; $i > $start; $i--) {
                    if (self::at($sb, $i - 1)['p'] === self::P_PRE_M) {
                        $old = $i - 1;
                        if ($old < $base && $base <= $newPos) {
                            $base--;
                        }
                        self::moveGlyph($sb, $old, $newPos);
                        $this->mc($sb, $newPos, min($end, $base + 1));
                        $newPos--;
                    }
                }
            } else {
                for ($i = $start; $i < $base; $i++) {
                    if (self::at($sb, $i)['p'] === self::P_PRE_M) {
                        $this->mc($sb, $i, min($end, $base + 1));
                        break;
                    }
                }
            }
        }
        // reph
        if (
            ($start + 1) < $end
            && self::at($sb, $start)['p'] === self::P_RA_REPH
            && (self::at($sb, $start)['c'] === 'F' xor $this->ligNoMult(self::at($sb, $start)))
        ) {
            $new = null;
            if ($rephPos !== 'after_post') {
                $n = $start + 1;
                while ($n < $base && !$this->halantAt($sb, $n)) {
                    $n++;
                }
                if ($n < $base && $this->halantAt($sb, $n)) {
                    if (($n + 1) < $base && $this->oneOfAt($sb, $n + 1, 'JZ')) {
                        $n++;
                    }
                    $new = $n;
                }
                if ($new === null && $rephPos === 'after_main') {
                    $n = $base;
                    while (($n + 1) < $end && self::at($sb, $n + 1)['p'] <= self::P_AFTER_MAIN) {
                        $n++;
                    }
                    if ($n < $end) {
                        $new = $n;
                    }
                }
                if ($new === null && $rephPos === 'after_sub') {
                    $n = $base;
                    while (
                        ($n + 1) < $end
                        && !in_array(
                            self::at($sb, $n + 1)['p'],
                            [self::P_POST_C, self::P_AFTER_POST, self::P_SMVD],
                            true,
                        )
                    ) {
                        $n++;
                    }
                    if ($n < $end) {
                        $new = $n;
                    }
                }
            }
            if ($new === null) {
                $n = $start + 1;
                while ($n < $base && !$this->halantAt($sb, $n)) {
                    $n++;
                }
                if ($n < $base && $this->halantAt($sb, $n)) {
                    if (($n + 1) < $base && $this->oneOfAt($sb, $n + 1, 'JZ')) {
                        $n++;
                    }
                    $new = $n;
                }
            }
            if ($new === null) {
                $n = $end - 1;
                while ($n > $start && self::at($sb, $n)['p'] === self::P_SMVD) {
                    $n--;
                }
                if ($this->halantAt($sb, $n)) {
                    for ($i = $base + 1; $i < $n; $i++) {
                        if (self::at($sb, $i)['c'] === 'M' || self::at($sb, $i)['c'] === 'm') {
                            $n--;
                        }
                    }
                }
                $new = $n;
            }
            $this->mc($sb, $start, $new + 1);
            self::moveGlyph($sb, $start, $new);
            if ($start < $base && $base <= $new) {
                $base--;
            }
        }
        // pre-base reordering form (pref)
        if ($tryPref && ($base + 1) < $end) {
            for ($i = $base + 1; $i < $end; $i++) {
                if (self::at($sb, $i)['m']['pref'] ?? false) {
                    if ($this->ligNoMult(self::at($sb, $i))) {
                        $newPos = $base;
                        if ($scr !== 'mlym' && $scr !== 'taml') {
                            while ($newPos > $start && !$this->oneOfAt($sb, $newPos - 1, 'MmH')) {
                                $newPos--;
                            }
                        }
                        if (
                            $newPos > $start
                            && $this->halantAt($sb, $newPos - 1)
                            && $newPos < $end
                            && $this->oneOfAt($sb, $newPos, 'JZ')
                        ) {
                            $newPos++;
                        }
                        $old = $i;
                        $this->mc($sb, $newPos, $old + 1);
                        self::moveGlyph($sb, $old, $newPos);
                        if ($newPos <= $base && $base < $old) {
                            $base++;
                        }
                    }
                    break;
                }
            }
        }
        // init: a left matra at the start of a word
        if (self::at($sb, $start)['p'] === self::P_PRE_M && ($prevU === null || !self::blocksInit($prevU))) {
            $sb[$start]['m']['init'] = true;
        }
    }
}
