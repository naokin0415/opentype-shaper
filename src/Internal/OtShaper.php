<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/*
 * Parts of this file port the behavior of HarfBuzz (https://github.com/harfbuzz/harfbuzz), MIT ("Old MIT") license,
 * Copyright (c) the HarfBuzz authors. See LICENSE-HARFBUZZ.
 */
/**
 * OtShaper - OpenType shaping in pure PHP: HarfBuzz's default shaper and its pipeline, GSUB/GPOS lookups, the Thai and
 * Lao shaper; the base of the other shapers (IndicShaper, SeaShaper, UseShaper, ArabicShaper). No FFI, no extensions,
 * no external programs. Its parts are in files of their own (traits): OtShaperFontTables, OtShaperLayoutTables,
 * OtShaperMatching, OtShaperLookups, OtShaperNormalize, OtShaperFallback, OtShaperThaiHangul; its constants and state
 * stay here (PHP 8.1 has no constants in traits).
 *
 * shape($text) returns ['upem' => int, 'glyphs' => [[gid, x_offset, y_offset, x_advance, cluster(byte offset)], ...]]
 *
 * @phpstan-type Layout array{base: int, ll: int, scriptOffsets: array<string, int>, features: list<string>, tags: list<string>, isGpos: bool, sl: int, fl: int}
 * @phpstan-type Lookup array{flag: int, markSet: ?int, subs: list<array{0: int, 1: int}>, first: array<int, int>, reverse: bool}
 * @phpstan-type Glyph array{
 *     u: int, cl: int, g: int, xa: int, xo: int, yo: int, att: ?int, m: array<string, bool>,
 *     p: int, c: string, sub: bool, syl: int, mult: bool, lig: bool, cc?: int, u0?: int, catt?: ?int,
 *     hj?: string, act?: int, ligid?: int, ligbase?: bool, vsCf?: bool, stch?: string, ligcomps?: int, ligcomp?: int,
 *     gcLo?: bool, gc?: int, fcc?: int, cgjSkip?: bool, vg?: int, o?: int, mcomp?: int, mseq?: int, dc?: bool,
 *     spf?: int|string, noFb?: bool
 * }
 *     an entry of the buffer: character (u, its cluster cl), glyph (g), position (advance xa, offset xo yo, attachment
 *     att), features (m), the syllabic shapers' category (c), position (p) and syllable (syl), whether a lookup
 *     substituted (sub), ligated (lig) or multiplied (mult) the glyph, and the properties shapers and lookups set
 * @phpstan-type LookupFlags array{flag: int, markSet: ?int, ...}
 *     the lookup flag and mark filtering set, which decide the glyphs a lookup skips
 * @phpstan-type Extents array{0: int, 1: int, 2: int, 3: int}
 *     glyph extents: x bearing, y bearing, width, height (negative: downwards)
 * @phpstan-type ShapeResult array{upem: int, glyphs: list<array{0: int, 1: int, 2: int, 3: int, 4: int}>}
 *     shape(): units per em, and the glyphs as [gid, x offset, y offset, x advance, cluster]
 * @phpstan-type Matcher array{0: string, 1: int, 2: array<int, int>}
 *     a context rule's glyph test: kind ('cov', 'set', 'gid', 'bcls', 'icls', 'lcls'), value, resolved coverage ('set')
 * @phpstan-type Rule array{0: list<Matcher>, 1: list<Matcher>, 2: list<Matcher>, 3: int, 4: int, 5: ?array{0: ?array<int, int>, 1: ?array<int, int>, 2: ?array<int, int>}, 6?: array<int, int>}
 *     a (chained) context rule: backtrack, input after the first glyph, lookahead, lookup records offset and count,
 *     class definitions (format 2), first glyph coverage (format 3)
 *
 * @internal
 */
// a port of HarfBuzz's shaping state (font tables, plan, buffer flags): its properties belong together
// @mago-expect lint:too-many-properties
class OtShaper
{
    use OtShaperFontTables;
    use OtShaperLayoutTables;
    use OtShaperMatching;
    use OtShaperLookups;
    use OtShaperNormalize;
    use OtShaperFallback;
    use OtShaperThaiHangul;

    protected string $d = ''; // font data
    /** @var array<string, array{0: int, 1: int}> tag => [offset, length] */
    protected array $tables = [];
    public int $upem = 1000;
    protected int $numGlyphs = 0;
    protected bool $hadMark = false;
    /** @var ?list<string> the script's own tags when the default shaper is forced (shapeAsDefault) */
    protected ?array $forceScript = null;
    /** @var list<string> OpenType language tags of the text (setLanguage) */
    protected array $langTags = [];
    /** @var array<string, list<int>> lookups per script and language (scriptLookups) */
    protected array $layoutCache = [];
    protected ?string $scr = null; // script whose feature lookups the shaper has cached

    /**
     * HarfBuzz hb_ot_shaper_categorize: the script tag chosen from the font's GSUB (the script's own tags, then DFLT,
     * dflt, latn), or null when none is there. A font made for DFLT or latn (and, for Myanmar, for the
     * pre-specification 'mymr') is shaped with the default shaper, without the script's reordering.
     * @param list<string> $ownTags
     * @harfbuzz hb-ot-shaper.hh hb_ot_shaper_categorize
     */
    protected function chosenGsubScript(array $ownTags): ?string
    {
        foreach (array_merge($ownTags, ['DFLT', 'dflt', 'latn']) as $t) {
            if ($this->scriptOffset($this->gsub, $t) !== null) {
                return $t;
            }
        }
        return null;
    }

    /** The default shaper (OtShaper::shape) for a script whose font was made for DFLT or latn
     * (hb_ot_shaper_categorize).
     * $scriptTags are the script's own tags (hb_ot_tags_from_script_and_language), not the tag GSUB chose: GSUB and
     * GPOS each choose their script from them on their own (hb_ot_layout_table_select_script), so a font whose GSUB has
     * only DFLT and whose GPOS has the script's tag gets the script's positioning (Noto Sans Elymaic: 'dist' under
     * 'elym')
     * @param list<string> $scriptTags
     * @return ShapeResult
     * @harfbuzz hb-ot-shape.cc hb_ot_shape_internal
     */
    protected function shapeAsDefault(string $text, array $scriptTags): array
    {
        // normalization: the text had a mark before decomposition (HarfBuzz "all_simple" is false)
        $saved = [$this->manualZwj, $this->manualZwnj];
        $this->forceScript = $scriptTags;
        try {
            return OtShaper::shape($text);
        } finally {
            $this->forceScript = null;
            [$this->manualZwj, $this->manualZwnj] = $saved;
        }
    }

    /**
     * Code point => glyph id (format 4, or format 12 if present; a CmapRanges object for format 13)
     *
     * @var array<int, int>|CmapRanges
     */
    protected array|CmapRanges $cmap = [];
    /** @var array<int, int> gid => advance */
    protected array $adv = [];
    /** @var array<int, int> GDEF glyph class: 1 base, 2 ligature, 3 mark, 4 component */
    protected array $gclass = [];
    /** @var array<int, int> GDEF mark attachment class */
    protected array $markAttach = [];
    /** @var array<int, array<int, bool>> GDEF mark glyph sets: index => [gid => true] */
    protected array $markSets = [];
    /** @var ?Layout */
    protected ?array $gsub = null;

    /**
     * A buffer entry for a character at byte $cl of the text, before shaping
     *
     * @return Glyph
     * @harfbuzz -
     */
    protected static function rec(int $u, int $cl): array
    {
        return [
            'u' => $u,
            'cl' => $cl,
            'g' => 0,
            'xa' => 0,
            'xo' => 0,
            'yo' => 0,
            'att' => null,
            'm' => [],
            'p' => 0,
            'c' => '',
            'sub' => false,
            'syl' => 0,
            'mult' => false,
            'lig' => false,
        ];
    }

