<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/*
 * Parts of this file port the behavior of HarfBuzz (https://github.com/harfbuzz/harfbuzz), MIT ("Old MIT") license,
 * Copyright (c) the HarfBuzz authors. See LICENSE-HARFBUZZ.
 */
/**
 * UseShaper - pure-PHP shaping with the Universal Shaping Engine, as HarfBuzz 12.3.2 does for the 88 scripts it sends
 * there (data/Scripts.php: Sinhala, Tibetan, Javanese, Mongolian, ...) and for fonts with Indic3 tags
 * (hb-ot-shaper-use.cc, hb-ot-shaper-use-machine.rl). Categories come from HarfBuzz's table (data/UseData.php).
 *
 * @internal
 *
 * @phpstan-import-type Glyph from OtShaper
 * @phpstan-import-type Layout from OtShaper
 * @phpstan-import-type Lookup from OtShaper
 * @phpstan-import-type LookupFlags from OtShaper
 * @phpstan-import-type ShapeResult from OtShaper
 * @phpstan-type ScriptsData array{
 *     tags: array<string, string>, use: array<string, bool>, rtl: array<string, bool>, joining: array<string, bool>
 * }
 *     data/Scripts.php: OpenType tag, USE, right to left and Arabic joining, by script
 * @phpstan-type UseTable array{
 *     ranges: list<array{0: int, 1: int, 2: string}>, dec: array<int, list<int>>, comp: array<string, int>,
 *     ccc: array<int, int>, gc: array<int, string>
 * }
 *     data/UseData.php: USE categories by range, decompositions, compositions, combining classes, general categories
 */
abstract class UseShaper extends SeaShaper
{
    // USE category => one letter for the syllable patterns
    const LETTER = [
        'O' => 'O',
        'B' => 'B',
        'N' => 'N',
        'GB' => 'G',
        'CGJ' => 'j',
        'SUB' => 'S',
        'H' => 'H',
        'HN' => 'n',
        'ZWNJ' => 'Z',
        'WJ' => 'W',
        'R' => 'R',
        'CS' => 'C',
        'IS' => 'I',
        'RK' => 'Q',
        'Sk' => 'K',
        'G' => 'g',
        'J' => 'J',
        'SB' => 's',
        'SE' => 'e',
        'HVM' => 'V',
        'HM' => 'm',
        'HR' => 'r',
        'FAbv' => 'a',
        'FBlw' => 'b',
        'FPst' => 'p',
        'MAbv' => '1',
        'MBlw' => '2',
        'MPst' => '3',
        'MPre' => '4',
        'CMAbv' => '5',
        'CMBlw' => '6',
        'VAbv' => '7',
        'VBlw' => '8',
        'VPst' => '9',
        'VPre' => '0',
        'VMAbv' => 'q',
        'VMBlw' => 'w',
        'VMPst' => 't',
        'VMPre' => 'y',
        'SMAbv' => 'u',
        'SMBlw' => 'i',
        'FMAbv' => 'f',
        'FMBlw' => 'h',
        'FMPst' => 'k',
    ];
    // categories that follow the base (HarfBuzz POST_BASE_FLAGS64): F*, FM*, M*, V*, VM*
    const POST_BASE = 'abpfhk12347890qwty';
    const BASIC = ['rkrf', 'abvf', 'blwf', 'half', 'pstf', 'vatu', 'cjct'];
    const TOPOGRAPHICAL = ['isol', 'init', 'medi', 'fina'];
    const OTHER = ['abvs', 'blws', 'haln', 'pres', 'psts'];
    const SCRIPT_TAGS = ['sinh' => 'sinh', 'tibt' => 'tibt', 'mtei' => 'mtei'];

