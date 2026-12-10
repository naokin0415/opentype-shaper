# Tools

For maintaining the library: checking it against HarfBuzz, generating its data from HarfBuzz and Unicode, following a
new HarfBuzz version, and making the release archives. Using the library needs none of them; they are not in its
releases (the archive `opentype-shaper-tools-<version>.tar.gz` has them with tests/). Each file begins with its usage.

## Checking against HarfBuzz

| Tool | What it does |
|---|---|
| `verify/verify-all.sh` | the full verification, after every change: unit tests, HarfBuzz's own tests, all fonts with corpus, random and mixed text, PHP warnings, malformed fonts, hostile text (docs/VERIFY.md) |
| `verify/server-run.sh` | the same on a server in one go: fetches the fonts and HarfBuzz's test data, then runs `verify-all.sh` |
| `verify/collect-hb-tests.py`, `verify/hbsuite.php`, `verify/known-hbsuite.tsv` | HarfBuzz's own test cases, and the differences known (AAT fonts, the `rand` feature) |
| `verify/fonts.php`, `verify/warnings.php`, `verify/fuzzfont.php`, `verify/fuzztext.php` | the steps of `verify-all.sh`: fonts, PHP warnings, malformed fonts, hostile text |
| `selfcheck.php` | your own fonts and texts against HarfBuzz compiled to PHP (`wasm/harfbuzz.php`) |
| `compare.php` | the fonts of `fonts.tsv` against native HarfBuzz (PHP FFI), with the texts of `corpus/`; `known-differences.tsv` lists the expected differences |
| `fetch-fonts.php`, `fonts.tsv`, `rtl-fonts.tsv` | downloads the test fonts at pinned commits and checks their SHA-256 |
| `targeted/` | 69,182 targeted cases (joiners, mark sequences, variation sequences, test fonts for rare paths) with HarfBuzz's results: `check.php`, run by tests/TargetedTest.php; `make-ref.php` makes `ref.json` again |
| `HarfBuzzReference.php` | native HarfBuzz through PHP FFI, for `compare.php`, `make-fixtures.php` and `targeted/make-ref.php` |

## Test fixtures

| Tool | What it does |
|---|---|
| `make-fixtures.php` | records HarfBuzz's results for the texts of tests/fixtures/*.json |
| `make-edge-fixtures.py`, `make-format-fonts.py`, `make-script-fixtures.php`, `make-script-fixtures.py`, `gen-symbol-fonts.py` | test fonts and texts for paths the corpus does not reach, one OpenType format each, every script, symbol cmaps |

## Data from HarfBuzz and Unicode (data/)

| Tool | Makes |
|---|---|
| `gen-unicode.py` (with `ucd/`) | data/Unicode.php: Script and General_Category |
| `gen-ucd-data.php` (with `ucd-dump.cc`) | the Unicode data the shapers use, as HarfBuzz has it |
| `gen-indic-data.php` (with `hb-indic-categories.cc`) | data/IndicData.php |
| `make-use-data.py` (with `use-dump.cc`) | data/UseData.php: the Universal Shaping Engine categories |
| `gen-emoji-data.php` (with `emoji-dump.cc`) | data/ExtendedPictographic.php |
| `gen-arabic.py` (with `ucd/BidiMirroring.txt`), `gen-arabic-fallback.py`, `gen-arabic-pua.py` | data/ArabicData.php, ArabicFallback.php, ArabicPua.php |
| `gen-scripts.py`, `gen-shaped-scripts.py` | data/Scripts.php, data/ShapedScripts.php |
| `make-language-tags.py` | data/LanguageTags.php, data/LanguageTagsComplex.php |
| `make-vowel-constraints.py` | data/VowelConstraints.php |

## Following HarfBuzz

| Tool | What it does |
|---|---|
| `verify/hb-latest.sh` | whether a newer HarfBuzz release exists |
| `verify/hb-update.sh`, `verify/hb-worklist.py` | builds another HarfBuzz version, verifies the library against it, and lists the HarfBuzz functions changed, with their counterparts here (docs/VERIFY.md) |
| `harfbuzz/check-map.php`, `harfbuzz/side.php` | the `@harfbuzz` tags of the port and docs/HARFBUZZ_MAP.md; a method beside the HarfBuzz functions it follows |
| `wasm2php.php` | compiles HarfBuzz built for WebAssembly (wasm/build-harfbuzz.sh) to PHP: wasm/harfbuzz.php |

## Releases

| Tool | What it does |
|---|---|
| `make-dist.sh` | the release archives: the library; HarfBuzz compiled to PHP as the package `tuh/opentype-shaper-harfbuzz` (planned); the tools with the tests |