    /**
     * Drops GSUB (first) or GPOS after reading it failed; false if neither is left (HarfBuzz: a table failing sanitize
     * is empty)
     *
     * @harfbuzz -
     */
    public function dropBrokenLayoutTable(): bool
    {
        $this->coverageCache = [];
        $this->classCache = [];
        $this->lookupCache = [];
        $this->rulesCache = [];
        $this->layoutCache = [];
        $this->scr = null; // the plan is made again without the table
        if ($this->gsub !== null) {
            $this->gsub = null;
            return true;
        }
        if ($this->gpos !== null) {
            $this->gpos = null;
            return true;
        }
        return false;
    }

    /** @var ?Layout */
    protected ?array $gpos = null;
    /** @var array<int, array<int, int>> Coverage tables by offset: glyph => coverage index */
    protected array $coverageCache = [];
    /** @var array<int, array<int, int>> ClassDef tables by offset: glyph => class */
    protected array $classCache = [];
    /** @var array<string, Lookup> lookups by table ('S' GSUB, 'P' GPOS) and index (or id of a synthesized lookup) */
    protected array $lookupCache = [];
    /** @var array<string, ?list<Rule>> context rules by subtable and first glyph (see contextRules()) */
    protected array $rulesCache = [];

    /** Serial numbers of multiple substitutions and ligatures (HarfBuzz _hb_allocate_lig_id), across shapers */
    protected static int $mseq = 0;
    protected static int $ligSeq = 0;

    /** Shaping right to left (ArabicShaper): cursive attachment and attachment offsets follow the direction */
    protected bool $rtl = false;

    const GSUB_FEATURES = ['ccmp', 'locl', 'rlig', 'liga', 'clig', 'calt', 'rclt', 'rvrn'];
    const GPOS_FEATURES = ['kern', 'mark', 'mkmk', 'dist', 'curs', 'abvm', 'blwm'];

    /**
     * @harfbuzz -
     */
    public function __construct(string $path)
    {
        [$file, $index] = self::splitFontPath($path);
        $data = is_file($file) && is_readable($file) ? Files::read($file) : null;
        if ($data === null || strlen($data) < 12) {
            throw new \RuntimeException("cannot read font: {$path}");
        }
        $this->d = $data;
        // a font collection (TTC, OTC): the table directory of font $index (table offsets are from the start of the
        // file)
        $dir = 0;
        if (substr($this->d, 0, 4) === 'ttcf') {
            $count = $this->u32(8);
            if ($index >= $count) {
                throw new \RuntimeException("font {$index} not in the collection ({$count} fonts): {$file}");
            }
            $dir = $this->u32(12 + (4 * $index));
            if (($dir + 12) > strlen($this->d)) {
                self::corrupt();
            }
        } elseif ($index !== 0) {
            throw new \RuntimeException("not a font collection: {$file}");
        }
        $n = $this->u16($dir + 4);
        for ($i = 0; $i < $n; $i++) {
            $r = $dir + 12 + (16 * $i);
            $this->tables[substr($this->d, $r, 4)] = [$this->u32($r + 8), $this->u32($r + 12)];
        }
        $this->upem = $this->u16($this->t('head') + 18);
        $this->numGlyphs = $this->u16($this->t('maxp') + 4);
        $this->readCmap();
        $this->readHmtx();
        if (isset($this->tables['GDEF'])) {
            $this->readGdef();
        }
        $this->hasClasses = $this->gclass !== [];
        if (isset($this->tables['GSUB'])) {
            $this->gsub = $this->readLayout('GSUB', self::GSUB_FEATURES);
        }
        if (isset($this->tables['GPOS'])) {
            $this->gpos = $this->readLayout('GPOS', self::GPOS_FEATURES);
        }
    }

    /**
     * 'file.ttc#2' (font 2 of a collection) as ['file.ttc', 2]; a path that is a file stays whole
     *
     * @return array{0: string, 1: int}
     * @harfbuzz -
     */
    public static function splitFontPath(string $path): array
    {
        $m = [];
        if (!is_file($path) && preg_match('/^(.+)#(\d+)$/', $path, $m) === 1) {
            return [$m[1] ?? '', (int) ($m[2] ?? 0)];
        }
        return [$path, 0];
    }

    // ---------------------------------------------------------------- binary helpers
    /**
     * @harfbuzz -
     */
    protected function t(string $tag): int
    {
        if (!isset($this->tables[$tag])) {
            throw new \RuntimeException("missing table {$tag}");
        }
        return (int) $this->tables[$tag][0];
    }

    // Reads outside the font data (truncated or corrupt fonts) throw instead of returning garbage
    /**
     * @harfbuzz -
     */
    protected static function corrupt(): never
    {
        throw new \RuntimeException('truncated or corrupt font data');
    }

    /**
     * Moves the glyph at $from to $to (an index of the buffer without it)
     *
     * @param list<Glyph> $buf
     * @harfbuzz -
     */
    protected static function moveGlyph(array &$buf, int $from, int $to): void
    {
        $g = $buf[$from] ?? self::missing();
        array_splice($buf, $from, 1);
        array_splice($buf, $to, 0, [$g]);
    }

    /**
     * Set the position of the glyph at $i: HarfBuzz's `info[i].*_position() = p`
     *
     * @param list<Glyph> $buf
     * @harfbuzz -
     */
    protected static function setPos(array &$buf, int $i, int $p): void
    {
        $g = $buf[$i] ?? self::missing();
        $g['p'] = $p;
        $buf[$i] = $g;
    }

    /**
     * The glyph at $i, an index the code has bounded (missing() if it is not there)
     *
     * @param list<Glyph> $buf
     * @return Glyph
     * @harfbuzz -
     */
    protected static function at(array $buf, int $i): array
    {
        return $buf[$i] ?? self::missing();
    }

    /**
     * Glyphs to move past after a lookup applied ($adv: what it returned; 0: the glyph was deleted, stay)
     *
     * @harfbuzz -
     */
    protected static function stepAfter(int $adv): int
    {
        return $adv === 0 ? 0 : max(1, $adv);
    }

    /**
     * The start of the syllable after the one at $start
     *
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-layout.hh _hb_next_syllable
     */
    protected static function nextSyllable(array $buf, int $start): int
    {
        $count = count($buf);
        $syllable = self::at($buf, $start)['syl'];
        do {
            $start++;
        } while ($start < $count && $syllable === self::at($buf, $start)['syl']);
        return $start;
    }

    /**
     * An index the code has already bounded was not in the array (unreachable unless the code is wrong)
     *
     * @harfbuzz -
     */
    protected static function missing(): never
    {
        throw new \LogicException('internal error: index out of range');
    }

    /**
     * @harfbuzz -
     */
    protected function u8(int $o): int
    {
        if ($o < 0) {
            self::corrupt();
        }
        return ord($this->d[$o] ?? self::corrupt());
    }

    /**
     * @harfbuzz -
     */
    protected function u16(int $o): int
    {
        if ($o < 0 || !isset($this->d[$o + 1])) {
            self::corrupt();
        }
        return (ord($this->d[$o]) << 8) | ord($this->d[$o + 1]);
    }

    /**
     * @harfbuzz -
     */
    protected function s16(int $o): int
    {
        $v = $this->u16($o);
        return $v >= 0x8000 ? $v - 0x1_0000 : $v;
    }

    /**
     * @harfbuzz -
     */
    protected function u32(int $o): int
    {
        if ($o < 0 || !isset($this->d[$o + 3])) {
            self::corrupt();
        }
        return (int) unpack('N', substr($this->d, $o, 4))[1];
    }