    const NONE = 0, ISOL = 1, FINA = 2, FIN2 = 3, FIN3 = 4, MEDI = 5, MED2 = 6, INIT = 7;
    const FORM_TAGS = [1 => 'isol', 2 => 'fina', 3 => 'fin2', 4 => 'fin3', 5 => 'medi', 6 => 'med2', 7 => 'init'];
    // HarfBuzz arabic_state_table: [prev_action, curr_action, next_state] by joining type U L R D ALAPH DALATH_RISH
    const STATES = [
        [[0, 0, 0], [0, 1, 2], [0, 1, 1], [0, 1, 2], [0, 1, 1], [0, 1, 6]],
        [[0, 0, 0], [0, 1, 2], [0, 1, 1], [0, 1, 2], [0, 3, 5], [0, 1, 6]],
        [[0, 0, 0], [0, 1, 2], [7, 2, 1], [7, 2, 3], [7, 2, 4], [7, 2, 6]],
        [[0, 0, 0], [0, 1, 2], [5, 2, 1], [5, 2, 3], [5, 2, 4], [5, 2, 6]],
        [[0, 0, 0], [0, 1, 2], [6, 1, 1], [6, 1, 2], [6, 3, 5], [6, 1, 6]],
        [[0, 0, 0], [0, 1, 2], [1, 1, 1], [1, 1, 2], [1, 3, 5], [1, 1, 6]],
        [[0, 0, 0], [0, 1, 2], [0, 1, 1], [0, 1, 2], [0, 4, 5], [0, 1, 6]],
    ];
    const JT = ['U' => 0, 'L' => 1, 'R' => 2, 'D' => 3, 'C' => 3, 'A' => 4, 'DR' => 5, 'T' => 7];

    /** @var ?ScriptsData */
    private static ?array $scripts = null;
    /** @var ?array{jt: array<int, string>, mirror: array<int, int>} */
    private static ?array $joiningData = null;

    /**
     * data/Scripts.php: OpenType tags, USE scripts, right-to-left scripts, scripts with Arabic joining (HarfBuzz)
     *
     * @return ScriptsData
     * @harfbuzz -
     */
    public static function scripts(): array
    {
        if (self::$scripts === null) {
            /** @var ScriptsData $d */
            $d = require dirname(__DIR__, 2) . '/data/Scripts.php';
            self::$scripts = $d;
        }
        return self::$scripts;
    }

    /**
     * data/ArabicData.php: joining types, mirrored characters
     *
     * @return array{jt: array<int, string>, mirror: array<int, int>}
     * @harfbuzz -
     */
    protected static function arabicData(): array
    {
        if (self::$joiningData === null) {
            /** @var array{jt: array<int, string>, mirror: array<int, int>} $d */
            $d = require dirname(__DIR__, 2) . '/data/ArabicData.php';
            self::$joiningData = $d;
        }
        return self::$joiningData;
    }

    /**
     * HarfBuzz arabic_joining: the joining action (ISOL ... INIT, or NONE) of each character into $b['act'], from the
     * joining types of data/ArabicData.php; transparent characters (marks, format characters) take none and are
     * skipped.
     * Mongolian free variation selectors take the action of the character before them (mongolian_variation_selectors).
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-shaper-arabic.cc arabic_joining
     * @harfbuzz hb-ot-shaper-arabic.cc mongolian_variation_selectors
     */
    protected function joiningActions(array &$buf, bool $mongolian = false): void
    {
        $jt = self::arabicData()['jt'];
        $prev = null;
        $state = 0;
        foreach ($buf as $i => &$b) {
            $t = $jt[$b['u']] ?? null;
            if ($t !== null) {
                $type = self::JT[$t] ?? self::missing();
            } else { // no joining type: transparent if a mark or format character
                $type = in_array(\OpenTypeShaper\Unicode::gc($b['u']), ['Mn', 'Me', 'Cf'], true) ? 7 : 0;
            }
            if ($type === 7) {
                $b['act'] = self::NONE;
                continue;
            }
            [$pa, $ca, $ns] = self::STATES[$state][$type] ?? self::missing();
            if ($pa !== self::NONE && $prev !== null) {
                $buf[$prev]['act'] = $pa;
            }
            $b['act'] = $ca;
            $prev = $i;
            $state = $ns;
        }
        unset($b);
        if ($mongolian) { // HarfBuzz mongolian_variation_selectors
            // Copy arabic_shaping_action() from base to Mongolian variation selectors.
            for ($i = 1, $count = count($buf); $i < $count; $i++) {
                $u = self::at($buf, $i)['u'];
                if ($u >= 0x180B && $u <= 0x180D || $u === 0x180F) {
                    $buf[$i]['act'] = self::at($buf, $i - 1)['act'] ?? self::NONE;
                }
            }
        }
    }

