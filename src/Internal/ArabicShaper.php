<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/**
 * Right-to-left scripts: Arabic and Syriac (HarfBuzz's Arabic shaper: joining, the forms isol fina fin2 fin3 medi med2
 * init, modifier combining marks), Hebrew (HarfBuzz's Hebrew shaper: mark reordering; GPOS only with a 'hebr' script).
 * Text is shaped in logical order and returned in visual order, as HarfBuzz does: mirrored characters, cursive
 * attachment and attachment offsets follow the right-to-left direction (OtShaper::$rtl).
 * Port of HarfBuzz 12.3.2 (hb-ot-shaper-arabic.cc, hb-ot-shaper-hebrew.cc, hb-ot-shape.cc; Old MIT, see
 * LICENSE-HARFBUZZ).
 *
 * @internal
 *
 * @phpstan-import-type Glyph from OtShaper
 * @phpstan-import-type Layout from OtShaper
 * @phpstan-import-type Lookup from OtShaper
 * @phpstan-import-type LookupFlags from OtShaper
 * @phpstan-import-type ShapeResult from OtShaper
 */
class ArabicShaper extends UseShaper
{
    // modifier combining marks, moved to the front of their 220 or 230 run (HarfBuzz modifier_combining_marks)
    const MCM = [
        0x0654,
        0x0655,
        0x0658,
        0x06DC,
        0x06E3,
        0x06E7,
        0x06E8,
        0x08CA,
        0x08CB,
        0x08CD,
        0x08CE,
        0x08CF,
        0x08D3,
        0x08F3,
    ];
    const GPOS_TAGS = ['kern', 'mark', 'mkmk', 'curs', 'dist', 'abvm', 'blwm'];

    protected ?string $fontPath = null;

    /**
     * @harfbuzz -
     */
    public function __construct(string $path)
    {
        parent::__construct($path);
        $this->fontPath = $path;
    }

    /**
     * @return array{jt: array<int, string>, mirror: array<int, int>}
     * @harfbuzz -
     */
    private static function ad(): array
    {
        return self::arabicData();
    }

    /**
     * The right-to-left kind of the text ('arab', 'syrc', 'hebr') from its first character with a script, or null
     *
     * @harfbuzz hb-ot-shaper.hh hb_ot_shaper_categorize
     */
    public static function rtlKind(string $text): ?string
    {
        $u = self::firstScriptedChar($text);
        if ($u === null) {
            return null;
        }
        $s = \OpenTypeShaper\Unicode::script($u);
        $k = ['Arabic' => 'arab', 'Syriac' => 'syrc', 'Hebrew' => 'hebr'][$s] ?? null;
        if ($k !== null) {
            return $k;
        }
        // other right-to-left scripts without a shaper of their own in HarfBuzz (Thaana, Samaritan, ...): the default
        // shaper
        $d = self::scripts();
        return isset($d['rtl'][$s]) && !isset($d['use'][$s]) ? 'dflt' : null;
    }

    /**
     * Does the font have the Arabic joining forms in GSUB? Without them HarfBuzz shapes with its fallback (presentation
     * forms)
     *
     * @harfbuzz hb-ot-shaper-arabic.cc data_create_arabic
     */
    public function hasArabicForms(): bool
    {
        foreach (['arab', 'DFLT', 'dflt', 'latn'] as $s) {
            $fl = $this->featureLookups($this->gsub, $s);
            if ($fl !== []) {
                return array_intersect_key($fl, array_flip(['isol', 'fina', 'medi', 'init'])) !== [];
            }
        }
        return false;
    }

    /**
     * @return ShapeResult
     * @harfbuzz hb-ot-shape.cc hb_ot_shape_internal
     */
    public function shape(string $text): array
    {
        $kind = self::rtlKind($text);
        if ($kind === null) {
            return parent::shape($text);
        }
        // HarfBuzz hb_ot_shaper_categorize: Syriac with a font whose GSUB script is DFLT goes to the default shaper
        // (right to left)
        if ($kind === 'syrc' && $this->chosenGsubScript(['syrc']) === 'DFLT') {
            $kind = 'dflt';
            $this->dfltScriptTag = 'syrc';
        } elseif ($kind === 'dflt') {
            $name = \OpenTypeShaper\Unicode::script(self::firstScriptedChar($text) ?? self::missing());
            $this->dfltScriptTag = self::scripts()['tags'][$name] ?? self::missing();
        }
        try {
            $this->rtl = true;
            return $this->shapeRtl($text, $kind);
        } finally {
            $this->rtl = false;
        }
    }