    // ---------------------------------------------------------------- the font's tables (read in OtShaperFontTables)
    // cmap format 14 (Unicode variation sequences): [selector => ['def' => [[first, last], ...], 'map' => [cp => gid]]]
    /**
     * Variation selector => its default ranges and its glyph map (cmap format 14)
     *
     * @var array<int, array{def: list<array{0: int, 1: int}>, map: array<int, int>}>
     */
    protected array $uvs = [];

    // Nominal glyph of a buffer entry: a variation glyph, the cmap glyph, or HarfBuzz's fallbacks for characters the
    // font lacks: Unicode spaces use the space glyph (their advance is set by fallbackSpaceAdvance), U+2011 uses U+2010
    const SPACE_FALLBACK = [
        0x00A0 => 'space',
        0x2000 => 2,
        0x2001 => 1,
        0x2002 => 2,
        0x2003 => 1,
        0x2004 => 3,
        0x2005 => 4,
        0x2006 => 6,
        0x2007 => 'figure',
        0x2008 => 'punct',
        0x2009 => 5,
        0x200A => 16,
        0x202F => 'narrow',
        0x205F => 'em418',
        0x3000 => 1,
    ];

    // ---------------------------------------------------------------- glyphs, their classes, features
    protected bool $hasClasses = false;

    // Glyph class (1 base, 2 ligature, 3 mark, 4 component) of a buffer entry: from GDEF, or synthesized when the font
    // has no GDEF glyph class definition (HarfBuzz: non-spacing marks are marks, everything else base; ligatures become
    // ligatures)
    /**
     * @param Glyph $e
     * @harfbuzz hb-ot-layout.cc _hb_ot_layout_set_glyph_props
     */
    protected function cls(array $e): int
    {
        // a dotted circle inserted by a shaper has no glyph class until a substitution replaces it (HarfBuzz sets the
        // glyph properties from GDEF before the shapers insert it, and again on each substitution)
        if (($e['dc'] ?? false) && !$e['sub']) {
            return 0;
        }
        return $this->hasClasses ? $this->gclass[$e['g']] ?? 0 : $e['gc'] ?? 1;
    }

    /**
     * @harfbuzz -
     */
    protected static function isMn(int $u): bool
    {
        /** @var array<int, bool> $c */
        static $c = [];
        return $c[$u] ??= \OpenTypeShaper\Unicode::gc($u) === 'Mn';
    }

    /**
     * An entry of the buffer given its glyph (the font's cmap, glyphOf()), its glyph class (initClass()) and no
     * position yet: done once for the whole buffer, before the lookups, by every shaper, as HarfBuzz maps the glyphs,
     * synthesizes their classes and clears the positions in its one pipeline
     *
     * @param Glyph $b
     * @harfbuzz hb-ot-shape.cc hb_ot_map_glyphs_fast
     * @harfbuzz hb-buffer.cc hb_buffer_t::clear_positions
     */
    protected function mapGlyph(array &$b): void
    {
        $b['g'] = $this->glyphOf($b);
        $this->initClass($b);
        $b['xa'] = 0;
        $b['xo'] = 0;
        $b['yo'] = 0;
        $b['att'] = null;
    }

    /**
     * @param Glyph $e
     * @harfbuzz hb-ot-shape.cc hb_synthesize_glyph_classes
     */
    protected function initClass(array &$e): void
    {
        // HarfBuzz hb_synthesize_glyph_classes: a nonspacing mark that is not default-ignorable (Mongolian free
        // variation selectors, CGJ and variation selectors are base glyphs); Unicode properties of the original
        // character
        $u = $e['u0'] ?? $e['u'];
        if (!$this->hasClasses) {
            $e['gc'] = !($e['vsCf'] ?? false) && static::isMn($u) && !self::isDefaultIgnorable($u) ? 3 : 1;
        }
    }

    // HarfBuzz 12.2.0: the kern table only for shapers with fallback positioning (default, Arabic, Hebrew, Hangul)
    protected bool $kernApplies = true;
    protected bool $sylLimit = false; // per-syllable lookups: matching does not cross syllables
    // USE: glyphs outside any syllable (syllable 0) may match into the next one, as in HarfBuzz
    protected bool $sylZeroFree = false;

    // Default-ignorable characters left after GSUB (ZWJ, ZWNJ, CGJ, soft hyphen, variation selectors, ...) are drawn as
    // the space glyph with no advance or offset, as HarfBuzz does (hb_ot_hide_default_ignorables)
    /**
     * @harfbuzz hb-unicode.hh hb_unicode_funcs_t::is_default_ignorable
     */
    protected static function isDefaultIgnorable(int $u): bool
    {
        // HarfBuzz is_default_ignorable: not the Hangul fillers (U+115F, U+1160, U+3164, U+FFA0, spacing glyphs in
        // fonts), U+180F or U+1BCA0..1BCA3
        return (
            $u === 0x00AD
            || $u === 0x034F
            || $u === 0x061C
            || $u >= 0x17B4
            && $u <= 0x17B5
            || $u >= 0x180B
            && $u <= 0x180E
            || $u >= 0x200B
            && $u <= 0x200F
            || $u >= 0x202A
            && $u <= 0x202E
            || $u >= 0x2060
            && $u <= 0x206F
            || $u >= 0xFE00
            && $u <= 0xFE0F
            || $u === 0xFEFF
            || $u >= 0xFFF0
            && $u <= 0xFFF8
            || $u >= 0x1_D173
            && $u <= 0x1_D17A
            || $u >= 0xE_0000
            && $u <= 0xE_0FFF
        );
    }

    // HarfBuzz skipping_iterator_t. A glyph is skipped when the lookup flags ignore it ("skip yes"), or, for
    // default-ignorable characters, when joiners are ignored here; hidden ones (CGJ, Mongolian FVS, tags) only in GPOS
    // (HarfBuzz ignore_hidden) ("skip maybe": still used if it matches explicitly). Input glyphs must have the feature
    // enabled; context glyphs (backtrack, lookahead) need not.
    // GSUB input: ZWJ skipped for auto-ZWJ features; ZWNJ never. Context: ZWJ always, ZWNJ for auto-ZWNJ features.
    // GPOS: both.
    protected ?CffExtents $cffExt = null;
    protected bool $gposDisabled = false; // HarfBuzz disable_gpos (a shaper's gpos_tag not chosen)
    /** @var array<string, bool> features of the lookup being applied */
    protected array $curTags = [];
    protected bool $autoZwj = true;
    protected bool $autoZwnj = true;
    protected bool $inGpos = false;
    /** @var list<string> */
    protected array $manualZwj = [];
    /** @var list<string> */
    protected array $manualZwnj = [];

    /**
     * HarfBuzz hb_set_fractions (hb-ot-shape.cc): digits before a FRACTION SLASH get numr and frac, the slash frac,
     * digits after it frac and dnom
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-shape.cc hb_ot_shape_setup_masks_fraction
     */
    protected function setFractions(array &$buf, bool $rtl = false): void
    {
        // HarfBuzz: swapped backward
        [$pre, $post] = $rtl ? [['frac', 'dnom'], ['numr', 'frac']] : [['numr', 'frac'], ['frac', 'dnom']];
        $n = count($buf);
        $nd = static fn(int $k): bool => \OpenTypeShaper\Unicode::gc(($buf[$k] ?? self::missing())['u']) === 'Nd';
        for ($i = 0; $i < $n; $i++) {
            if (($buf[$i] ?? self::missing())['u'] !== 0x2044) {
                continue;
            }
            $s = $i;
            $e = $i + 1;
            while ($s > 0 && $nd($s - 1)) {
                $s--;
            }
            while ($e < $n && $nd($e)) {
                $e++;
            }
            if ($s === $i || $e === ($i + 1)) {
                continue;
            }
            for ($k = $s; $k < $i && isset($buf[$k]); $k++) {
                foreach ($pre as $tg) {
                    $buf[$k]['m'][$tg] = true;
                }
            }
            $buf[$i]['m']['frac'] = true;
            for ($k = $i + 1; $k < $e && isset($buf[$k]); $k++) {
                foreach ($post as $tg) {
                    $buf[$k]['m'][$tg] = true;
                }
            }
            $i = $e - 1;
        }
    }

