<?php

declare(strict_types=1);

namespace OpenTypeShaper;

use OpenTypeShaper\Internal\ArabicShaper;

/**
 * OpenType text shaping in pure PHP, as HarfBuzz 12.3.2 does it, for every script it shapes with OpenType: the default
 * shaper and the Thai, Indic, Khmer, Myanmar, Universal Shaping Engine (88 scripts), Arabic, Hebrew and Hangul shapers.
 *
 *     $shaper = Shaper::forFont('/path/to/NotoSansDevanagari-Regular.ttf');
 *     $r = $shaper->shape('क्षत्रिय');
 *     // $r['upem'], $r['glyphs'] = [[glyph id, x offset, y offset, x advance, cluster], ...]
 *     // in font units; cluster: the UTF-8 byte offset of the cluster's first character
 *
 * One call shapes one run of one script (its direction comes from the script, as HarfBuzz guesses it): split
 * mixed-script text into runs first. Right-to-left text comes back in visual order.
 */
final class Shaper
{
    /** Library version */
    public const VERSION = '1.0.0';

    /** @var array<string, self> */
    private static array $instances = [];
    private ArabicShaper $impl;

    /** @throws \RuntimeException if the file is not a readable TrueType/OpenType font */
    public function __construct(string $fontPath)
    {
        $this->impl = new ArabicShaper($fontPath);
    }

    /**
     * The OpenType language system tags of a BCP 47 language tag, as HarfBuzz (e.g. 'zh-HK' => ['ZHH '], 'zh-Hant' =>
     * ['ZHT '], 'mr' => ['MAR ']): what the 'language' option of shape() selects in the font
     *
     * @return list<string>
     */
    public static function languageTags(string $bcp47): array
    {
        return Internal\OtShaper::languageTags($bcp47);
    }

    /**
     * Does the font have forms of its own for this language in this script (a GSUB language system, e.g. the localized
     * forms of Han characters, script 'hani', in a font for Chinese, Japanese and Korean)? Script: an OpenType script
     * tag.
     */
    public function hasLanguageForms(string $bcp47, string $scriptTag = 'hani'): bool
    {
        $tags = self::languageTags($bcp47);
        return $tags !== [] && $this->impl->hasLanguageSystem($scriptTag, $tags);
    }

    /** Cached instance per font file */
    public static function forFont(string $fontPath): self
    {
        $s = self::$instances[$fontPath] ?? null;
        if ($s === null) {
            if (count(self::$instances) >= 32) {
                self::$instances = [];
            }
            $s = new self($fontPath);
            self::$instances[$fontPath] = $s;
        }
        return $s;
    }

    /**
     * Shape one line of UTF-8 text.
     * Options: 'bot' => true when the text begins a paragraph (HarfBuzz HB_BUFFER_FLAG_BOT): a combining mark at the
     * start is then drawn on a dotted circle (U+25CC), as browsers do; without it the text is taken as part of a longer
     * text.
     * 'language' => a BCP 47 language tag (e.g. 'mr' for Marathi, 'ne', 'sa', 'ksw'): the font's language system for
     * that language is used, as HarfBuzz does with the buffer language (forms that differ by language, e.g. Marathi).
     * @param array{bot?: bool, language?: string} $options
     * @return array{upem: int, glyphs: list<array{0: int, 1: int, 2: int, 3: int, 4: int}>}
     */
    public function shape(string $text, array $options = []): array
    {
        if ($text === '') {
            return ['upem' => $this->impl->upem, 'glyphs' => []];
        }
        $this->impl->setLanguage($options['language'] ?? null);
        $cps = Unicode::codepoints($text); // ill-formed UTF-8: one U+FFFD per byte, as HarfBuzz
        $first = $cps[0][0] ?? null; // the text is not empty
        if (($options['bot'] ?? false) && $first !== null && Unicode::isMark($first) && $this->impl->hasGlyph(0x25CC)) {
            // as HarfBuzz hb_insert_dotted_circle: the circle takes the cluster of the first character
            $this->impl->startText(count($cps) + 1);
            $r = $this->impl->shape("\u{25CC}" . $text);
            foreach ($r['glyphs'] as &$g) {
                $g[4] = max(0, $g[4] - 3);
            }
            unset($g);
            return $r;
        }
        // a GSUB or GPOS table found broken while shaping is dropped, as HarfBuzz drops a table that fails its
        // sanitizer
        for ($try = 0; $try < 3; $try++) {
            try {
                $this->impl->startText(count($cps));
                return $this->impl->shape($text);
            } catch (\RuntimeException $e) {
                if ($try >= 2 || !$this->impl->dropBrokenLayoutTable()) {
                    throw $e;
                }
            }
        }
        throw new \LogicException('not reached: the third try returns or throws'); // @codeCoverageIgnore
    }

    /**
     * Does HarfBuzz shape this font with tables this library does not read? A font with Apple layout tables (morx,
     * kerx, trak) is shaped by HarfBuzz through them (morx instead of GSUB, horizontally), so only HarfBuzz gives its
     * results.
     */
    public static function needsHarfBuzz(string $fontPath): bool
    {
        /** @var array<string, bool> $memo */
        static $memo = [];
        $known = $memo[$fontPath] ?? null;
        if ($known !== null) {
            return $known;
        }
        [$file, $index] = \OpenTypeShaper\Internal\OtShaper::splitFontPath($fontPath);
        $d = Internal\Files::read($file, 0, 65_536);
        if ($d === null || strlen($d) < 12) {
            return $memo[$fontPath] = false;
        }
        $dir = 0;
        if (substr($d, 0, 4) === 'ttcf') {
            if ((12 + (4 * $index) + 4) > strlen($d)) {
                return $memo[$fontPath] = false;
            }
            $dir = Internal\Bytes::u32($d, 12 + (4 * $index));
        }
        if (($dir + 12) > strlen($d)) {
            return $memo[$fontPath] = false;
        }
        $n = Internal\Bytes::u16($d, $dir + 4);
        for ($i = 0; $i < $n && ($dir + 28 + (16 * $i)) <= strlen($d); $i++) {
            if (in_array(substr($d, $dir + 12 + (16 * $i), 4), ['morx', 'kerx', 'trak'], true)) {
                return $memo[$fontPath] = true;
            }
        }
        return $memo[$fontPath] = false;
    }

    /**
     * Characters that need shaping, as a PCRE character class (without brackets, for /u patterns): 'port' for the
     * scripts with a shaper other than the default one and the right-to-left scripts, 'rtl' for the right-to-left
     * scripts. Generated from HarfBuzz's source and the Unicode script data (tools/gen-shaped-scripts.py,
     * data/ShapedScripts.php), so that applications need not keep their own lists.
     */
    public static function shapedCharClass(string $set = 'port'): string
    {
        /** @var ?array<string, string> $data */
        static $data = null;
        if ($data === null) {
            /** @var array<string, string> $d */
            $d = require dirname(__DIR__) . '/data/ShapedScripts.php';
            $data = $d;
        }
        $class = $data[$set] ?? null;
        if ($class === null || $set === 'harfbuzz_version') {
            throw new \InvalidArgumentException("unknown set: {$set}");
        }
        return $class;
    }

    /**
     * Text of each glyph of the font: from the cmap, and from the GSUB substitutions for glyphs the cmap does not reach
     * (conjuncts, half forms, ligatures, contextual forms). For ToUnicode maps of PDFs.
     *
     * @return array<int, string>
     */
    public function glyphTexts(): array
    {
        return $this->impl->glyphTexts();
    }

    /** Units per em of the font */
    public function unitsPerEm(): int
    {
        return (int) $this->impl->upem;
    }
}
