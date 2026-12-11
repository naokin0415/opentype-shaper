# Changelog

This project follows [Semantic Versioning](https://semver.org) for its public API (README, Scope and support).

## 1.0.2 (2026-12-11)

Examples only; the library is the same as in 1.0.1.

- Examples on tc-lib-pdf: `ShapedText` (examples/tc-lib-pdf/ShapedText.php) draws lines and paragraphs with
  tc-lib-pdf's public API (tc-lib-pdf as released; tested with 8.90.1 and 8.85.1), with right-to-left text (UAX #9)
  and line breaking (ICU with the intl extension; after spaces without it). It replaces the helpers of
  examples/helpers.php (`tcLibFont()`, `glyphRun()`, `glyphRunContent()`, `glyphCount()`); `ShapedText::importFont()`
  adds the font's glyph count to tc-lib-pdf's definition file as `tcLibFont()` did. The README and docs/TC-LIB-PDF.md
  show it.
- Examples on php-pdf: `ShapedText` has the same methods as the one for tc-lib-pdf (docs/DOMPDF-AND-PHP-PDF.md).

## 1.0.1 (2026-12-11)

- Examples: `glyphRunContent()` (examples/helpers.php) writes the shaped glyphs with tc-lib-pdf's public API
  (tc-lib-pdf as released; tested with 8.90.1 and 8.85.1); the README and docs/TC-LIB-PDF.md show it.
- Examples: `glyphRunContent()` records a glyph that brings no text as the character the font maps to it, so that
  tc-lib-pdf's own text functions can use the same glyph in the same font (U+200B when no character maps to it).
- Examples: `tcLibFont()` adds the font's glyph count to tc-lib-pdf's definition file when tc-lib-pdf-font did not write
  it (fonts without variation sequences), so that a glyph drawn for other characters gets a code of its own in the
  ToUnicode map.
- Examples for Dompdf and php-pdf, without changing either library (docs/DOMPDF-AND-PHP-PDF.md).
- docs/HARFBUZZ_MAP.md: the state of each function as it is (same, differs, missing, to check).
- composer.json: the license is an SPDX expression for every part: MIT, MIT-Modern-Variant (HarfBuzz's "Old MIT")
  and Unicode-3.0 (data from the Unicode Character Database).
- packages/harfbuzz/composer.json: the license as one SPDX expression; homepage and source point to this repository.

## 1.0.0 (2026-12-10)

First public release.

- OpenType text shaping in pure PHP, ported from HarfBuzz 12.3.2, for every script HarfBuzz shapes with OpenType: its
  default shaper and its specific shapers (Thai and Lao, Indic, Khmer, Myanmar, the Universal Shaping Engine and its 88
  scripts, Arabic and Syriac, Hebrew, Hangul); right-to-left scripts shaped right to left.
- Results identical to HarfBuzz 12.3.2's OpenType shaper for 222 of 226 fonts (109,057 comparisons over 83 scripts), on
  69,182 targeted cases, and on 4,755 of HarfBuzz's 4,763 runnable test cases; the differences are fonts with Apple AAT
  tables and the `rand` feature (see README, Known differences from HarfBuzz).
- Options of `shape()`: `language` (BCP 47; the font's language system as HarfBuzz selects it, including tags of several
  subtags such as `zh-Hant`, `zh-HK`) and `bot` (beginning of a paragraph).
- `Shaper::languageTags()`, `hasLanguageForms()`, `needsHarfBuzz()` (a font with Apple AAT tables), `glyphTexts()`,
  `shapedCharClass()` and `unitsPerEm()`; `Unicode::script()`, `gc()`, `isMark()` and `codepoints()`. Line breaking is
  not part of the library: callers use ICU (the intl extension).
- Unicode properties from bundled Unicode 17.0 data (data/Unicode.php, made by tools/gen-unicode.py from the Unicode
  Character Database): the same results on every PHP build.
- Truncated or corrupt fonts raise a `RuntimeException`; reads are bounds-checked, and nesting, operations and buffer
  growth are limited as in HarfBuzz.
- HarfBuzz itself, compiled to PHP (`wasm/harfbuzz.php`, `OpenTypeShaper\Wasm\HarfBuzzCompiled`; in the git repository,
  not in the library's release): the reference of the tools that compare this library with HarfBuzz, and a way to shape
  fonts with Apple AAT tables.
- Strict types throughout; mago lint and static analysis report nothing; every ported method names its HarfBuzz function
  (docs/HARFBUZZ_MAP.md).