    /**
     * The stages HarfBuzz puts before every shaper's own (hb_ot_shape_collect_features): rvrn and the required feature
     * (stage 0), then ltra/ltrm (left to right) and fractions. $fsub: the GSUB feature lookups of the chosen script.
     * @param list<Glyph> $buf
     * @param array<string, list<int>> $fsub
     * @return list<string>
     * @harfbuzz hb-ot-shape.cc hb_ot_shape_collect_features
     */
    protected function preShaperStages(array &$buf, array $fsub, bool $rtl = false, bool $ownStage = true): array
    {
        foreach ($buf as &$b) {
            $b['m']['*req'] = true;
            $b['m']['rvrn'] = true;
            if (!$rtl) {
                $b['m']['ltra'] = true;
                $b['m']['ltrm'] = true;
            }
        }
        unset($b);
        if (isset($fsub['frac']) || isset($fsub['numr'], $fsub['dnom'])) {
            $this->setFractions($buf, $rtl);
        }
        $this->applyStage($this->gsub, $fsub, ['*req', 'rvrn'], $buf);
        $stage1 = $rtl ? ['frac', 'numr', 'dnom'] : ['ltra', 'ltrm', 'frac', 'numr', 'dnom'];
        // a shaper that starts with a pause (Indic, Khmer, Myanmar, USE) leaves these in a stage of their own; the
        // default, Hebrew and Arabic shapers add their first features to the same stage, so they get the tags back to
        // merge
        if ($ownStage) {
            $this->applyStage($this->gsub, $fsub, $stage1, $buf);
            return [];
        }
        return $stage1;
    }

    /** @var array<int, ?array{0: int, 1: int, 2: int, 3: int}> glyph extents by glyph (glyphExtents()), per instance */
    protected array $extentsMemo = [];

    /**
     * Would HarfBuzz shape this text with its default shaper (hb_ot_shaper_categorize)? Not the scripts listed, which
     * have shapers of their own: Thai, Lao and Hangul are shaped here with HarfBuzz's Thai and Hangul shapers; Indic,
     * Myanmar and USE scripts reach this shaper only through shapeAsDefault() (the GSUB script chosen is DFLT or latn,
     * mymr for Myanmar), which is HarfBuzz's default shaper.
     */
    const HB_SPECIFIC_SHAPER_SCRIPTS = [
        'Thai',
        'Lao',
        'Hangul',
        'Khmer',
        'Myanmar',
        'Bengali',
        'Devanagari',
        'Gujarati',
        'Gurmukhi',
        'Kannada',
        'Malayalam',
        'Oriya',
        'Tamil',
        'Telugu',
        'Tibetan',
        'Mongolian',
        'Sinhala',
        'Buhid',
        'Hanunoo',
        'Tagalog',
        'Tagbanwa',
        'Limbu',
        'Tai_Le',
        'Buginese',
        'Kharoshthi',
        'Syloti_Nagri',
        'Tifinagh',
        'Balinese',
        'Nko',
        'Phags_Pa',
        'Cham',
        'Kayah_Li',
        'Lepcha',
        'Rejang',
        'Saurashtra',
        'Sundanese',
        'Egyptian_Hieroglyphs',
        'Javanese',
        'Kaithi',
        'Meetei_Mayek',
        'Tai_Tham',
        'Tai_Viet',
        'Batak',
        'Brahmi',
        'Mandaic',
        'Chakma',
        'Miao',
        'Sharada',
        'Takri',
        'Duployan',
        'Grantha',
        'Khojki',
        'Khudawadi',
        'Mahajani',
        'Manichaean',
        'Modi',
        'Pahawh_Hmong',
        'Psalter_Pahlavi',
        'Siddham',
        'Tirhuta',
        'Ahom',
        'Multani',
        'Adlam',
        'Bhaiksuki',
        'Marchen',
        'Newa',
        'Masaram_Gondi',
        'Soyombo',
        'Zanabazar_Square',
        'Dogra',
        'Gunjala_Gondi',
        'Hanifi_Rohingya',
        'Makasar',
        'Medefaidrin',
        'Old_Sogdian',
        'Sogdian',
        'Elymaic',
        'Nandinagari',
        'Nyiakeng_Puachue_Hmong',
        'Wancho',
        'Chorasmian',
        'Dives_Akuru',
        'Khitan_Small_Script',
        'Yezidi',
        'Cypro_Minoan',
        'Old_Uyghur',
        'Tangsa',
        'Toto',
        'Vithkuqi',
        'Kawi',
        'Nag_Mundari',
    ];

    /**
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-shaper.hh hb_ot_shaper_categorize
     */
    protected function hbDefaultShaper(array $buf): bool
    {
        if ($this->forceScript !== null) {
            // shapeAsDefault: HarfBuzz's default shaper for this font
            return true;
        }
        $u = null;
        foreach ($buf as $b) {
            $sc = \OpenTypeShaper\Unicode::script($b['u']);
            if (!in_array($sc, ['Common', 'Inherited', 'Unknown'], true)) {
                $u = $sc;
                break;
            }
        }
        return $u === null || !in_array($u, self::HB_SPECIFIC_SHAPER_SCRIPTS, true);
    }

    /** MacRoman bytes 0x80..0xFF (HarfBuzz 12 unicode_to_macroman: the character at index i is byte 0x80 + i) */
    const MACROMAN = [
        0x00C4,
        0x00C5,
        0x00C7,
        0x00C9,
        0x00D1,
        0x00D6,
        0x00DC,
        0x00E1,
        0x00E0,
        0x00E2,
        0x00E4,
        0x00E3,
        0x00E5,
        0x00E7,
        0x00E9,
        0x00E8,
        0x00EA,
        0x00EB,
        0x00ED,
        0x00EC,
        0x00EE,
        0x00EF,
        0x00F1,
        0x00F3,
        0x00F2,
        0x00F4,
        0x00F6,
        0x00F5,
        0x00FA,
        0x00F9,
        0x00FB,
        0x00FC,
        0x2020,
        0x00B0,
        0x00A2,
        0x00A3,
        0x00A7,
        0x2022,
        0x00B6,
        0x00DF,
        0x00AE,
        0x00A9,
        0x2122,
        0x00B4,
        0x00A8,
        0x2260,
        0x00C6,
        0x00D8,
        0x221E,
        0x00B1,
        0x2264,
        0x2265,
        0x00A5,
        0x00B5,
        0x2202,
        0x2211,
        0x220F,
        0x03C0,
        0x222B,
        0x00AA,
        0x00BA,
        0x03A9,
        0x00E6,
        0x00F8,
        0x00BF,
        0x00A1,
        0x00AC,
        0x221A,
        0x0192,
        0x2248,
        0x2206,
        0x00AB,
        0x00BB,
        0x2026,
        0x00A0,
        0x00C0,
        0x00C3,
        0x00D5,
        0x0152,
        0x0153,
        0x2013,
        0x2014,
        0x201C,
        0x201D,
        0x2018,
        0x2019,
        0x00F7,
        0x25CA,
        0x00FF,
        0x0178,
        0x2044,
        0x20AC,
        0x2039,
        0x203A,
        0xFB01,
        0xFB02,
        0x2021,
        0x00B7,
        0x201A,
        0x201E,
        0x2030,
        0x00C2,
        0x00CA,
        0x00C1,
        0x00CB,
        0x00C8,
        0x00CD,
        0x00CE,
        0x00CF,
        0x00CC,
        0x00D3,
        0x00D4,
        0xF8FF,
        0x00D2,
        0x00DA,
        0x00DB,
        0x00D9,
        0x0131,
        0x02C6,
        0x02DC,
        0x00AF,
        0x02D8,
        0x02D9,
        0x02DA,
        0x00B8,
        0x02DD,
        0x02DB,
        0x02C7,
    ];

