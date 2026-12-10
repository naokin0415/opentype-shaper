# Running the full verification

`tools/verify/verify-all.sh` compares the library with HarfBuzz compiled to PHP on everything available; run it after every
change, on a machine with several CPU cores (one core: about two hours; eight cores: about 15 minutes).

## On a server, in one go

    tools/verify/server-run.sh /path/work        # RESUME=1 to continue an interrupted run

downloads the fonts (tools/fonts.tsv, tools/rtl-fonts.tsv: pinned commits, SHA-256), HarfBuzz's test data of the version
of wasm/harfbuzz.php and PHPUnit 9 if needed, then runs verify-all.sh on all cores. Needs PHP 8.2+ (64-bit), Python 3,
git and curl.

Use a git clone: the library's release archive leaves tools/, tests/, wasm/ and packages/ out (.gitattributes
export-ignore). Offline: give a work directory filled on another machine (its fonts, rtl and
HarfBuzz test data); nothing is downloaded, and without PHPUnit step 1 is skipped.

## Requirements

- PHP 8.2 or later, 64-bit, with mbstring (intl optional); PHPUnit 9 (`PHPUNIT=/path/to/phpunit` if not in vendor/)
- Python 3 (collecting HarfBuzz's test cases), git, curl
- The corpus fonts: `php tools/fetch-fonts.php <dir>` downloads the fonts of tools/fonts.tsv (checked by SHA-256)
- HarfBuzz's source tree of the version the compiled HarfBuzz was built from (its test data): `git clone --depth 1 --branch 12.3.2 https://github.com/harfbuzz/harfbuzz.git`.
  The own shapers follow the same version (12.3.2), so this one run verifies both
- Optional: right-to-left fonts in a directory (Arabic, Hebrew, Syriac by file name), for OTS_RTL_FONTS

## Verify

    HB_SRC=/path/harfbuzz-12.3.2 OTS_FONTS=/path/fonts OTS_RTL_FONTS=/path/rtl JOBS=$(nproc) tools/verify/verify-all.sh

Steps: 1 unit tests (targeted inputs included), 2 HarfBuzz's tests (known differences: tools/verify/known-hbsuite.tsv),
3 all fonts (corpus, random and mixed text; known: tools/known-differences.tsv), 4 PHP warnings, 5 malformed fonts (this
library and the compiled HarfBuzz; only RuntimeException is acceptable), 6 hostile text (ill-formed UTF-8, random code
points, runs of thousands of marks: no other exception, at most 2 s plus 1 ms per byte, the same results from both engines). Exit
status 0 when everything passed. `SEED=<n>` tries other random and mixed strings (use a new seed now and then; give it to
reproduce a failure); `STEPS=345`, `SAMPLE=5`, `RANDOM_STRINGS=60` for quicker partial runs. Details are left in `$WORK`.

A nightly job (cron or CI) is enough: `SEED=$(date +%j) ... verify-all.sh || mail -s "opentype-shaper verification failed" ...`

## Follow a new HarfBuzz version

`tools/verify/hb-latest.sh` tells whether a newer HarfBuzz release exists (exit status 1 then); run it with the nightly
job. Check the latest release before choosing a version to follow; a newer one is not always the choice (the version of a
current LTS distribution is easy to verify against with its `hb-shape`).

    WASI_SDK=/path/wasi-sdk-25.0 PHP84=php8.4 OTS_FONTS=... OTS_RTL_FONTS=... tools/verify/hb-update.sh <new version> /path/harfbuzz-12.3.2

builds the new version, compiles it to PHP, verifies against it and writes `worklist.md` (changed HarfBuzz functions next
to the port's, from docs/HARFBUZZ_MAP.md). With `INSTALL=1` the new build replaces wasm/harfbuzz.php. Then port the
worklist items, rerun verify-all.sh against the new version until it passes, and release: a version follows a new
HarfBuzz only when the whole verification passes against it.