    /**
     * The glyph's combining class as the shaper set it ('cc'), or its modified combining class
     *
     * @param Glyph $b
     * @harfbuzz hb-ot-layout.hh _hb_glyph_info_get_modified_combining_class
     */
    private static function cc(array $b): int
    {
        return $b['cc'] ?? self::mcc($b['u']);
    }

    // HarfBuzz's modified combining class (Hebrew and Arabic classes reordered as fonts expect)
    /**
     * @harfbuzz hb-unicode.hh hb_unicode_funcs_t::modified_combining_class
     */
    private static function mcc(int $u): int
    {
        if ($u === 0x1A60 || $u === 0x0FC6) {
            // HarfBuzz's three per-character exceptions
            return 254;
        }
        if ($u === 0x0F39) {
            return 127;
        }
        $c = self::norm()['ccc'][$u] ?? 0;
        return self::MODIFIED_CCC[$c] ?? $c;
    }

    /**
     * HarfBuzz arabic_fallback_shape (hb-ot-shaper-arabic-fallback.hh): for Arabic fonts without the joining forms,
     * lookups are made from the Unicode presentation forms the font has (single substitutions per form, ligatures of
     * three and two letters, mark ligatures) and applied in order, each with its feature's glyphs. They are written as
     * OpenType subtables after the font data, so they go through the same matching as the font's own lookups.
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-shaper-arabic.cc arabic_fallback_shape
     */
    protected function arabicFallbackShape(array &$buf): void
    {
        if ($this->fallbackLookups === null) {
            $this->fallbackLookups = $this->synthesizeArabicFallback();
        }
        $t = $this->gsub ?? [
            'base' => 0,
            'll' => 0,
            'scriptOffsets' => [],
            'features' => [],
            'tags' => [],
            'isGpos' => false,
            'sl' => 0,
            'fl' => 0,
        ];
        $saved = [$this->manualZwj, $this->manualZwnj];
        $this->manualZwj = []; // a plain apply context
        $this->manualZwnj = [];
        foreach ($this->fallbackLookups as [$tag, $id]) {
            $this->applyStage($t, [$tag => [$id]], [$tag], $buf);
        }
        [$this->manualZwj, $this->manualZwnj] = $saved;
    }

    /** @var ?list<array{0: string, 1: string}> synthesized fallback lookups: feature, lookup id */
    private ?array $fallbackLookups = null;
    private string $dfltScriptTag = 'syrc';