    // ---------------------------------------------------------------- shaping
    /**
     * @return ShapeResult
     * @harfbuzz hb-ot-shape.cc hb_ot_shape_internal
     */
    public function shape(string $text): array
    {
        $this->manualZwj = []; // Thai, Lao: joiners handled automatically, except by 'mark' and 'mkmk'
        $this->manualZwnj = [];
        $buf = [];
        foreach (\OpenTypeShaper\Unicode::codepoints($text) as [$u, $byte]) {
            $buf[] = self::rec($u, $byte);
        }
        $this->formClusters($buf);
        // HarfBuzz's Thai shaper (SARA AM, PUA fallback) only for text whose script is Thai or Lao, not for Thai
        // letters in text that starts with another script (the default shaper then)
        $fs = null;
        foreach ($buf as $x) {
            $sc = \OpenTypeShaper\Unicode::script($x['u']);
            if (!in_array($sc, ['Common', 'Inherited', 'Unknown'], true)) {
                $fs = $sc;
                break;
            }
        }
        if ($this->forceScript === null && ($fs === 'Thai' || $fs === 'Lao')) {
            $this->thaiPreprocess($buf);
        }
        $hangul = $this->forceScript === null && $fs === 'Hangul'; // HarfBuzz's Hangul shaper
        if ($hangul) {
            $buf = $this->hangulPreprocess($buf);
        }
        // normalization (HarfBuzz mode "composed diacritics"): characters the font lacks are decomposed (shortest),
        // marks are reordered, then marks recompose with their starter when the font has the composed character
        // HarfBuzz all_simple: false only with a mark after the first character (the search for marks starts at the
        // second)
        $this->hadMark = false;
        foreach ($buf as $k => $b) {
            if ($k > 0 && self::isUnicodeMark($b['u'])) {
                $this->hadMark = true;
                break;
            }
        }
        // Hangul: normalization mode "none" (always the shortest decomposition)
        $buf = $this->decomposeClusters($buf, $hangul);
        // HarfBuzz's modified combining classes in the default shaper's normalization (Arabic and Hebrew marks
        // without a letter before them, which have no script of their own, are shaped here)
        $mcc = self::hbMcc(...); // with HarfBuzz's three exceptions (U+0F39, U+0FC6, U+1A60)
        $this->sortMarks($buf, $mcc);
        // HarfBuzz reorders and recomposes only when the text had a mark before decomposition ("all_simple")
        // a CGJ is skippable if it did not prevent reordering, judged on the decomposed text, before recomposition
        // (HarfBuzz: in its reordering step): a recomposed base before the CGJ has class 0 and would wrongly make it
        // skippable
        $this->markSkippableCgj($buf, $mcc);
        if ($this->hadMark && !$hangul) {
            $buf = $this->recompose(
                $buf,
                static fn(int $a, int $b): ?int => self::norm()['comp']["{$a},{$b}"] ?? null,
                $mcc,
                self::isUnicodeMark(...),
            );
        }
        $this->applyVariationSequences($buf);
        foreach ($buf as &$b) {
            $this->mapGlyph($b);
        }
        unset($b);
        $scripts = $this->forceScript ?? [$this->scriptOf($buf)];
        // HarfBuzz's default shaper: the script's features (or DFLT, dflt, latn), in stages, each glyph with the
        // features that apply to it (hb_ot_shape_collect_features, hb_ot_map: rvrn and the required feature first, then
        // the rest)
        $fsub = $this->pickScriptFeatures($this->gsub, $scripts);
        $fpos = $this->pickScriptFeatures($this->gpos, $scripts);
        $global = ['*req', 'rvrn', 'ltra', 'ltrm', 'ccmp', 'locl', 'rlig', 'calt', 'clig', 'liga', 'rclt'];
        if ($hangul) {
            // HarfBuzz override_features_hangul
            $global = array_values(array_diff($global, ['calt']));
        }
        foreach ($buf as &$b) {
            foreach ($global as $tag) {
                $b['m'][$tag] = true;
            }
            $hj = $b['hj'] ?? '';
            if ($hj !== '') {
                $b['m'][$hj] = true;
            }
        }
        unset($b);
        if (isset($fsub['frac']) || isset($fsub['numr'], $fsub['dnom'])) {
            $this->setFractions($buf);
        }
        $this->manualZwj = [];
        $this->manualZwnj = [];
        $this->applyStage($this->gsub, $fsub, ['*req', 'rvrn'], $buf);
        $this->applyStage(
            $this->gsub,
            $fsub,
            $hangul
                ? [
                    'ltra',
                    'ltrm',
                    'frac',
                    'numr',
                    'dnom',
                    'ljmo',
                    'vjmo',
                    'tjmo',
                    'ccmp',
                    'locl',
                    'rlig',
                    'clig',
                    'liga',
                    'rclt',
                ]
                : ['ltra', 'ltrm', 'frac', 'numr', 'dnom', 'ccmp', 'locl', 'rlig', 'calt', 'clig', 'liga', 'rclt'],
            $buf,
        );
        foreach ($buf as &$b) {
            $b['xa'] = $this->adv[$b['g']] ?? 0;
            $this->fallbackSpaceAdvance($b);
            foreach (self::GPOS_FEATURES as $tag) {
                $b['m'][$tag] = true;
            }
            $b['m']['*req'] = true;
        }
        unset($b);
        $this->manualZwj = ['mark', 'mkmk']; // F_GLOBAL_MANUAL_JOINERS
        $this->manualZwnj = $this->manualZwj;
        $this->applyStage($this->gpos, $fpos, array_merge(['*req'], self::GPOS_FEATURES), $buf);
        // Thai and Lao (HarfBuzz's Thai shaper) have no fallback positioning
        $this->kernApplies = $hangul || $this->hbDefaultShaper($buf);
        $this->applyKernTable($buf, $fpos);
        $this->manualZwj = [];
        $this->manualZwnj = [];
        // zero mark advances (by GDEF, late), then resolve attachment offsets
        // HarfBuzz adjust_mark_positioning_when_zeroing: without GPOS (and no 'kern' table), the mark keeps its place
        $adjust = $this->adjustMarksWhenZeroing();
        if (!$hangul) {
            foreach ($buf as &$b) {
                if ($this->cls($b) === 3) {
                    if ($adjust) {
                        $b['xo'] -= $b['xa'];
                    }
                    $b['xa'] = 0;
                }
            }
        }
        unset($b); // Hangul: marks keep their widths
        $this->propagateAttachments($buf);
        if ($hangul || $this->hbDefaultShaper($buf)) {
            // only HarfBuzz's default shaper has fallback_position here
            $this->maybeFallbackMarks($buf, false);
        }
        $this->hideDefaultIgnorables($buf);
        $out = [];
        foreach ($buf as $b) {
            $out[] = [$b['g'], $b['xo'], $b['yo'], $b['xa'], $b['cl']];
        }
        return ['upem' => $this->upem, 'glyphs' => $out];
    }

