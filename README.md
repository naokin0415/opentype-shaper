# opentype-shaper

[![tests](https://github.com/naokin0415/opentype-shaper/actions/workflows/tests.yml/badge.svg)](https://github.com/naokin0415/opentype-shaper/actions/workflows/tests.yml)
[![Packagist](https://img.shields.io/packagist/v/tuh/opentype-shaper)](https://packagist.org/packages/tuh/opentype-shaper)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

**In short.** Give it text and an OpenType font; it returns the glyphs to draw and where to draw them, as HarfBuzz does.
Hand these to a PHP library that draws glyphs by their index, such as
[tc-lib-pdf](https://github.com/tecnickcom/tc-lib-pdf) (a small class of the examples draws them with its public API),
and Hindi, Thai, Khmer, Arabic, Sinhala, Tibetan and the other complex scripts come out right in the PDF, as searchable
text. Pure PHP 8.1 or later with mbstring: no native library, no external program.

```php
use OpenTypeShaper\Shaper;

// opentype-shaper: which glyphs to draw, and where
$shaped = Shaper::forFont('NotoSansDevanagari-Regular.ttf')->shape('हिन्दी');
// $shaped['glyphs'] = [[glyph id, x offset, y offset, x advance, cluster], ...], in font units

// tc-lib-pdf, with ShapedText of the examples
require 'examples/tc-lib-pdf/ShapedText.php';
define('K_PATH_FONTS', '/path/to/converted-fonts/');
$pdf = new \Com\Tecnick\Pdf\Tcpdf();
$pdf->addPage();
$hindi = new ShapedText($pdf, 'NotoSansDevanagari-Regular.ttf', K_PATH_FONTS);
$hindi->line('हिन्दी', 20, 40, 18);                            // x 20 mm, baseline 40 mm from the top, 18 pt
$hindi->paragraph($longText, 20, 60, 170, 12, 7, 'left');     // broken into lines 170 mm wide, 7 mm apart
```

`ShapedText` is a class of the examples (tc-lib-pdf as released, tested with tc-lib-pdf 8.90.1 and 8.85.1), not part of
this library; it also breaks lines and handles right-to-left text (UAX #9). Examples for [php-pdf](https://github.com/dskripchenko/php-pdf)
(the same class) and [Dompdf](https://github.com/dompdf/dompdf) (a PDF backend, for HTML):
[docs/DOMPDF-AND-PHP-PDF.md](docs/DOMPDF-AND-PHP-PDF.md). [docs/TC-LIB-PDF.md](docs/TC-LIB-PDF.md) explains how it
works, and [examples/tc-lib-pdf.php](examples/tc-lib-pdf.php) is the complete example.

**What it is for.** Many writing systems cannot be printed by placing one glyph per character: in Hindi, Thai, Khmer,
Arabic or Sinhala, letters join, change shape, combine into new forms and are reordered, and the font holds the rules
for this. Applying them is *text shaping*, which browsers and word processors do with HarfBuzz. Most PDF libraries of
PHP have no such step, so PDFs made with them show these languages broken. This library brings HarfBuzz's shaping to
plain PHP, so that a PHP application can draw any of these languages correctly in a PDF (or in an image, with a drawing
library that draws glyphs by their index).

![The names of 39 languages in their own scripts, shaped by this library and drawn by
tc-lib-pdf](docs/images/languages.png)

*Drawn by [examples/languages.php](examples/languages.php) with tc-lib-pdf, Noto and DejaVu fonts.*

It was written for a PDF engine for [REDCap](https://projectredcap.org), the web application that many universities and
hospitals use to collect research data, so that its PDFs are printed correctly in the languages of people around the
world. It does not depend on REDCap: any PHP application can use it.

OpenType text shaping in **pure PHP**, a port of HarfBuzz 12.3.2 checked against HarfBuzz itself, for **every script
HarfBuzz shapes with OpenType**: its default shaper (Latin, Greek, Cyrillic, CJK, Ethiopic, ...) and its specific
shapers — Thai and Lao; the Indic shaper (Devanagari, Bengali, Gurmukhi, Gujarati, Oriya, Tamil, Telugu, Kannada,
Malayalam); Khmer; Myanmar; the Universal Shaping Engine for its 88 scripts (Sinhala, Tibetan, Javanese, Balinese,
Sundanese, Tai Tham, Chakma, Mongolian, N'Ko, Adlam, Brahmi, Grantha, Newa, ... and fonts with Indic3 tags such as
`dev3`); Arabic and Syriac; Hebrew; Hangul. Right-to-left scripts (Arabic, Hebrew, Syriac, Thaana, N'Ko, Adlam, Mandaic,
Samaritan, ...) are shaped right to left.

It turns text into positioned glyphs (glyph ids, offsets, advances) the way HarfBuzz does: syllable analysis, reordering
(pre-base matras, reph, Khmer coeng ro, Myanmar medial ra, ...), joining forms, Hangul jamo composition, and the font's
OpenType GSUB/GPOS features.
Use it to draw these scripts correctly in PDFs generated with PHP (docs/TC-LIB-PDF.md: with tc-lib-pdf).

It does shaping only, and depends on no PDF library: PHP's PDF libraries either do no OpenType shaping
([tc-lib-pdf](https://github.com/tecnickcom/tc-lib-pdf), [TCPDF](https://github.com/tecnickcom/TCPDF),
[Dompdf](https://github.com/dompdf/dompdf)) or have it built in and inseparable ([mPDF](https://github.com/mpdf/mpdf)).
See *Using it in a PDF*.

- **No PHP extension** beyond mbstring and PCRE, **no FFI, no external program, no native library**, and no
  platform-specific code (tested on Linux; docs/ENVIRONMENTS.md describes how to check another build, e.g. on Windows).
- **Results identical to HarfBuzz 12.3.2's OpenType shaper** — glyphs, positions, and clusters — for **222 of 226
  fonts** (109,057 comparisons over 83 scripts): Noto Sans/Serif for each script, Google Fonts families from many
  foundries, and right-to-left fonts (Arabic, Urdu Nastaliq, Hebrew, Syriac); including fonts with old-style script tags
  (`deva`, `telu`, ...), duplicate kerning pairs, and alternates called from `rclt`. The other 4 fonts contain Apple AAT
  tables (`morx`), which HarfBuzz uses instead of OpenType; this library uses OpenType only.
- **HarfBuzz's own tests**: 4,755 of the 4,763 runnable cases identical; the 8 others are AAT fonts and the `rand`
  feature.
- **Also identical with invisible characters**: ZWJ, ZWNJ, CGJ, soft hyphen, word joiner and variation selectors
  inserted at random positions into every test string (differences only in the AAT fonts and in one Myanmar sequence,
  see Known differences); for the same fonts without GPOS or without GDEF; for Indic fonts with Indic3 tags; and for
  variation sequences (cmap format 14), reverse chaining substitution, Thai PUA fallback, fonts without a dotted circle,
  missing space characters, and invalid lookup types and formats.
- **Robust against broken fonts**: truncated or corrupt fonts raise a `RuntimeException` (reads are bounds-checked;
  nesting, operations and buffer growth are limited as in HarfBuzz), with no PHP warnings and no endless work.
- **Also identical on 69,182 targeted cases** (tools/targeted), among them test fonts made for paths no corpus font
  reaches: old-spec Indic fonts, pair positioning with two value records, a Devanagari font without half forms.
- **The same results on every PHP build**: Unicode properties come from bundled Unicode 17.0 data (the version of
  HarfBuzz 12.3.2), not from the PCRE PHP was built with (see docs/ENVIRONMENTS.md).
- About 9,600 lines of PHP (strict types; mago lint and static analysis), a port of HarfBuzz's shapers (MIT).

## Documentation

| Page | For |
|---|---|
| This README | installing, using the API, the features and known differences, the scope and support |
| [CHANGELOG.md](CHANGELOG.md) | the changes of each version |
| [CONTRIBUTING.md](CONTRIBUTING.md), [SECURITY.md](SECURITY.md) | reporting a difference, sending a change, reporting a security issue |
| [docs/TC-LIB-PDF.md](docs/TC-LIB-PDF.md) | drawing shaped text in a PDF with tc-lib-pdf, with an example |
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | how the library is built, and where to make a change |
| [docs/HARFBUZZ_MAP.md](docs/HARFBUZZ_MAP.md) | each HarfBuzz function and the method that ports it |
| [tests/README.md](tests/README.md) | the tests and their fixtures, and how to add a case |
| [tools/README.md](tools/README.md) | the tools: checking against HarfBuzz, generating the data, following HarfBuzz, releases |
| [docs/VERIFY.md](docs/VERIFY.md) | the full verification against HarfBuzz, and following a new HarfBuzz version |
| [docs/ENVIRONMENTS.md](docs/ENVIRONMENTS.md) | checking the library on another PHP build |

## Installation
```
composer require tuh/opentype-shaper
```
PHP 8.1 or later (64-bit or 32-bit), with mbstring; tested in CI on PHP 8.1 to 8.5. No other extension, no native
library.

Without Composer: take `src/` and `data/` (the source archive of a release on GitHub leaves the tests and tools out)
and register an autoloader for the namespace `OpenTypeShaper\`:
```php
spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'OpenTypeShaper\\')) {
        $file = '/path/to/opentype-shaper/src/' . str_replace('\\', '/', substr($class, 15)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
```

## Usage
```php
use OpenTypeShaper\Shaper;

$shaper = Shaper::forFont('/path/to/NotoSansDevanagari-Regular.ttf');
$result = $shaper->shape('मैं सहमत हूँ');
// $result['upem']   = 1000
// $result['glyphs'] = [[glyph id, x offset, y offset, x advance, cluster], ...]
//   in font units; cluster = UTF-8 byte offset of the first character of the glyph's cluster
```
To draw: for each glyph, place it at (pen x + x offset, pen y + y offset) and advance the pen by x advance
(scale font units by font size / upem). Embed the font so that glyph ids can be used (e.g., Identity-H in PDF).

One call shapes one run of one script and one font (split mixed text into such runs first); right-to-left scripts come
out in visual order, ready to draw from left to right.

## API

`OpenTypeShaper\Shaper` (one font):

| Method | Returns |
|---|---|
| `Shaper::forFont($path)` | the shaper of a font file, kept for later calls (`new Shaper($path)` makes a new one); a font of a collection is `file.ttc#index`. Throws `RuntimeException` if the file is not a TrueType/OpenType font |
| `->shape($text, $options = [])` | `['upem' => units per em, 'glyphs' => [[glyph id, x offset, y offset, x advance, cluster], ...]]` for one line of UTF-8 text. Throws `RuntimeException` if the font is broken |
| `->unitsPerEm()` | the font's units per em |
| `->glyphTexts()` | the text each glyph stands for (`[glyph id => text]`), from the cmap and from the substitutions that make the other glyphs (conjuncts, ligatures, contextual forms): for a PDF's ToUnicode map |
| `->hasLanguageForms($bcp47, $scriptTag = 'hani')` | whether the font has forms of its own for that language in that OpenType script (e.g. Japanese, Chinese or Korean forms of Han characters) |
| `Shaper::languageTags($bcp47)` | the OpenType language system tags of a BCP 47 tag, as HarfBuzz maps them (`'mr'` → `['MAR ']`, `'zh-HK'` → `['ZHH ']`) |
| `Shaper::needsHarfBuzz($path)` | whether the font has Apple layout tables (`morx`, `kerx`, `trak`), which HarfBuzz uses instead of OpenType: then only HarfBuzz gives its results (see *HarfBuzz compiled to PHP*) |
| `Shaper::shapedCharClass($set = 'port')` | a PCRE character class (without brackets, for `/u` patterns) of the characters that need a shaper: `'port'` the scripts with a shaper of their own and the right-to-left scripts, `'rtl'` the right-to-left scripts |

Options of `shape()`:

- `'language' => 'mr'`: a BCP 47 language tag; the font's forms for that language are used, as HarfBuzz does with the
  buffer language (e.g. Marathi forms in a Devanagari font).
- `'bot' => true`: the text begins a paragraph; a combining mark at its start is then drawn on a dotted circle
  (U+25CC), as browsers do. Without it the text is taken as part of a longer text.

`OpenTypeShaper\Unicode` (the bundled Unicode 17.0 data, the same on every PHP build):

| Method | Returns |
|---|---|
| `Unicode::script($cp)` | the script, as named in Scripts.txt (`'Devanagari'`, `'Common'`, `'Inherited'`; `'Unknown'` if unassigned) |
| `Unicode::gc($cp)` | the general category (`'Lo'`, `'Mn'`, ...; `'Cn'` if unassigned) |
| `Unicode::isMark($cp)` | whether the character is a mark (Mn, Mc, Me) |
| `Unicode::codepoints($text)` | `[[code point, byte offset], ...]`, decoded as HarfBuzz decodes UTF-8 (each byte of an ill-formed sequence is one U+FFFD) |

Splitting text into runs: one way is to take the characters of `shapedCharClass()` (and the spaces and marks between
them) with `Unicode::script()` to group them by script, shape each run with a font that has its characters, and draw the
other text as usual.

```php
use OpenTypeShaper\Shaper;

$shaper = Shaper::forFont('/path/to/NotoSansDevanagari-Regular.ttf');
$marathi = $shaper->shape('क्षत्रिय', ['language' => 'mr']);
$scale = 12 / $marathi['upem'];                       // 12 pt
$x = 0.0;
foreach ($marathi['glyphs'] as [$gid, $dx, $dy, $advance, $cluster]) {
    // draw glyph $gid at ($x + $dx * $scale, $dy * $scale)
    $x += $advance * $scale;
}
```

## Using it in a PDF
Embed the font as a CID font whose character codes are glyph ids (Identity-H), and draw each glyph at the position the
shaper gives. `$shaper->glyphTexts()` gives the characters each glyph stands for (for the ToUnicode map, so that the
text can be searched and copied); the advance widths of the glyphs (/W) are the font's own (hmtx). docs/TC-LIB-PDF.md
shows how with [tc-lib-pdf](https://github.com/tecnickcom/tc-lib-pdf), with a complete example
(`examples/tc-lib-pdf.php`).
docs/DOMPDF-AND-PHP-PDF.md has examples for [Dompdf](https://github.com/dompdf/dompdf) (HTML, through a PDF backend of
its own) and [php-pdf](https://github.com/dskripchenko/php-pdf). All of them break lines (UAX #14 with intl) and handle
right-to-left text (UAX #9) without changing the PDF library.

## Tests
```
composer install
composer test
```
`tests/fixtures/*.json` hold texts and HarfBuzz's results for the fonts in `tests/fixtures/fonts` (subsets of Noto and
Google Fonts, and fonts modified to reach rare code paths; see `tests/fixtures/fonts/FONTS.md`). Fixtures
cover the paths where a port most easily departs from HarfBuzz. tests/README.md describes each test and how to add a case.

The comparison with HarfBuzz on full fonts is in `tools/` (tools/README.md lists every tool):
```
php tools/fetch-fonts.php fonts/             # the fonts of tools/fonts.tsv (pinned URLs, SHA-256 checked)
php tools/compare.php fonts/                 # every string of tools/corpus/<script>.json in the fonts of its script
php tools/compare.php fonts/ --fuzz=2 --seed=2027 --show=3   # with invisible characters inserted at random
```
`tools/known-differences.tsv` lists the fonts with expected differences; the exit status is 1 for any other. To add
texts or check against another HarfBuzz version, add `{"text": "...", "glyphs": []}` entries and run `php
tools/make-fixtures.php` (needs the PHP FFI extension and libharfbuzz; FFI is allowed in the CLI with PHP's defaults).

## Font collections

A font of a collection (TTC, OTC) is named `file.ttc#index` (0 for the first) and read in place.

## Performance
About 3–13 ms per 100 characters (PHP 8.3), depending on the script and font. Cache results for repeated texts.

## Status of features
| Feature | Supported |
|---|---|
| GSUB: single, multiple, ligature, context (formats 1–3), chaining context (formats 1–3), extension | yes |
| GSUB: alternate (first alternate, as with a feature value of 1) | yes |
| GSUB: reverse chaining | yes |
| GPOS: single, pair, mark-to-base, mark-to-ligature, mark-to-mark, context/chaining context, extension | yes |
| GPOS: cursive attachment | yes |
| Indic: syllables, reph, half/below/post/pre-base forms, matra reordering, vowel constraints, ZWJ/ZWNJ | yes |
| Indic: old-spec script tags (`deva`, `beng`, `telu`, ... without the `2` variant) | yes |
| Fonts without GDEF glyph classes (classes synthesized from Unicode, as HarfBuzz does) | yes |
| Khmer, Myanmar shapers | yes |
| Universal Shaping Engine: all 88 scripts HarfBuzz sends to it, and fonts with Indic3 tags (`dev3`, `gjr3`, ...) | yes |
| Arabic joining: Arabic and Syriac shaper; joining scripts of the USE (Mongolian with its free variation selectors, N'Ko, Adlam, Mandaic, ...) | yes |
| Right to left: mirroring (`rtlm`), `rtla`, cursive attachment; Hebrew shaper; other right-to-left scripts with the default shaper | yes |
| Hangul shaper: jamo composition and decomposition, tone marks, `ljmo`/`vjmo`/`tjmo` | yes |
| Joiners and other default-ignorable characters in matching (HarfBuzz's skipping rules, per-feature manual joiners) | yes |
| Normalization: decomposition, mark reordering (HarfBuzz's modified classes), recomposition, CGJ, variation selectors | yes |
| Variation sequences (cmap format 14) | yes |
| Fallbacks: missing spaces and U+2011, Thai PUA glyphs for fonts without Thai GSUB, Arabic presentation forms, mark positions without GPOS | yes |
| Legacy `kern` table (fonts without a GPOS kern feature) | yes |
| Default shaper for fonts made for `DFLT` or `latn` | yes |
| Variable fonts (default instance only) | partly |
| Apple AAT (`morx`, `kerx`, `trak`) and Graphite tables | no (the OpenType tables of such fonts are used; `Shaper::needsHarfBuzz()` tells applications to use HarfBuzz) |
| Vertical text, user features (turning features on or off) | no |

## HarfBuzz compiled to PHP: checking on your own fonts
`wasm/harfbuzz.php` is HarfBuzz 12.3.2 itself (the version this library's own shapers follow), built for WebAssembly
(`wasm/build-harfbuzz.sh`, `wasm/harfbuzz.wasm`) and translated to PHP source by `tools/wasm2php.php` (a compiler from
WebAssembly to PHP: one PHP function per WebAssembly function; it reads the WebAssembly with the decoder of
`wasm/waddiwasi`). It runs on PHP 8.1 or later, 64-bit, with no extension, about 3 to 13 ms per line (about 6 times as
long as this library; loading the 6 MB file takes 0.25 s, 0.02 s with OPcache, which needs about 27 MB of its memory).
Every memory access is bounds-checked (a bad pointer is a WebAssembly trap, i.e. an exception, never a write past the
memory). The class `OpenTypeShaper\Wasm\HarfBuzzCompiled` calls it; the verification compares this library with it.

It is not in this library's releases, and this library does not need it: a git checkout of this repository has it
(`wasm/harfbuzz.php` and the class in `packages/harfbuzz/src`, loaded by `tests/bootstrap.php` or the autoloader of
`composer install`). A Composer package of its own, `tuh/opentype-shaper-harfbuzz` (`tools/make-dist.sh` makes it), is
planned. With it:

- `php tools/selfcheck.php your-font.ttf [--texts=file.txt] [--language=mr]` compares this library with HarfBuzz on your
  fonts and texts and lists any difference.
- Fonts with Apple AAT tables (`Shaper::needsHarfBuzz()`) can be shaped with HarfBuzz itself.

```php
use OpenTypeShaper\Shaper;
use OpenTypeShaper\Wasm\HarfBuzzCompiled;

$withHarfBuzz = class_exists(HarfBuzzCompiled::class) && HarfBuzzCompiled::available();
$result = $withHarfBuzz && Shaper::needsHarfBuzz($font)
    ? HarfBuzzCompiled::get()->shape($font, $text, $options)   // the same form of result as Shaper::shape()
    : Shaper::forFont($font)->shape($text, $options);
```

## Verification and following HarfBuzz

The tools and tests are in this repository, not in the library's release archive (`tools/make-dist.sh` also makes
`opentype-shaper-tools-<version>.tar.gz`, which unpacks over the library). `tools/harfbuzz/side.php <Class::method>`
shows a method beside its HarfBuzz functions (HB_SRC: the HarfBuzz source), and `docs/HARFBUZZ_MAP.md` maps them
function by function.

`tools/verify/verify-all.sh` runs every check against HarfBuzz compiled to PHP (unit tests, HarfBuzz's own tests, all
fonts, PHP warnings, malformed fonts and hostile text for both engines); run it after every change (`HB_SRC`,
`OTS_FONTS`, `SEED` for other strings; see docs/VERIFY.md).
`tools/verify/hb-update.sh <version> <old tree>` builds another HarfBuzz version, verifies against it and lists the
changes to port; a release follows a new HarfBuzz only when the whole verification passes against it.

## Known differences from HarfBuzz
Found by the tests above and left as they are, because they do not occur in real text:
- Myanmar: two pre-base vowels in one syllable (U+1031 and U+1084) are ordered differently.
- Three or more default-ignorable characters in a row inside a syllable can give other clusters (Bengali, Oriya).
- Myanmar: ZWJ or ZWNJ after ra, followed by a syllable that starts with a virama (an invalid sequence): a contextual
  alternate of ra is applied (Noto Sans Myanmar).

Fonts that declare new-spec Indic tags over old-spec lookups (GNU FreeSerif and FreeSans: `dev2`, `bng2`, ... with
the very lookups of `deva`, `beng`, ...) come out with visible viramas from HarfBuzz and from this library alike, as
in browsers that shape with HarfBuzz.

Not covered (HarfBuzz behavior outside the scope of this library):
- Apple AAT and Graphite tables, instances of variable fonts other than the default, vertical text, user features,
  HarfBuzz's Zawgyi shaper (only for text explicitly tagged with the private script Qaag).
- The `rand` feature (random alternates).

## Scope and support

This library is maintained by Naoki Nakamura (Medical IT Center, Tohoku University Hospital).

- **Maintained**: shaping of the scripts above with OpenType fonts as HarfBuzz 12.3.2 shapes them, for horizontal text,
  with the options of `shape()`; the public API (`Shaper`, `Unicode`); PHP 8.1 to 8.5, 64-bit and 32-bit builds,
  whatever their PCRE.
- **Provided as is**: HarfBuzz compiled to PHP (`wasm/`, `packages/harfbuzz`), for checking the library and for fonts
  with AAT tables. The MIT license allows any use.
- **Out of scope**: see *Not covered* above (AAT and Graphite, instances of variable fonts other than the default,
  vertical text, user features...).
- **Reporting a difference**: give the PHP version and `PCRE_VERSION`, the font (file, or its name and version), the
  text as code points, and HarfBuzz's output (`hb-shape`) if you can (CONTRIBUTING.md; the issue form asks for these).
  A difference from HarfBuzz 12.3.2 in scope is a defect. Following a newer HarfBuzz is considered when we move to it.
- **Versions**: semantic versioning for the public API (`Shaper`, `Unicode`, and `Wasm\HarfBuzzCompiled`); the classes
  of `OpenTypeShaper\Internal` are not part of it. Results may change in a minor version when they come closer to
  HarfBuzz's. `Shaper::VERSION` is the library's version.

## License
MIT (see `LICENSE`). Parts are ported from HarfBuzz ("Old MIT", see `LICENSE-HARFBUZZ`); data derived from the Unicode
Character Database is under the Unicode License v3 (`LICENSE-UNICODE`); HarfBuzz compiled to PHP (`wasm/`,
`packages/harfbuzz`) also contains code of wasi-libc, musl and libc++ (`LICENSE-WASI-LIBC`); the test fonts are under
the SIL Open Font License (`tests/fixtures/fonts/FONTS.md`).