    /**
     * @return list<array{0: string, 1: string}>
     * @harfbuzz hb-ot-shaper-arabic-fallback.hh arabic_fallback_plan_init_unicode
     */
    private function synthesizeArabicFallback(): array
    {
        /** @var array{shaping: array<int, list<int>>, lig3: list<array{0: int, 1: list<list<int>>}>, lig: list<array{0: int, 1: list<list<int>>}>, ligmark: list<array{0: int, 1: list<list<int>>}>} $fb */
        $fb = require dirname(__DIR__, 2) . '/data/ArabicFallback.php';
        $glyph = fn(int $u): ?int => $u !== 0 ? $this->cmap[$u] ?? null : null;
        $out = [];
        $n = 0;
        $add = function (string $tag, int $flag, int $type, string $sub) use (&$out, &$n): void {
            $so = strlen($this->d);
            $this->d .= $sub;
            $id = 'F' . $n++;
            $this->lookupCache['S' . $id] = [
                'flag' => $flag,
                'markSet' => null,
                'subs' => [[$type, $so]],
                'first' => $this->firstCoverage($type, $so, false),
                'reverse' => false,
            ];
            $out[] = [$tag, $id];
        };
        foreach (['init', 'medi', 'fina', 'isol'] as $k => $tag) { // arabic_fallback_synthesize_lookup_single
            $pairs = [];
            foreach ($fb['shaping'] as $u => $forms) {
                $s = $forms[$k] ?? self::missing();
                $ug = $glyph($u);
                $sg = $glyph($s);
                if (!$s || $ug === null || $sg === null || $ug === $sg) {
                    continue;
                }
                $pairs[] = [$ug, $sg];
            }
            if (!$pairs) {
                continue;
            }
            usort($pairs, static fn(array $a, array $b): int => $a[0] <=> $b[0]); // stable, as hb_stable_sort
            $cnt = count($pairs);
            $cov = pack('nn', 1, $cnt) . pack('n*', ...array_column($pairs, 0));
            $add($tag, 0x08, 1, pack('nnn', 2, 6 + (2 * $cnt), $cnt) . pack('n*', ...array_column($pairs, 1)) . $cov);
        }
        // arabic_fallback_synthesize_lookup_ligature
        foreach ([[$fb['lig3'], 0x08], [$fb['lig'], 0x08], [$fb['ligmark'], 0]] as [$table, $flag]) {
            $firsts = [];
            foreach ($table as $k => [$fu]) {
                $g = $glyph($fu);
                if ($g !== null) {
                    $firsts[] = [$g, $k];
                }
            }
            usort($firsts, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
            $sets = [];
            $total = 0;
            foreach ($firsts as [$g, $k]) {
                $ligs = [];
                foreach (($table[$k] ?? self::missing())[1] as $entry) {
                    $lu = array_pop($entry) ?? self::missing();
                    $lg = $glyph($lu);
                    if ($lg === null) {
                        continue;
                    }
                    $comps = [];
                    foreach ($entry as $cu) {
                        $cg = $glyph($cu);
                        if ($cg === null) {
                            $comps = null;
                            break;
                        }
                        $comps[] = $cg;
                    }
                    if ($comps === null) {
                        continue;
                    }
                    $ligs[] = [$lg, $comps];
                    $total++;
                }
                $sets[] = $ligs;
            }
            if (!$total) {
                continue;
            }
            $nset = count($sets);
            $hdr = 6 + (2 * $nset);
            $body = '';
            $setOffs = [];
            foreach ($sets as $ligs) {
                $setOffs[] = $hdr + strlen($body);
                $nl = count($ligs);
                $set = pack('n', $nl);
                $ligData = '';
                $ligOffs = [];
                foreach ($ligs as [$lg, $comps]) {
                    $ligOffs[] = 2 + (2 * $nl) + strlen($ligData);
                    $ligData .= pack('nn', $lg, count($comps) + 1) . ($comps ? pack('n*', ...$comps) : '');
                }
                $body .= $set . ($ligOffs ? pack('n*', ...$ligOffs) : '') . $ligData;
            }
            $covOff = $hdr + strlen($body);
            $cov = pack('nn', 1, $nset) . pack('n*', ...array_column($firsts, 0));
            $add('rlig', $flag, 4, pack('nnn', 1, $covOff, $nset) . pack('n*', ...$setOffs) . $body . $cov);
        }
        return $out;
    }

    /**
     * @return ShapeResult
     * @harfbuzz hb-ot-shape.cc hb_ot_shape_internal
     */
    protected function shapeRtlDefault(string $text, string $scriptTag): array
    {
        $this->dfltScriptTag = $scriptTag;
        try {
            $this->rtl = true;
            return $this->shapeRtl($text, 'dflt');
        } finally {
            $this->rtl = false;
        }
    }

    /**
     * @return ShapeResult
     * @harfbuzz hb-ot-shape.cc hb_ot_shape_internal
     */
    protected function shapeRtl(string $text, string $kind): array
    {
        $this->manualZwj = [];
        $this->manualZwnj = [];
        $buf = [];
        foreach (\OpenTypeShaper\Unicode::codepoints($text) as [$u, $byte]) {
            $buf[] = self::rec($u, $byte);
        }
        $this->formClusters($buf);
        // normalization (composed diacritics): decompose what the font lacks, sort marks by modified class, then the
        // shaper's own reordering of each mark run (Arabic: modifier combining marks; Hebrew: patah/qamats,
        // sheva/hiriq, meteg). HarfBuzz all_simple: false only with a mark after the first character (the search for
        // marks starts at the second)
        $this->hadMark = false;
        foreach ($buf as $k => $b) {
            if ($k > 0 && self::isUnicodeMark($b['u'])) {
                $this->hadMark = true;
                break;
            }
        }
        $buf = $this->decomposeClusters($buf);
        foreach ($buf as &$b) {
            $b['cc'] = self::mcc($b['u']);
        }
        unset($b);
        if ($this->hadMark) {
            $this->sortMarks($buf, self::mcc(...));
            foreach ($buf as &$b) {
                $b['cc'] = self::mcc($b['u']);
            }
            unset($b);
            for ($i = 0, $n = count($buf); $i < $n;) {
                if (self::cc(self::at($buf, $i)) === 0) {
                    $i++;
                    continue;
                }
                $e = $i;
                while ($e < $n && self::cc(self::at($buf, $e)) !== 0) {
                    $e++;
                }
                if (($e - $i) <= self::MAX_COMBINING_MARKS) { // longer runs: neither sorted nor reordered (HarfBuzz)
                    if ($kind === 'hebr') {
                        $this->reorderHebrew($buf, $i, $e);
                    } elseif ($kind !== 'dflt') {
                        // the default shaper has no reorder_marks
                        $this->reorderMcm($buf, $i, $e);
                    }
                }
                $i = $e;
            }
        }
        // a CGJ that did not prevent reordering is skippable, judged on the classes as renumbered above (HarfBuzz
        // info_cc)
        if (!isset($buf[0]['cc'])) {
            foreach ($buf as &$b) {
                $b['cc'] = self::mcc($b['u']);
            }
        }
        unset($b);
        // For all CGJ, check if it prevented any reordering at all. If it did NOT, then make it skippable.
        // https://github.com/harfbuzz/harfbuzz/issues/554
        for ($i = 1, $n = count($buf); ($i + 1) < $n; $i++) {
            if (
                self::at($buf, $i)['u'] === 0x034F // CGJ
                && (
                    self::cc(self::at($buf, $i + 1)) === 0
                    || self::cc(self::at($buf, $i - 1)) <= self::cc(self::at($buf, $i + 1))
                )
            ) {
                $buf[$i]['cgjSkip'] = true;
            }
        }
        // HarfBuzz compose_hebrew: without GPOS mark positioning, Hebrew presentation forms that normalization excludes
        $hebFallback = $kind === 'hebr' && !isset($this->pickScriptFeatures($this->gpos, ['hebr'])['mark']);
        $compose = static function (int $a, int $b) use ($hebFallback): ?int {
            $c = self::norm()['comp']["{$a},{$b}"] ?? null;
            if ($c !== null || !$hebFallback) {
                return $c;
            }
            static $dagesh = [
                0xFB30,
                0xFB31,
                0xFB32,
                0xFB33,
                0xFB34,
                0xFB35,
                0xFB36,
                0,
                0xFB38,
                0xFB39,
                0xFB3A,
                0xFB3B,
                0xFB3C,
                0,
                0xFB3E,
                0,
                0xFB40,
                0xFB41,
                0,
                0xFB43,
                0xFB44,
                0,
                0xFB46,
                0xFB47,
                0xFB48,
                0xFB49,
                0xFB4A,
            ];
            switch ($b) {
                case 0x05B4:
                    return $a === 0x05D9 ? 0xFB1D : null;
                case 0x05B7:
                    return [0x05F2 => 0xFB1F, 0x05D0 => 0xFB2E][$a] ?? null;
                case 0x05B8:
                    return $a === 0x05D0 ? 0xFB2F : null;
                case 0x05B9:
                    return $a === 0x05D5 ? 0xFB4B : null;
                case 0x05BC:
                    if ($a >= 0x05D0 && $a <= 0x05EA) {
                        $d = $dagesh[$a - 0x05D0] ?? self::missing();
                        return $d !== 0 ? $d : null;
                    }
                    return [0xFB2A => 0xFB2C, 0xFB2B => 0xFB2D][$a] ?? null;
                case 0x05BF:
                    return [0x05D1 => 0xFB4C, 0x05DB => 0xFB4D, 0x05E4 => 0xFB4E][$a] ?? null;
                case 0x05C1:
                    return [0x05E9 => 0xFB2A, 0xFB49 => 0xFB2C][$a] ?? null;
                case 0x05C2:
                    return [0x05E9 => 0xFB2B, 0xFB49 => 0xFB2D][$a] ?? null;
            }
            return null;
        };
        if ($this->hadMark) {
            $buf = $this->recompose($buf, $compose, self::mcc(...), self::isUnicodeMark(...));
        }
        $this->applyVariationSequences($buf);
        // mirroring: the mirrored character if the font has it, else the glyph gets 'rtlm'
        $mir = self::ad()['mirror'];
        foreach ($buf as &$b) {
            $m = $mir[$b['u']] ?? null;
            $b['m'] = [];
            if ($m !== null && isset($this->cmap[$m])) {
                $b['u'] = $m;
            } else {
                $b['m']['rtlm'] = true;
            }
        }
        unset($b);
        foreach ($buf as &$b) {
            $this->mapGlyph($b);
        }
        unset($b);
        $script = $kind === 'dflt' ? $this->dfltScriptTag : $kind;
        $fsub = $this->pickScriptFeatures($this->gsub, [$script]); // HarfBuzz: the first script the table has
        $global = ['rvrn', 'rtla', 'stch', 'ccmp', 'locl', 'rlig', 'calt', 'rclt', 'liga', 'clig', 'mset'];
        foreach ($buf as &$b) {
            foreach ($global as $tag) {
                $b['m'][$tag] = true;
            }
        }
        unset($b);
        $hasStch = false;
        // rvrn, required feature (stage 0); fractions join the next stage
        $stage1 = $this->preShaperStages($buf, $fsub, true, false);
        if ($kind === 'hebr' || $kind === 'dflt') { // Hebrew shaper, or HarfBuzz's default shaper right to left
            $this->applyStage(
                $this->gsub,
                $fsub,
                array_merge($stage1, ['rtla', 'rtlm', 'ccmp', 'locl', 'rlig', 'calt', 'clig', 'liga', 'rclt']),
                $buf,
            );
        } else {
            $this->joining($buf);
            $this->manualZwj = array_values(array_merge(
                array_diff($global, ['rclt']),
                array_values(self::FORM_TAGS),
                ['rtlm'],
            )); // rclt: auto ZWJ (HarfBuzz 10)
            $this->applyStage($this->gsub, $fsub, array_merge($stage1, ['rtla', 'rtlm', 'stch']), $buf);
            // HarfBuzz record_stch: glyphs that 'stch' multiplied are fixed (even component) or repeating (odd) tiles
            $hasStch = ($fsub['stch'] ?? []) !== [];
            if ($hasStch) {
                foreach ($buf as &$b) {
                    if ($b['mult']) {
                        $b['stch'] = ($b['mcomp'] ?? 0) % 2 ? 'R' : 'F';
                    }
                }
            }
            unset($b);
            $this->applyStage($this->gsub, $fsub, ['ccmp', 'locl'], $buf);
            foreach (self::FORM_TAGS as $tag) {
                $this->applyStage($this->gsub, $fsub, [$tag], $buf);
            }
            if ($kind === 'arab' && !$this->hasArabicForms()) {
                // HarfBuzz arabic_fallback_shape (a pause here)
                $this->arabicFallbackShape($buf);
            }
            $this->applyStage($this->gsub, $fsub, ['rlig'], $buf);
            $this->applyStage($this->gsub, $fsub, ['calt'], $buf);
            $this->applyStage($this->gsub, $fsub, ['rclt', 'liga', 'clig', 'mset'], $buf);
            $this->manualZwj = [];
        }
        foreach ($buf as &$b) {
            $b['xa'] = $this->adv[$b['g']] ?? 0;
            $this->fallbackSpaceAdvance($b);
            foreach (self::GPOS_TAGS as $tag) {
                $b['m'][$tag] = true;
            }
        }
        unset($b);
        // Hebrew: GPOS only when the GPOS script chosen is 'hebr' (HarfBuzz gpos_tag; otherwise GPOS is disabled
        // altogether, and the kern table and fallback mark positioning see no GPOS)
        $this->gposDisabled = false;
        $fpos = $this->pickScriptFeatures($this->gpos, [$script]);
        if ($kind === 'hebr' && $this->gpos) {
            $ch = null;
            foreach (['hebr', 'DFLT', 'dflt', 'latn'] as $st) {
                if ($this->scriptOffset($this->gpos, $st) !== null) {
                    $ch = $st;
                    break;
                }
            }
            if ($ch !== 'hebr') {
                $this->gposDisabled = true;
                $fpos = [];
            }
        }
        // HarfBuzz: 'mark' and 'mkmk' do not skip joiners by themselves (F_MANUAL_JOINERS): a mark after a ZWJ finds no
        // base
        $this->manualZwj = ['mark', 'mkmk'];
        if ($fpos) {
            $this->applyStage($this->gpos, $fpos, self::GPOS_TAGS, $buf);
        }
        $this->kernApplies = true; // Arabic and Hebrew shapers have fallback positioning
        $this->applyKernTable($buf, $fpos, true); // kern table (HarfBuzz hb_ot_layout_kern)
        $this->manualZwj = [];
        $adjust = $this->adjustMarksWhenZeroing(); // right to left: never (HarfBuzz adjusts forward directions only)
        foreach ($buf as &$b) {
            if ($this->cls($b) === 3) {
                if ($adjust) {
                    $b['xo'] -= $b['xa'];
                }
                $b['xa'] = 0;
            }
        }
        unset($b);
        $this->propagateAttachments($buf);
        $this->maybeFallbackMarks($buf, true); // Arabic and Hebrew shapers have fallback_position (HarfBuzz)
        $this->gposDisabled = false;
        $this->hideDefaultIgnorables($buf);
        $vis = array_reverse($buf);
        if ($hasStch) {
            $vis = $this->applyStch($vis);
        }
        $out = [];
        foreach ($vis as $b) {
            $out[] = [$b['g'], $b['xo'], $b['yo'], $b['xa'], $b['cl']];
        }
        return ['upem' => $this->upem, 'glyphs' => $out];
    }

    /**
     * HarfBuzz apply_stch (right to left, on the glyphs in visual order): each run of stretching tiles is widened to
     * the width of the word before it (default ignorables and word characters), by repeating its repeating tiles.
     * @param list<Glyph> $info
     * @return list<Glyph>
     * @harfbuzz hb-ot-shaper-arabic.cc apply_stch
     */
    protected function applyStch(array $info): array
    {
        // One pass (HarfBuzz measures, then cuts into the end of its buffer): the glyphs are appended to $out from the
        // end of the text, as HarfBuzz's write head j moves down, and $out is reversed at the end. Right to left only.
        $tile = static fn(array $b): bool => isset($b['stch']); // STCH_FIXED, STCH_REPEATING
        $word = ['Cn', 'Co', 'Lm', 'Lo', 'Mc', 'Me', 'Mn', 'Nd', 'Nl', 'No', 'Sc', 'Sk', 'Sm', 'So']; // ..._IS_WORD
        $count = count($info);
        $out = [];
        for ($i = $count; $i > 0; $i--) {
            if (!$tile(self::at($info, $i - 1))) {
                $out[] = self::at($info, $i - 1);
                continue;
            }
            // Yay, justification!
            $wTotal = 0; // Total to be filled
            $wFixed = 0; // Sum of fixed tiles
            $wRepeating = 0; // Sum of repeating tiles
            $nFixed = 0;
            $nRepeating = 0;
            $end = $i;
            while ($i > 0 && $tile(self::at($info, $i - 1))) {
                $i--;
                $g = self::at($info, $i);
                $width = $this->adv[$g['g']] ?? 0;
                if (($g['stch'] ?? '') === 'F') {
                    $wFixed += $width;
                    $nFixed++;
                } else {
                    $wRepeating += $width;
                    $nRepeating++;
                }
            }
            $start = $i;
            $context = $i;
            while (
                $context > 0
                && !$tile(self::at($info, $context - 1))
                && (
                    self::isDefaultIgnorable(self::at($info, $context - 1)['u'])
                    || in_array(\OpenTypeShaper\Unicode::gc(self::at($info, $context - 1)['u']), $word, true)
                )
            ) {
                $context--;
                $wTotal += self::at($info, $context)['xa'];
            }
            $i++; // Don't touch i again.
            // Number of additional times to repeat each repeating tile.
            $nCopies = 0;
            $wRemaining = $wTotal - $wFixed;
            if ($wRemaining > $wRepeating && $wRepeating > 0) {
                $nCopies = intdiv($wRemaining, $wRepeating) - 1;
            }
            // See if we can improve the fit by adding an extra repeat and squeezing them together a bit.
            $extraRepeatOverlap = 0;
            $shortfall = $wRemaining - ($wRepeating * ($nCopies + 1));
            if ($shortfall > 0 && $nRepeating > 0) {
                ++$nCopies;
                $excess = (($nCopies + 1) * $wRepeating) - $wRemaining;
                if ($excess > 0) {
                    $extraRepeatOverlap = intdiv($excess, $nCopies * $nRepeating);
                    $wRemaining = 0;
                }
            }
            $xOffset = intdiv($wRemaining, 2);
            for ($k = $end; $k > $start; $k--) {
                $g = self::at($info, $k - 1);
                $width = $this->adv[$g['g']] ?? 0;
                $repeat = 1;
                if (($g['stch'] ?? '') === 'R') {
                    $repeat += $nCopies;
                }
                $g['xa'] = 0;
                for ($n = 0; $n < $repeat; $n++) {
                    $xOffset -= $width;
                    if ($n > 0) {
                        $xOffset += $extraRepeatOverlap;
                    }
                    $g['xo'] = $xOffset;
                    // Append copy.
                    $out[] = $g;
                }
            }
        }
        return array_reverse($out);
    }

    /** HarfBuzz arabic_joining: the form of each letter from its neighbours' joining types (transparent ones skipped)
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-shaper-arabic.cc arabic_joining
     */
    protected function joining(array &$buf): void
    {
        $this->joiningActions($buf);
        foreach ($buf as &$b) {
            $act = $b['act'] ?? self::NONE;
            if ($act !== self::NONE) {
                $b['m'][self::FORM_TAGS[$act] ?? self::missing()] = true;
            }
        }
        unset($b);
    }

    /** HarfBuzz reorder_marks_arabic: modifier combining marks of class 220 or 230 move to the start of the mark run
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-shaper-arabic.cc reorder_marks_arabic
     */
    protected function reorderMcm(array &$buf, int $start, int $end): void
    {
        $i = $start;
        foreach ([220, 230] as $cc) {
            while ($i < $end && self::cc(self::at($buf, $i)) < $cc) {
                $i++;
            }
            if ($i === $end) {
                break;
            }
            if (self::cc(self::at($buf, $i)) > $cc) {
                continue;
            }
            $j = $i;
            while (
                $j < $end
                && self::cc(self::at($buf, $j)) === $cc
                && in_array(self::at($buf, $j)['u'], self::MCM, true)
            ) {
                $j++;
            }
            if ($i === $j) {
                continue;
            }
            $this->mergeClusterRange($buf, $start, $j);
            $moved = array_slice($buf, $i, $j - $i);
            $before = array_slice($buf, $start, $i - $start);
            array_splice($buf, $start, $j - $start, array_merge($moved, $before));
            $newStart = $start + $j - $i;
            $nc = $cc === 220 ? 25 : 26; // HB_MODIFIED_COMBINING_CLASS_CCC22, CCC26
            for (; $start < $newStart; $start++) {
                $buf[$start]['cc'] = $nc;
            }
            $i = $j;
        }
    }

    /** HarfBuzz reorder_marks_hebrew: patah or qamats, then sheva or hiriq, then meteg or a below mark: swap the last
     * two
     * @param list<Glyph> $buf
     * @harfbuzz hb-ot-shaper-hebrew.cc reorder_marks_hebrew
     */
    protected function reorderHebrew(array &$buf, int $start, int $end): void
    {
        for ($i = $start + 2; $i < $end; $i++) {
            $c0 = self::cc(self::at($buf, $i - 2));
            $c1 = self::cc(self::at($buf, $i - 1));
            $c2 = self::cc(self::at($buf, $i));
            if (($c0 === 20 || $c0 === 21) && ($c1 === 22 || $c1 === 23) && ($c2 === 25 || $c2 === 220)) {
                $this->mergeClusterRange($buf, $i - 1, $i + 1);
                $t = self::at($buf, $i - 1); // hb_swap
                $buf[$i - 1] = self::at($buf, $i);
                $buf[$i] = $t;
                break;
            }
        }
    }
}