    /**
     * hb_buffer_t::merge_clusters on the input $in[$s..$e) (with the output $out before it): one cluster, the lowest
     *
     * @param list<Glyph> $in
     * @param list<Glyph> $out
     * @harfbuzz hb-buffer.hh hb_buffer_t::merge_clusters
     */
    protected static function mergeInClusters(array &$in, array &$out, int $idx, int $s, int $e): void
    {
        if (($e - $s) < 2) {
            return;
        }
        $n = count($in);
        $cl = ($in[$s] ?? self::missing())['cl'];
        for ($k = $s + 1; $k < $e; $k++) {
            $cl = min($cl, ($in[$k] ?? self::missing())['cl']);
        }
        while ($e < $n && ($in[$e - 1] ?? self::missing())['cl'] === ($in[$e] ?? self::missing())['cl']) {
            $e++;
        }
        while ($s > $idx && ($in[$s - 1] ?? self::missing())['cl'] === ($in[$s] ?? self::missing())['cl']) {
            $s--;
        }
        if ($s === $idx) {
            $first = ($in[$s] ?? self::missing())['cl'];
            for ($k = count($out) - 1; isset($out[$k]) && $out[$k]['cl'] === $first; $k--) {
                $out[$k]['cl'] = $cl;
            }
        }
        for ($k = $s; $k < $e && isset($in[$k]); $k++) {
            $in[$k]['cl'] = $cl;
        }
    }

    /**
     * hb_buffer_t::replace_glyphs: $numIn characters of the input at $idx become $chars in the output; the new
     * characters keep the Unicode properties of the replaced one ('u0'), so a dotted circle after a tone mark sorts
     * with the tone mark's combining class
     *
     * @param list<Glyph> $in
     * @param list<Glyph> $out
     * @param list<int> $chars
     * @harfbuzz hb-buffer.hh hb_buffer_t::replace_glyphs
     */
    protected static function replaceGlyphs(array &$in, array &$out, int &$idx, int $numIn, array $chars): void
    {
        self::mergeInClusters($in, $out, $idx, $idx, $idx + $numIn);
        $orig = $in[$idx] ?? self::missing();
        foreach ($chars as $c) {
            $x = $orig;
            $x['u0'] = $orig['u0'] ?? $orig['u'];
            $x['u'] = $c;
            unset($x['hj']);
            if ($x['u0'] === $c) {
                unset($x['u0']);
            }
            $out[] = $x;
        }
        $idx += $numIn;
    }

    /**
     * OpenType script tag of the text, as HarfBuzz chooses it: the script of the first character with one (not Common
     * or Inherited), as its tag (hb_ot_tags_from_script: Hiragana and Katakana 'kana', Lao 'lao '...).
     */
    const SCRIPT_TAGS = [
        'Thai' => 'thai',
        'Lao' => 'lao',
        'Latin' => 'latn',
        'Greek' => 'grek',
        'Cyrillic' => 'cyrl',
        'Armenian' => 'armn',
        'Georgian' => 'geor',
        'Han' => 'hani',
        'Hiragana' => 'kana',
        'Katakana' => 'kana',
        'Bopomofo' => 'bopo',
        'Ethiopic' => 'ethi',
        'Cherokee' => 'cher',
        'Canadian_Aboriginal' => 'cans',
    ];

    /**
     * @param list<Glyph> $buf
     * @harfbuzz -
     */
    protected function scriptOf(array $buf): string
    {
        // the script of the first character with one (HarfBuzz guess_segment_properties), among the characters of the
        // first 64 bytes of the text (and the one that crosses them)
        $name = 'Common';
        $bytes = 0;
        foreach ($buf as $b) {
            $s = \OpenTypeShaper\Unicode::script($b['u']);
            if ($s !== 'Common' && $s !== 'Inherited' && $s !== 'Unknown') {
                $name = $s;
                break;
            }
            $bytes += strlen(mb_chr($b['u'], 'UTF-8'));
            if ($bytes > 64) {
                break;
            }
        }
        return self::SCRIPT_TAGS[$name] ?? UseShaper::scripts()['tags'][$name] ?? 'DFLT';
    }

    /**
     * The first character of the text whose script is not Common or Inherited (HarfBuzz guesses the script of the text
     * from it: hb_buffer_guess_segment_properties), or null. Unassigned characters (script Unknown) do not count, as in
     * HarfBuzz.
     * @harfbuzz hb-buffer.cc hb_buffer_t::guess_segment_properties
     */
    public static function firstScriptedChar(string $text): ?int
    {
        foreach (\OpenTypeShaper\Unicode::codepoints($text) as [$u]) {
            $s = \OpenTypeShaper\Unicode::script($u);
            if ($s !== 'Common' && $s !== 'Inherited' && $s !== 'Unknown') {
                return $u;
            }
        }
        return null;
    }

    /**
     * Script key of a character by its Unicode script (the bundled Unicode 17.0 data, Unicode::script()), for the 16
     * scripts listed: 'deva', ..., or null
     * @harfbuzz -
     */
    public static function scriptKeyOf(int $u): ?string
    {
        static $names = [
            'Devanagari' => 'deva',
            'Bengali' => 'beng',
            'Gurmukhi' => 'guru',
            'Gujarati' => 'gujr',
            'Oriya' => 'orya',
            'Tamil' => 'taml',
            'Telugu' => 'telu',
            'Kannada' => 'knda',
            'Malayalam' => 'mlym',
            'Sinhala' => 'sinh',
            'Tibetan' => 'tibt',
            'Khmer' => 'khmr',
            'Myanmar' => 'mymr',
            'Thai' => 'thai',
            'Lao' => 'lao',
            'Meetei_Mayek' => 'mtei',
        ];
        return $names[\OpenTypeShaper\Unicode::script($u)] ?? null;
    }

    // Marks and ZWJ join the cluster of the preceding character (HarfBuzz cluster level 0)
    // HarfBuzz hb_set_unicode_props + hb_form_clusters: a grapheme is one cluster. Continuing characters: marks, emoji
    // modifiers, the second regional indicator of a pair, ZWJ and an Extended_Pictographic character after it, tag
    // characters (U+E0020..U+E007F) and U+FF9E, U+FF9F.
    /**
     * @param list<Glyph> $buf
     * @param null|callable(int): bool $isMark
     * @harfbuzz hb-ot-shape.cc hb_form_clusters
     * @harfbuzz hb-ot-shape.cc hb_set_unicode_props
     */
    protected function formClusters(array &$buf, ?callable $isMark = null): void
    {
        /** @var ?list<array{0: int, 1: int}> $ep */
        static $ep = null;
        if ($ep === null) {
            /** @var list<array{0: int, 1: int}> $d */
            $d = require dirname(__DIR__, 2) . '/data/ExtendedPictographic.php';
            $ep = $d;
        }
        $isMark ??= self::isUnicodeMark(...);
        $ri = static fn(int $u): bool => $u >= 0x1_F1E6 && $u <= 0x1_F1FF;
        $n = count($buf);
        $cont = array_fill(0, $n, false);
        for ($i = 0; $i < $n; $i++) {
            $u = ($buf[$i] ?? self::missing())['u'];
            if (
                $isMark($u)
                || $u >= 0x1_F3FB && $u <= 0x1_F3FF
                || $u >= 0xFF9E && $u <= 0xFF9F
                || $u >= 0xE_0020 && $u <= 0xE_007F
            ) {
                $cont[$i] = true;
            } elseif ($ri($u)) {
                $cont[$i] =
                    $i > 0 && $ri(($buf[$i - 1] ?? self::missing())['u']) && !($cont[$i - 1] ?? self::missing());
            } elseif ($u === 0x200D) {
                $cont[$i] = true;
                if (($i + 1) < $n && self::inRanges(($buf[$i + 1] ?? self::missing())['u'], $ep)) {
                    $cont[++$i] = true;
                }
            }
        }
        for ($i = 1; $i < $n; $i++) {
            if ($cont[$i] ?? self::missing()) {
                $buf[$i]['cl'] = ($buf[$i - 1] ?? self::missing())['cl'];
            }
        }
    }

    /**
     * Does the font map this character?
     *
     * @harfbuzz -
     */
    public function hasGlyph(int $u): bool
    {
        return isset($this->cmap[$u]);
    }

