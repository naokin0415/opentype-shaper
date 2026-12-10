# Changelog

This project follows [Semantic Versioning](https://semver.org) for its public API (README, Scope and support).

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