    /** @var ?UseTable */
    private static ?array $use = null;
    /** @var array<string, string> syllable patterns by type (loadUse) */
    private static array $patterns = [];

    /**
     * The OpenType script tag of the text when HarfBuzz shapes it with the Universal Shaping Engine (the script of its
     * first character with one is in hb_ot_shaper_categorize's USE list: data/Scripts.php), or null.
     * @harfbuzz hb-ot-shaper.hh hb_ot_shaper_categorize
     */
    public static function useScript(string $text): ?string
    {
        $u = self::firstScriptedChar($text); // as HarfBuzz: the script of the first character with one
        if ($u === null) {
            return null;
        }
        $name = \OpenTypeShaper\Unicode::script($u);
        $s = self::scripts();
        if (isset($s['use'][$name])) {
            return $s['tags'][$name] ?? null;
        }
        if ($name !== 'Unknown') {
            return null;
        }
        if ($u >= 0x0D80 && $u <= 0x0DFF) {
            return 'sinh';
        }
        if ($u >= 0x0F00 && $u <= 0x0FFF) {
            return 'tibt';
        }
        if ($u >= 0xABC0 && $u <= 0xABFF || $u >= 0xAAE0 && $u <= 0xAAFF) {
            return 'mtei';
        }
        return null;
    }

    /**
     * The Unicode script name of a USE script tag (data/Scripts.php)
     *
     * @harfbuzz -
     */
    private static function useName(string $tag): ?string
    {
        static $byTag = null;
        $byTag ??= array_flip(array_intersect_key(self::scripts()['tags'], self::scripts()['use']));
        return $byTag[$tag] ?? null;
    }

    /**
     * HarfBuzz's default shaper right to left (ArabicShaper)
     *
     * @return ShapeResult
     * @harfbuzz hb-ot-shaper.hh hb_ot_shaper_categorize
     */
    abstract protected function shapeRtlDefault(string $text, string $scriptTag): array;

    /**
     * @harfbuzz -
     */
    private static function loadUse(): void
    {
        if (self::$use !== null) {
            return;
        }
        /** @var UseTable $d */
        $d = require dirname(__DIR__, 2) . '/data/UseData.php';
        self::$use = $d;
        // the Unicode data of data/UseData.php (Sinhala and Tibetan) joins the shared tables used by normalize()
        $data = self::$data ?? self::missing();
        $data['dec'] += $d['dec'];
        $data['comp'] += $d['comp'];
        $data['ccc'] += $d['ccc'];
        $data['gc'] += $d['gc'];
        self::$data = $data;
        $h = '[HVIK]';
        $cm = "5*6*(?:(?:{$h}B|S)5*6*)*";
        $medial = '4?1?2?3?';
        $dep = '(?:0*7*8*9*|H)';
        $vmod = 'V?y*q*w*t*';
        $start = '[RC]?[BG]';
        $middle = "{$cm}{$medial}{$dep}{$vmod}(?:KB)*";
        $tailc = "{$middle}a*b*p*(?:f*h*|k?)";
        $njt = '(?:nN)*n';
        $num = '(?:nN)+';
        $sym = '(?:u+i*|i+)';
        $vir = "{$cm}[IQ]"; // IS, or RK (REORDERING_KILLER, HarfBuzz 11)
        $sak = "{$middle}K";
        $tail = "(?:{$tailc}|{$sak}|{$sym}|{$vir})";
        // HarfBuzz's scanner: the longest match wins; on a tie, the rule listed first
        self::$patterns = [
            'virama_terminated' => "{$start}{$vir}Z?",
            'sakot_terminated' => "{$start}{$sak}Z?",
            'standard' => "{$start}{$tailc}Z?",
            'number_joiner_terminated' => "N{$njt}Z?",
            'numeral' => "N(?:{$num})?Z?",
            'symbol' => "[OGs]{$tail}?Z?",
            'hieroglyph' => 's*gr?m?e*(?:Js*(?:gr?m?e*)?)*Z?',
            'other' => 'k', // FMPst alone (HarfBuzz 11)
            'broken' => "R?(?:{$tail}|{$njt}|{$num})Z?",
        ];
    }