    /**
     * @param list<array{0: int, 1: int}> $ranges
     * @harfbuzz -
     */
    protected static function inRanges(int $u, array $ranges): bool
    {
        $lo = 0;
        $hi = count($ranges) - 1;
        while ($lo <= $hi) {
            $m = ($lo + $hi) >> 1;
            if ($u < ($ranges[$m] ?? self::missing())[0]) {
                $hi = $m - 1;
            } elseif ($u > $ranges[$m][1]) {
                $lo = $m + 1;
            } else {
                return true;
            }
        }
        return false;
    }

    /**
     * @param ?Layout $t
     * @harfbuzz -
     */
    protected function hasScript(?array $t, string $tag): bool
    {
        if (!$t) {
            return false;
        }
        for ($i = 0, $n = $this->u16($t['sl']); $i < $n; $i++) {
            if (substr($this->d, $t['sl'] + 2 + (6 * $i), 4) === $tag) {
                return true;
            }
        }
        return false;
    }

    // HarfBuzz do_thai_pua_shaping: fonts without Thai GSUB get marks (and two consonants) replaced by their PUA
    // variants (Windows F7xx, else Mac F8xx) when the font has those glyphs. Unicode properties stay those of the
    // original ('u0').
    const THAI_PUA = [
        'SD' => [
            0x0E48 => [0xF70A, 0xF88B],
            0x0E49 => [0xF70B, 0xF88E],
            0x0E4A => [0xF70C, 0xF891],
            0x0E4B => [0xF70D, 0xF894],
            0x0E4C => [0xF70E, 0xF897],
            0x0E38 => [0xF718, 0xF89B],
            0x0E39 => [0xF719, 0xF89C],
            0x0E3A => [0xF71A, 0xF89D],
        ],
        'SDL' => [
            0x0E48 => [0xF705, 0xF88C],
            0x0E49 => [0xF706, 0xF88F],
            0x0E4A => [0xF707, 0xF892],
            0x0E4B => [0xF708, 0xF895],
            0x0E4C => [0xF709, 0xF898],
        ],
        'SL' => [
            0x0E48 => [0xF713, 0xF88A],
            0x0E49 => [0xF714, 0xF88D],
            0x0E4A => [0xF715, 0xF890],
            0x0E4B => [0xF716, 0xF893],
            0x0E4C => [0xF717, 0xF896],
            0x0E31 => [0xF710, 0xF884],
            0x0E34 => [0xF701, 0xF885],
            0x0E35 => [0xF702, 0xF886],
            0x0E36 => [0xF703, 0xF887],
            0x0E37 => [0xF704, 0xF888],
            0x0E47 => [0xF712, 0xF889],
            0x0E4D => [0xF711, 0xF899],
        ],
        'RD' => [0x0E0D => [0xF70F, 0xF89A], 0x0E10 => [0xF700, 0xF89E]],
    ];
    const THAI_ABOVE_START = ['NC' => 0, 'AC' => 1, 'RC' => 0, 'DC' => 0, 'X' => 3];
    const THAI_BELOW_START = ['NC' => 0, 'AC' => 0, 'RC' => 1, 'DC' => 2, 'X' => 2];
    const THAI_ABOVE = [
        [['NOP', 3], ['NOP', 0], ['SD', 3]],
        [['SL', 2], ['NOP', 1], ['SDL', 2]],
        [['NOP', 3], ['NOP', 2], ['SL', 3]],
        [['NOP', 3], ['NOP', 3], ['NOP', 3]],
    ];
    const THAI_BELOW = [
        [['NOP', 0], ['NOP', 2], ['NOP', 0]],
        [['NOP', 1], ['RD', 2], ['NOP', 1]],
        [['NOP', 2], ['SD', 2], ['NOP', 2]],
    ];

    // HarfBuzz merge_out_clusters: merge $out[$start, $end), extended over neighbors with the same cluster, and
    // continued into the input not yet processed ($in from $next) when the end of $out is reached
    /**
     * @param list<Glyph> $out
     * @param list<Glyph> $in
     * @harfbuzz hb-buffer.cc hb_buffer_t::merge_out_clusters
     */
    protected function mergeOutClusters(array &$out, array &$in, int $next, int $start, int $end): void
    {
        if (($end - $start) < 2) {
            return;
        }
        $cl = ($out[$start] ?? self::missing())['cl'];
        for ($k = $start + 1; $k < $end; $k++) {
            $cl = min($cl, ($out[$k] ?? self::missing())['cl']);
        }
        while ($start > 0 && ($out[$start - 1] ?? self::missing())['cl'] === ($out[$start] ?? self::missing())['cl']) {
            $start--;
        }
        $len = count($out);
        while ($end < $len && ($out[$end - 1] ?? self::missing())['cl'] === ($out[$end] ?? self::missing())['cl']) {
            $end++;
        }
        if ($end === $len) {
            $last = ($out[$end - 1] ?? self::missing())['cl'];
            for ($i = $next, $m = count($in); $i < $m && ($in[$i] ?? self::missing())['cl'] === $last; $i++) {
                $in[$i]['cl'] = $cl;
            }
        }
        for ($k = $start; $k < $end; $k++) {
            $out[$k]['cl'] = $cl;
        }
    }

    /**
     * @harfbuzz hb-ot-shaper-thai.cc preprocess_text_thai
     */
    protected static function isAboveBaseMark(int $u): bool
    {
        $v = $u & ~0x0080; // Lao is Thai + 0x80
        return $v >= 0x0E34 && $v <= 0x0E37 || $v >= 0x0E47 && $v <= 0x0E4E || $v === 0x0E31 || $v === 0x0E3B;
    }

    // Canonical ordering of marks by (modified) combining class
    // HarfBuzz's modified combining classes (_hb_modified_combining_class, from its source), used where the script data
    // gives Unicode classes (Telugu length marks); Thai and Lao below, other scripts keep their Unicode classes here
    const MODIFIED_CCC = [
        10 => 22,
        11 => 15,
        12 => 16,
        13 => 17,
        14 => 23,
        15 => 18,
        16 => 19,
        17 => 20,
        18 => 21,
        19 => 14,
        20 => 24,
        21 => 12,
        22 => 25,
        23 => 13,
        24 => 10,
        25 => 11,
        27 => 28,
        28 => 29,
        29 => 30,
        30 => 31,
        31 => 32,
        32 => 33,
        33 => 27,
        84 => 4,
        91 => 5,
        103 => 3,
        130 => 132,
        132 => 131,
    ];

    const MAX_COMBINING_MARKS = 32; // HarfBuzz HB_OT_SHAPE_MAX_COMBINING_MARKS

    // the feature tags the shapers ask for: a font's required feature with another tag is applied in the first stage
    // (featureLookups())
    const REQUESTED_TAGS = [
        'locl',
        'ccmp',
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
        'cfar',
        'init',
        'medi',
        'fina',
        'isol',
        'pres',
        'abvs',
        'blws',
        'psts',
        'haln',
        'calt',
        'clig',
        'liga',
        'rlig',
        'rclt',
        'kern',
        'dist',
        'abvm',
        'blwm',
        'mark',
        'mkmk',
        'curs',
        'rvrn',
        'frac',
        'numr',
        'dnom',
        'rtla',
        'rtlm',
        'stch',
        'mset',
        'fin2',
        'fin3',
        'med2',
        'ltra',
        'ltrm',
    ];

    // HarfBuzz would_substitute's zero_context: context lookups do not count (wouldSubstitute(); set by the Indic
    // shaper)
    protected bool $zeroContext = true;

