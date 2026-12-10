# How the library is built

For maintainers: where each part of HarfBuzz's shaping lives here, and where to make a change. docs/HARFBUZZ_MAP.md
maps the code function by function; this page gives the overview.

## The public API

`src/Shaper.php` and `src/Unicode.php` are the public API (README, API). `Shaper` reads the options, adds the dotted
circle for `bot`, retries without a GSUB or GPOS table found broken while shaping (as HarfBuzz drops a table that fails
its sanitizer), and hands the text to the shapers of `src/Internal`. Nothing in `src/Internal` is public API.

## The shapers: one class chain

HarfBuzz chooses a shaper for each run (hb_ot_shaper_categorize). Here the shapers are one chain of classes; each
handles the scripts it owns and passes the others to its parent:

| Class | Shapes | HarfBuzz |
|---|---|---|
| `ArabicShaper` | right-to-left text: Arabic and Syriac (joining), Hebrew, other right-to-left scripts with the default shaper | hb-ot-shaper-arabic.cc, hb-ot-shaper-hebrew.cc |
| `UseShaper` | the 88 scripts of the Universal Shaping Engine, fonts with Indic3 tags (`dev3`, ...) | hb-ot-shaper-use.cc |
| `SeaShaper` | Khmer, Myanmar | hb-ot-shaper-khmer.cc, hb-ot-shaper-myanmar.cc |
| `IndicShaper` | Devanagari, Bengali, Gurmukhi, Gujarati, Oriya, Tamil, Telugu, Kannada, Malayalam | hb-ot-shaper-indic.cc |
| `OtShaper` | everything else: the default shaper, Thai and Lao, Hangul; and the pipeline the others use | hb-ot-shape.cc, hb-ot-shaper-thai.cc, hb-ot-shaper-hangul.cc |

`Shaper` creates an `ArabicShaper` for each font; its `shape()` is the entry point of the chain. A subclass overrides
the steps that differ in HarfBuzz (syllables, reordering, features and stages), and calls back into `OtShaper` for the
rest. A font made for `DFLT` or `latn` is shaped with the default shaper whatever the script, as HarfBuzz does.

## OtShaper and its parts

`OtShaper` holds the shaping pipeline of hb-ot-shape.cc (`shape()`: code points and clusters, normalization, the
features in stages, GSUB, positions, GPOS, fallbacks). Its other parts are traits, one file each:

| Trait | Contents | HarfBuzz |
|---|---|---|
| `OtShaperFontTables` | cmap (and variation sequences), hmtx, GDEF, the legacy kern table, glyph extents | hb-ot-cmap-table.hh and the other table files |
| `OtShaperLayoutTables` | GSUB/GPOS scripts, language systems, features and lookups; Coverage, ClassDef; language tags | hb-ot-layout.cc, hb-ot-map.cc, hb-ot-tag.cc |
| `OtShaperMatching` | lookup flags and glyph skipping, ligature components, (chained) context rules | hb-ot-layout-gsubgpos.hh |
| `OtShaperLookups` | feature stages, the GSUB and GPOS subtables, value records, attachments | hb-ot-layout.cc, OT/Layout/GSUB, OT/Layout/GPOS |
| `OtShaperNormalize` | decomposition, mark reordering, recomposition, variation sequences | hb-ot-shape-normalize.cc |
| `OtShaperFallback` | marks positioned without GPOS, spaces without glyphs, zeroed mark widths, hidden default ignorables | hb-ot-shape-fallback.cc, hb-ot-shape.cc |
| `OtShaperThaiHangul` | the Thai and Lao shaper, Hangul jamo | hb-ot-shaper-thai.cc, hb-ot-shaper-hangul.cc |

Small helpers: `Bytes` (big-endian reads, a `RuntimeException` past the data), `Files` (reads without PHP warnings),
`CmapRanges` (cmap format 13), `CffExtents` and `CffPath` (extents of CFF glyphs).

The buffer is a PHP array of glyph records (`OtShaper` names its fields in the `Glyph` type at the top of the class);
clusters are UTF-8 byte offsets, as in HarfBuzz's default cluster level.

## Data

`data/*.php` are tables generated from HarfBuzz's source and the Unicode Character Database (tools/README.md names the
generator of each); they are loaded on first use. They are not edited by hand: to follow a new HarfBuzz or Unicode
version, run their generators.

## Where to make a change

- A difference from HarfBuzz: find the HarfBuzz function (docs/HARFBUZZ_MAP.md, `tools/harfbuzz/side.php`), change the
  method that ports it, keep its name and the order of its steps, and add a fixture that fails before the change
  (tests/README.md).
- A new script or shaper in HarfBuzz: the data first (data/Scripts.php from `tools/gen-scripts.py`), then the class
  that owns that kind of script.
- Following a new HarfBuzz version: docs/VERIFY.md, *Follow a new HarfBuzz version*.

Every change is checked against HarfBuzz with `tools/verify/verify-all.sh` before it is merged.