    /**
     * @harfbuzz hb-ot-shaper-use-table.hh hb_use_get_category
     */
    private static function category(int $u): string
    {
        $r = (self::$use ?? self::missing())['ranges'];
        $lo = 0;
        $hi = count($r) - 1;
        while ($lo <= $hi) {
            $m = ($lo + $hi) >> 1;
            if ($u < ($r[$m] ?? self::missing())[0]) {
                $hi = $m - 1;
            } elseif ($u > $r[$m][1]) {
                $lo = $m + 1;
            } else {
                return $r[$m][2];
            }
        }
        return 'O';
    }

    // Syllables of the category string: [[start, end, type], ...]
    /**
     * @return list<array{0: int, 1: int, 2: string}>
     * @harfbuzz hb-ot-shaper-use-machine.hh find_syllables_use
     */
    private static function scan(string $str): array
    {
        return self::scanSyllables($str, self::$patterns, '');
    }

    /**
     * @return ShapeResult
     * @harfbuzz hb-ot-shape.cc hb_ot_shape_internal
     */
    public function shape(string $text): array
    {
        $scr = self::useScript($text);
        if ($scr === null) {
            return parent::shape($text);
        }
        $name = self::useName($scr) ?? '';
        $rtl = isset(self::scripts()['rtl'][$name]);
        $joining = isset(self::scripts()['joining'][$name]);
        $chosen = $this->chosenGsubScript([$scr]);
        if ($chosen === 'DFLT' || $chosen === 'latn') { // font made for DFLT or latn: HarfBuzz's default shaper
            // the script's own tag, not the one GSUB chose: GPOS chooses its script on its own
            return $rtl ? $this->shapeRtlDefault($text, $scr) : $this->shapeAsDefault($text, [$scr]);
        }
        $this->rtl = $rtl;
        try {
            return $this->shapeUse($text, $scr, $rtl, $joining, $name);
        } finally {
            $this->rtl = false;
        }
    }

    /**
     * @return ShapeResult
     * @harfbuzz hb-ot-shaper.hh hb_ot_shaper_categorize
     */
    protected function shapeIndic3(string $text, string $tag, string $scr): array
    {
        $this->vcKey = $scr; // vowel constraints by script, whatever the shaper
        try {
            return $this->shapeUse(
                $text,
                $tag,
                false,
                false,
                \OpenTypeShaper\Unicode::script(self::firstScriptedChar($text) ?? self::missing()),
            );
        } finally {
            $this->vcKey = null;
        }
    }

