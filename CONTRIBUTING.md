# Contributing

## Reporting a difference

Reports of differences from HarfBuzz 12.3.2 are the most useful contribution: give the PHP version and `PCRE_VERSION`,
the font (file, or its name and version), the text as code points, and HarfBuzz's output (`hb-shape --show-flags
--cluster-level=0 font.ttf text`) if you can. `php tools/selfcheck.php font.ttf --texts=file.txt` (PHP 8.1 or later, 64-bit,
in a git checkout of this repository) compares the library with HarfBuzz on your font and lists the
differences.

## Setting up

    git clone https://github.com/naokin0415/opentype-shaper.git
    cd opentype-shaper
    composer install
    composer test

Some tests need the fonts of the comparison corpus (`php tools/fetch-fonts.php fonts/`, then `OTS_FONTS=fonts`); they
are skipped without them. docs/ARCHITECTURE.md describes how the library is built, tests/README.md the tests and the
fixtures, tools/README.md the tools, docs/VERIFY.md the full verification.

## Pull requests

Pull requests are welcome for defects. Each change must:

- keep the results identical to HarfBuzz 12.3.2: run `tools/verify/verify-all.sh` (docs/VERIFY.md) and give its summary;
- come with a PHPUnit test (`composer test`);
- pass `mago fmt --check`, `mago lint` and `mago analyze` without findings (mago 1.60.2, `mago.toml`: src,
  packages/harfbuzz/src and tests; PHPUnit from `composer install` for the tests); a finding is suppressed only by a
  `@mago-expect` pragma with the reason next to it;
- follow docs/HARFBUZZ_MAP.md: a port keeps the name and the order of HarfBuzz's function it follows, so that a newer
  HarfBuzz can be followed.

Generated files (data/*.php, wasm/harfbuzz.php) and the expected results in tests/fixtures/*.json are made by the tools
in tools/, not by hand: add a text to a fixture, then record HarfBuzz's result with `tools/make-fixtures.php`.

Security issues: see SECURITY.md (reported privately, not in an issue).

By contributing you agree that your contribution is licensed under the MIT license of this project.