    // Limits for one text, as HarfBuzz has (HB_MAX_NESTING_LEVEL, max_ops, max_len): only corrupt or hostile fonts
    // reach them
    protected int $opsLeft = PHP_INT_MAX;
    protected int $maxLen = PHP_INT_MAX;
    protected int $depth = 0;
    // HarfBuzz buffer->successful: once a lookup would grow the buffer past max_len, its pass is undone (sync() fails)
    // and no further substitution is applied; positioning still is
    protected bool $bufferFailed = false; // set per text by startText()

    /**
     * @harfbuzz hb-buffer.cc hb_buffer_t::enter
     */
    public function startText(int $len): void
    {
        // HarfBuzz 12 hb_buffer_t limits: max_ops = len * 4096 (counted per nested lookup), max_len = len * 256, at
        // least 65536
        $this->opsLeft = max(65_536, 4096 * $len);
        $this->maxLen = max(65_536, 256 * $len);
        $this->depth = 0;
        $this->bufferFailed = false;
    }

    /**
     * Syllables as HarfBuzz's Ragel scanners find them: at each position the longest match of any pattern, the pattern
     * listed first on a tie; nothing matched: one character of type 'other'. $stop lists category letters that no
     * pattern accepts. (PCRE alone would stop at the first alternative that matches, e.g. (ZWJ | tail) on "V ZWJ SM".)
     *
     * @param array<string, string> $pats
     * @return list<array{0: int, 1: int, 2: string}>
     * @harfbuzz -
     */
    protected static function scanSyllables(string $cats, array $pats, string $stop = 'X'): array
    {
        /** @var array<string, array{0: int, 1: string}> $cache */
        static $cache = [];
        $key0 = md5(serialize($pats));
        $res = [];
        $i = 0;
        $len = strlen($cats);
        while ($i < $len) {
            $max = 0;
            while (($i + $max) < $len && $max < 64 && !str_contains($stop, $cats[$i + $max])) {
                $max++;
            }
            $sub = substr($cats, $i, max(1, $max));
            $ck = $key0 . $sub;
            if (!isset($cache[$ck])) {
                $best = [0, 'other'];
                for ($l = $max; $l >= 1 && $best[0] === 0; $l--) {
                    $part = substr($sub, 0, $l);
                    foreach ($pats as $t => $p) {
                        if (preg_match('/^(?:' . $p . ')$/', $part)) {
                            $best = [$l, $t];
                            break;
                        }
                    }
                }
                // the whole window matched: HarfBuzz's machine takes the longest syllable, however long (a run of
                // marks), so the window grows: the whole run when it matches, otherwise step by step while a longer
                // match turns up within 16
                if ($best[0] === 64) {
                    $run = 64;
                    while (($i + $run) < $len && !str_contains($stop, $cats[$i + $run])) {
                        $run++;
                    }
                    $long = substr($cats, $i, $run);
                    $match = static function (int $l) use ($long, $pats): ?string {
                        $part = substr($long, 0, $l);
                        foreach ($pats as $t => $p) {
                            if (self::wholeMatch($p, $part)) {
                                return $t;
                            }
                        }
                        return null;
                    };
                    if ($run > 64 && ($t = $match($run)) !== null) {
                        $best = [$run, $t];
                    } else {
                        for ($l = 65; $l < $run && $l <= ($best[0] + 16); $l++) {
                            if (($t = $match($l)) !== null) {
                                $best = [$l, $t];
                            }
                        }
                    }
                    $sub = $long;
                    $ck = $key0 . $sub;
                }
                if (count($cache) > 20_000) {
                    $cache = [];
                }
                $cache[$ck] = $best;
            }
            [$l, $t] = $cache[$ck];
            if ($l === 0) {
                $l = 1;
                $t = 'other';
            }
            $res[] = [$i, $i + $l, $t];
            $i += $l;
        }
        return $res;
    }

    // Broken syllables that get a dotted circle (HarfBuzz hb_syllabic_insert_dotted_circles): syllable serials are 4
    // bits (1..15, then 1 again), and a broken syllable is skipped when its value equals that of the previous broken
    // syllable that got one, i.e. exactly a multiple of 15 syllables later. $types: syllable index => type, in order.
    /**
     * @param array<int, string> $types
     * @return array<int, bool>
     * @harfbuzz hb-ot-shaper-syllabic.cc hb_syllabic_insert_dotted_circles
     */
    protected static function dottedCircleSyllables(array $types, string $broken = 'broken'): array
    {
        $set = [];
        $last = 0;
        foreach (array_values($types) as $k => $t) {
            if ($t !== $broken) {
                continue;
            }
            $serial = ($k % 15) + 1;
            if ($serial !== $last) {
                $set[$k] = true;
                $last = $serial;
            }
        }
        return $set;
    }

    // HarfBuzz merge_clusters: the range is extended over neighbors with the same cluster. When a shaper works on one
    // syllable at a time, an extension that reaches the edge of the syllable is recorded and continued in the
    // neighboring syllable.
    /** @var list<array{0: string, 1: int, 2: int}> */
    protected array $edgeMerges = [];

    /**
     * Merge clusters of [start, end), extended to neighbors sharing the boundary clusters (as HarfBuzz does)
     *
     * @param list<Glyph> $buf
     * @harfbuzz hb-buffer.hh hb_buffer_t::merge_clusters
     */
    protected function mergeClusterRange(array &$buf, int $start, int $end): void
    {
        $len = count($buf);
        if (($end - $start) < 2) {
            return;
        }
        $cl = ($buf[$start] ?? self::missing())['cl'];
        for ($k = $start + 1; $k < $end; $k++) {
            $cl = min($cl, ($buf[$k] ?? self::missing())['cl']);
        }
        $oldEnd = ($buf[$end - 1] ?? self::missing())['cl'];
        $oldStart = $buf[$start]['cl'];
        if ($cl !== $oldEnd) {
            while ($end < $len && ($buf[$end - 1] ?? self::missing())['cl'] === ($buf[$end] ?? self::missing())['cl']) {
                $end++;
            }
            if ($end === $len) {
                $this->edgeMerges[] = ['after', $oldEnd, $cl];
            }
        }
        if ($cl !== $oldStart) {
            while (
                $start > 0
                && ($buf[$start - 1] ?? self::missing())['cl'] === ($buf[$start] ?? self::missing())['cl']
            ) {
                $start--;
            }
            if ($start === 0) {
                $this->edgeMerges[] = ['before', $oldStart, $cl];
            }
        }
        for ($k = $start; $k < $end; $k++) {
            $buf[$k]['cl'] = $cl;
        }
    }

    /**
     * Continues the recorded 'after' extensions into the leading glyphs of $next (the next syllable); one that covers
     * all of $next stays pending for the syllable after it (returned)
     *
     * @param list<Glyph> $next
     * @return list<array{0: string, 1: int, 2: int}>
     * @harfbuzz -
     */
    protected function applyEdgeMergesAfter(array &$next): array
    {
        $keep = [];
        foreach ($this->edgeMerges as [$side, $old, $new]) {
            if ($side !== 'after') {
                continue;
            }
            for ($k = 0; isset($next[$k]) && $next[$k]['cl'] === $old; $k++) {
                $next[$k]['cl'] = $new;
            }
            if ($k === count($next)) {
                $keep[] = [$side, $old, $new];
            }
        }
        $this->edgeMerges = [];
        return $keep;
    }

    /**
     * Continues the recorded 'before' extensions into the trailing glyphs of $done (the syllables before)
     *
     * @param list<Glyph> $done
     * @harfbuzz -
     */
    protected function applyEdgeMergesBefore(array &$done): void
    {
        foreach ($this->edgeMerges as [$side, $old, $new]) {
            if ($side !== 'before') {
                continue;
            }
            for ($k = count($done) - 1; isset($done[$k]) && $done[$k]['cl'] === $old; $k--) {
                $done[$k]['cl'] = $new;
            }
        }
        $this->edgeMerges = [];
    }
}
