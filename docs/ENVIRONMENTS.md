# Testing on other PHP builds

The results must not depend on the PHP build. The library takes Unicode properties (Script, General_Category) from its
bundled Unicode 17.0 data (data/Unicode.php, the version of HarfBuzz 12.3.2), not from the PCRE library PHP was built
with: Linux distributions link the system PCRE, official Windows binaries and many static builds bundle their own, and
their Unicode versions differ (PCRE 10.42: Unicode 14; 10.44: Unicode 15). With PCRE's properties, text beginning with a
character added in Unicode 15 (e.g. U+11B00, Devanagari extended A) would be shaped as HarfBuzz shapes it with PCRE
10.44 but not with PCRE 10.42.

What still depends on the build: the intl extension (ICU), which callers may use for line breaking (not this library),
and 64-bit integers for HarfBuzz compiled to PHP (packages/harfbuzz/src/HarfBuzzCompiled.php: not on 32-bit builds,
where the library itself runs).

## Procedure
1. Record the build: `php -r 'echo PHP_VERSION, " ", PCRE_VERSION, " ", PHP_INT_SIZE * 8, "-bit\n";'`
2. Run the tests with that PHP (fonts of the corpus in OTS_FONTS for tests/TargetedTest.php):
   `OTS_FONTS=/path/to/corpus php vendor/bin/phpunit` (or a PHPUnit phar)
3. The targeted cases alone: `php tools/targeted/check.php . ` must report no failure beyond tools/targeted/known.json.
4. Compare the results of two builds: they must be identical (check.php prints the failing cases).

Builds tried:

| PHP | PCRE | Unicode in PCRE | intl | Result |
|---|---|---|---|---|
| 8.2.35, 8.3.6, 8.4.27 (Ubuntu packages) | 10.42 (system) | 14 | ICU 74.2 | all tests; 69,182 targeted cases as HarfBuzz |
| 8.4.16 (pmmp/PHP-Binaries, static) | 10.44 (bundled) | 15 | none | all tests; 69,182 targeted cases as HarfBuzz |

Note: with the pmmp build, PHPUnit crashed (segmentation fault) unless PCRE's JIT was turned off (`-d pcre.jit=0`);
the library's own code ran without that setting.

On Windows: the official binaries from windows.php.net bundle PCRE; run steps 1 to 4 in a command prompt with them.
