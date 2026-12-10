#!/bin/bash
# Everything for the full verification on a server, then the verification itself:
#   tools/verify/server-run.sh <work directory>      (again with RESUME=1 to continue an interrupted run)
# Downloads the corpus and right-to-left fonts (checked by SHA-256), HarfBuzz's test data of the version of the bundled
# compiled HarfBuzz, and PHPUnit 9 if needed; then runs verify-all.sh on all cores. SEED defaults to the day of the year.
# Offline: a work directory filled on another machine (fonts, rtl, HarfBuzz test data); nothing is downloaded then
# (without PHPUnit, step 1 is skipped).
set -eu
W=$(mkdir -p "$1" && cd "$1" && pwd); ROOT=$(cd "$(dirname "$0")/../.." && pwd); PHP=${PHP:-php}
$PHP "$ROOT/tools/fetch-fonts.php" "$W/fonts"
$PHP "$ROOT/tools/fetch-fonts.php" "$W/rtl" "$ROOT/tools/rtl-fonts.tsv"
HBV=$($PHP -d memory_limit=2G -r 'require "'"$ROOT"'/tests/bootstrap.php"; echo OpenTypeShaper\Wasm\HarfBuzzCompiled::get()->version();')
[ -d "$W/harfbuzz-$HBV" ] || git clone -q --depth 1 --branch "$HBV" https://github.com/harfbuzz/harfbuzz.git "$W/harfbuzz-$HBV"
PU=${PHPUNIT:-}
if [ -z "$PU" ]; then
  if [ -x "$ROOT/vendor/bin/phpunit" ]; then PU=$ROOT/vendor/bin/phpunit
  elif [ -f "$W/phpunit-9.phar" ] || curl -sSfL -o "$W/phpunit-9.phar" https://phar.phpunit.de/phpunit-9.phar; then PU=$W/phpunit-9.phar
  else rm -f "$W/phpunit-9.phar"; echo "PHPUnit not available (no vendor/, no download): step 1 skipped"; STEPS=${STEPS:-2345}; fi
fi
echo "HarfBuzz $HBV, $(nproc) cores, seed ${SEED:-$(date +%j)}"
HB_SRC=$W/harfbuzz-$HBV OTS_FONTS=$W/fonts OTS_RTL_FONTS=$W/rtl PHPUNIT=$PU JOBS=${JOBS:-$(nproc)} SEED=${SEED:-$(date +%j)} \
  WORK=$W/run RESUME=${RESUME:-0} STEPS=${STEPS:-12345} "$ROOT/tools/verify/verify-all.sh"
