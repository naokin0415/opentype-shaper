#!/bin/bash
# Follow a new HarfBuzz version: build it, compile it to PHP, verify the library against it, and list the HarfBuzz
# changes to port.
#   tools/verify/hb-update.sh <tag, e.g. 10.0.0> <old harfbuzz tree>
# Environment: WASI_SDK (wasi-sdk directory), PHP84 (PHP for wasm2php: 8.3 or later), OTS_FONTS, OTS_RTL_FONTS, WORK.
# Results: $WORK/harfbuzz-<tag>.php (the compiled HarfBuzz), $WORK/verify.log, $WORK/worklist.md.
# The new build replaces wasm/harfbuzz.php only when INSTALL=1 (review the verification and worklist first).
set -eu
TAG=$1; OLD=$2; ROOT=$(cd "$(dirname "$0")/../.." && pwd); WORK=${WORK:-$(mktemp -d)}; mkdir -p "$WORK"
SRC=$WORK/harfbuzz-$TAG
[ -d "$SRC" ] || git clone -q --depth 1 --branch "$TAG" https://github.com/harfbuzz/harfbuzz.git "$SRC"
echo "== build $TAG"; "$ROOT/wasm/build-harfbuzz.sh" "$WASI_SDK" "$SRC" "$WORK/harfbuzz-$TAG.wasm"
echo "== compile to PHP"; ${PHP84:-php8.4} "$ROOT/tools/wasm2php.php" "$WORK/harfbuzz-$TAG.wasm" "$WORK/harfbuzz-$TAG.php" 'OpenTypeShaper\HarfBuzz'
echo "== verify against $TAG"
set +e
OPENTYPE_SHAPER_HARFBUZZ_PHP=$WORK/harfbuzz-$TAG.php HB_SRC=$SRC WORK=$WORK/verify "$ROOT/tools/verify/verify-all.sh" | tee "$WORK/verify.log"; status=${PIPESTATUS[0]}
set -e
echo "== worklist"; python3 "$ROOT/tools/verify/hb-worklist.py" "$OLD" "$SRC" "$ROOT/docs/HARFBUZZ_MAP.md" > "$WORK/worklist.md"; tail -1 "$WORK/worklist.md"
if [ "${INSTALL:-0}" = 1 ]; then cp "$WORK/harfbuzz-$TAG.php" "$ROOT/wasm/harfbuzz.php"; cp "$WORK/harfbuzz-$TAG.wasm" "$ROOT/wasm/harfbuzz.wasm"; echo "installed HarfBuzz $TAG"; fi
echo "verification exit $status (a difference is ported before the release that follows the new version)"