    /**
     * @return ShapeResult
     * @harfbuzz hb-ot-shaper-use.cc collect_features_use
     * @harfbuzz hb-ot-shaper-use.cc setup_syllables_use
     * @harfbuzz hb-ot-shaper-use.cc record_rphf_use
     * @harfbuzz hb-ot-shaper-use.cc record_pref_use
     */
    private function shapeUse(string $text, string $scr, bool $rtl, bool $joining, string $name): array
    {
        $this->manualZwj = array_merge(['akhn', 'rphf', 'pref', 'mark', 'mkmk'], self::BASIC, self::OTHER);
        $this->manualZwnj = [];
        self::loadUse();
        if ($this->scr !== $scr) {
            $this->scr = $scr;
            $this->fsub = $this->pickScriptFeatures($this->gsub, [$scr]);
            $this->fpos = $this->pickScriptFeatures($this->gpos, [$scr]);
        }
        $buf = $this->normalize($text, [], true);
        // right to left: mirrored characters (HarfBuzz hb_ot_mirror_chars): the mirror if the font has it, else 'rtlm'
        $mirror = [];
        if ($rtl) {
            $mir = self::arabicData()['mirror'];
            foreach ($buf as $k => &$b) {
                $m = $mir[$b['u']] ?? null;
                if ($m !== null && isset($this->cmap[$m])) {
                    $b['u'] = $m;
                } else {
                    $mirror[$k] = true;
                }
            }
            unset($b);
        }
        foreach ($buf as &$b) {
            $this->mapGlyph($b);
            $b['c'] = self::LETTER[self::category($b['u'])] ?? 'O';
            $b['lig'] = false;
            $b['sub'] = false;
            $b['mult'] = false;
            $b['p'] = 0;
            $b['m'] =
                ['locl' => true, 'ccmp' => true, 'nukt' => true, 'akhn' => true, 'pref' => true]
                + array_fill_keys(self::BASIC, true);
        }
        unset($b);
        if ($rtl) {
            foreach ($buf as $k => &$b) {
                $b['m']['rtla'] = true;
                if (isset($mirror[$k])) {
                    $b['m']['rtlm'] = true;
                }
            }
        }
        unset($b);
        // scripts with Arabic joining: the topographical forms come from the joining types (HarfBuzz
        // setup_masks_arabic_plan; only isol, init, medi and fina are in the USE plan, so fin2, fin3 and med2 apply
        // nothing)
        if ($joining) {
            $this->joiningActions($buf, $name === 'Mongolian');
            foreach ($buf as &$b) {
                $f = self::FORM_TAGS[$b['act'] ?? 0] ?? null;
                if ($f !== null && in_array($f, self::TOPOGRAPHICAL, true)) {
                    $b['m'][$f] = true;
                }
            }
            unset($b);
        }
        $n = count($buf);
        // the syllable machine skips CGJ-like characters, and a ZWNJ followed by a mark
        $kept = [];
        $str = '';
        foreach ($buf as $i => $b) {
            if ($b['c'] === 'j') {
                continue;
            }
            if ($b['c'] === 'Z') {
                $skip = false;
                for ($k = $i + 1; isset($buf[$k]); $k++) {
                    if ($buf[$k]['c'] !== 'j') {
                        $skip = self::isMarkGc($buf[$k]['u']);
                        break;
                    }
                }
                if ($skip) {
                    continue;
                }
            }
            $kept[] = $i;
            $str .= $b['c'];
        }
        // syllable numbers 1, 2, ...; characters before the first syllable keep 0 (HarfBuzz: type of 0 is
        // virama-terminated)
        /** @var array<int, string> $types */
        $types = [0 => 'virama_terminated'];
        foreach ($buf as &$b) {
            $b['syl'] = 0;
        }
        unset($b);
        foreach (self::scan($str) as $k => [$s, $e, $t]) {
            $from = $kept[$s] ?? self::missing();
            $to = $kept[$e] ?? $n; // the end of the text after the last syllable
            for ($i = $from; $i < $to && isset($buf[$i]); $i++) {
                $buf[$i]['syl'] = $k + 1;
            }
            $types[$k + 1] = $t;
        }
        // GSUB up to the basic features, matching within syllables
        $this->sylZeroFree = true;
        if ($rtl) {
            $this->applyStage(
                $this->gsub,
                $this->fsub,
                array_merge(['rtla', 'rtlm'], $this->preShaperStages($buf, $this->fsub, true, false)),
                $buf,
            );
        } else {
            // rvrn, required feature, ltra/ltrm, fractions (HarfBuzz)
            $this->preShaperStages($buf, $this->fsub, false);
        }
        $this->applyStage($this->gsub, $this->fsub, ['locl', 'ccmp', 'nukt', 'akhn'], $buf, [
            'locl',
            'ccmp',
            'nukt',
            'akhn',
        ]);
        foreach ($buf as &$b) {
            $b['sub'] = false;
        }
        unset($b);
        foreach (self::groups($buf) as [$s, $e]) { // rphf: on the repha, or on the first three glyphs
            $limit = self::at($buf, $s)['c'] === 'R' ? 1 : min(3, $e - $s);
            for ($k = $s; $k < ($s + $limit); $k++) {
                $buf[$k]['m']['rphf'] = true;
            }
        }
        $this->applyStage($this->gsub, $this->fsub, ['rphf'], $buf, ['rphf']);
        foreach (self::groups($buf) as [$s, $e]) { // record_rphf_use
            for ($k = $s; $k < $e && isset($buf[$k]) && ($buf[$k]['m']['rphf'] ?? false); $k++) {
                if ($buf[$k]['sub']) { // _hb_glyph_info_substituted
                    $buf[$k]['c'] = 'R';
                    break;
                }
            }
        }
        foreach ($buf as &$b) {
            $b['sub'] = false;
        }
        unset($b);
        $this->applyStage($this->gsub, $this->fsub, ['pref'], $buf, ['pref']);
        foreach (self::groups($buf) as [$s, $e]) { // record_pref_use
            for ($k = $s; $k < $e && isset($buf[$k]); $k++) {
                if ($buf[$k]['sub']) { // _hb_glyph_info_substituted
                    $buf[$k]['c'] = '0';
                    break;
                }
            }
        }
        $this->applyStage($this->gsub, $this->fsub, self::BASIC, $buf, self::BASIC);
        $this->sylZeroFree = false;
        // broken syllables: a dotted circle after a possible repha (cluster and features of the syllable's first glyph)
        if (isset($this->cmap[0x25CC]) && in_array('broken', $types, true)) {
            // syllables 1, 2, ... (0: before the first)
            $dcs = self::dottedCircleSyllables(array_slice($types, 1, null, true));
            $out = [];
            $last = 0;
            $cnt = count($buf);
            for ($i = 0; $i < $cnt;) {
                $cur = self::at($buf, $i);
                $sy = $cur['syl'];
                if ($sy !== $last && $sy !== 0 && ($types[$sy] ?? '') === 'broken' && isset($dcs[$sy - 1])) {
                    $last = $sy;
                    $dc = $cur;
                    $dc['u'] = 0x25CC;
                    $dc['g'] = $this->cmap[0x25CC] ?? self::missing();
                    $dc['c'] = 'B';
                    $dc['dc'] = true;
                    $dc['sub'] = false;
                    $dc['lig'] = false;
                    $dc['mult'] = false;
                    unset($dc['ligid'], $dc['ligcomp'], $dc['ligcomps'], $dc['gc']);
                    $this->initClass($dc);
                    while (isset($buf[$i]) && $buf[$i]['syl'] === $sy && $buf[$i]['c'] === 'R') {
                        $out[] = $buf[$i];
                        $i++;
                    }
                    $out[] = $dc;
                    continue;
                }
                $out[] = $cur;
                $i++;
            }
            $buf = $out;
        }
        // cluster merges that reach a syllable's edge continue into the neighbouring syllables, as HarfBuzz merges over
        // the whole buffer (as in the Indic and Southeast Asian shapers)
        $re = [];
        $pendingAfter = [];
        $this->edgeMerges = [];
        foreach (self::groups($buf) as [$s, $e]) {
            $sb = array_slice($buf, $s, $e - $s);
            $this->edgeMerges = $pendingAfter;
            $carry = $this->applyEdgeMergesAfter($sb);
            if (in_array(
                $types[self::at($sb, 0)['syl']] ?? self::missing(),
                ['virama_terminated', 'sakot_terminated', 'standard', 'symbol', 'broken'],
                true,
            )) {
                $this->reorderUse($sb);
            }
            $pendingAfter = array_merge(
                $carry,
                array_values(array_filter($this->edgeMerges, static fn(array $m): bool => $m[0] === 'after')),
            );
            $this->edgeMerges = array_values(array_filter(
                $this->edgeMerges,
                static fn(array $m): bool => $m[0] === 'before',
            ));
            $this->applyEdgeMergesBefore($re);
            foreach ($sb as $b) {
                $re[] = $b;
            }
        }
        $this->edgeMerges = [];
        $buf = $re;
        $tsyl = [];
        foreach (self::groups($buf) as [$s, $e]) {
            $tsyl[] = [$s, $e, $types[self::at($buf, $s)['syl']] ?? self::missing()];
        }
        $types = $tsyl;
        // topographical forms (joining by syllable), only when the font has these features
        if ($joining) {
            $this->applyStage($this->gsub, $this->fsub, self::TOPOGRAPHICAL, $buf);
        } elseif (array_intersect(self::TOPOGRAPHICAL, array_keys($this->fsub))) {
            $last = null;
            $lastStart = 0;
            foreach ($types as [$s, $e, $type]) {
                if ($type === 'hieroglyph' || $type === 'other') {
                    $last = null;
                    $lastStart = $s;
                    continue;
                }
                $join = $last === 'fina' || $last === 'isol';
                if ($join) {
                    $last = $last === 'fina' ? 'medi' : 'init';
                    for ($i = $lastStart; $i < $s; $i++) {
                        $this->setForm($buf[$i], $last);
                    }
                }
                $last = $join ? 'fina' : 'isol';
                for ($i = $s; $i < $e; $i++) {
                    $this->setForm($buf[$i], $last);
                }
                $lastStart = $s;
            }
            $this->applyStage($this->gsub, $this->fsub, self::TOPOGRAPHICAL, $buf);
        }
        $final = array_merge(self::OTHER, ['calt', 'clig', 'liga', 'rclt', 'rlig']);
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
        // zero mark widths (early); without GPOS (and no cross-stream kern) the mark keeps its place, forward direction
        // only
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
        $this->applyStage($this->gpos, $this->fpos, self::GPOS, $buf);
        // no kern table: this shaper has no fallback positioning (HarfBuzz 12.2.0)
        $this->propagateAttachments($buf);
        $this->hideDefaultIgnorables($buf);
        $r = [];
        foreach ($rtl ? array_reverse($buf) : $buf as $b) {
            $r[] = [$b['g'], $b['xo'], $b['yo'], $b['xa'], $b['cl']];
        }
        return ['upem' => $this->upem, 'glyphs' => $r];
    }

    // runs of glyphs with the same syllable number: [[start, end], ...]
    /**
     * @param list<Glyph> $buf
     * @return list<array{0: int, 1: int}>
     * @harfbuzz hb-ot-layout.hh _hb_next_syllable
     */
    private static function groups(array $buf): array
    {
        $g = [];
        $count = count($buf);
        for ($start = 0; $start < $count; $start = $end) { // foreach_syllable
            $end = self::nextSyllable($buf, $start);
            $g[] = [$start, $end];
        }
        return $g;
    }

    /**
     * @param Glyph $b
     * @harfbuzz -
     */
    private function setForm(array &$b, string $form): void
    {
        foreach (self::TOPOGRAPHICAL as $f) {
            unset($b['m'][$f]);
        }
        $b['m'][$form] = true;
    }

    /**
     * @param Glyph $b
     * @harfbuzz hb-ot-shaper-use.cc is_halant_use
     */
    private function isHalantUse(array $b): bool
    {
        return ($b['c'] === 'H' || $b['c'] === 'V' || $b['c'] === 'I') && !$b['lig'];
    }

    // HarfBuzz reorder_syllable_use: repha to the end of the base cluster, pre-base vowels to the start
    /**
     * @param list<Glyph> $sb
     * @harfbuzz hb-ot-shaper-use.cc reorder_syllable_use
     */
    private function reorderUse(array &$sb): void
    {
        $start = 0;
        $end = count($sb);
        // Move things forward.
        $first = $sb[$start] ?? null;
        if ($first !== null && $first['c'] === 'R' && ($end - $start) > 1) {
            // Got a repha.  Reorder it towards the end, but before the first post-base glyph.
            for ($i = $start + 1; $i < $end; $i++) {
                $g = self::at($sb, $i);
                $isPostBaseGlyph = str_contains(self::POST_BASE, $g['c']) || $this->isHalantUse($g);
                if ($isPostBaseGlyph || $i === ($end - 1)) {
                    // If we hit a post-base glyph, move before it; otherwise move to the end. Shift things in between
                    // backward.
                    if ($isPostBaseGlyph) {
                        $i--;
                    }
                    $this->mergeClusterRange($sb, $start, $i + 1);
                    self::moveGlyph($sb, $start, $i);
                    break;
                }
            }
        }
        // Move things back.
        $j = $start;
        for ($i = $start; $i < $end; $i++) {
            $g = self::at($sb, $i);
            if ($this->isHalantUse($g)) {
                // If we hit a halant, move after it; otherwise move to the beginning, and shift things in between
                // forward.
                $j = $i + 1;
            } elseif (
                ($g['c'] === '0' || $g['c'] === 'y') // VPre, VMPre
                // Only move the first component of a MultipleSubst.
                && $this->ligComp($g) === 0
                && $j < $i
            ) {
                $this->mergeClusterRange($sb, $j, $i + 1);
                self::moveGlyph($sb, $i, $j);
            }
        }
    }
}
