#!/bin/sh
# Release archives: opentype-shaper-<version>.tar.gz (the library: src, data, licenses; .gitattributes leaves tools/,
# tests/, wasm/ and packages/ out), opentype-shaper-harfbuzz-<version>.tar.gz (HarfBuzz compiled to PHP,
# wasm/harfbuzz.php, with packages/harfbuzz) and opentype-shaper-tools-<version>.tar.gz (tools/ and tests/: the comparison with HarfBuzz, the
# side-by-side view, the HarfBuzz map check and the verification scripts; unpacked over the library, the same top folder).
# Usage: tools/make-dist.sh <output directory> [git ref, default HEAD]
set -eu
OUT=$1; REF=${2:-HEAD}
ROOT=$(cd "$(dirname "$0")/.." && pwd)
VER=$(git -C "$ROOT" show "$REF:src/Shaper.php" | sed -n "s/.*const VERSION = '\([^']*\)'.*/\1/p")
mkdir -p "$OUT"
git -C "$ROOT" archive --format=tar.gz --prefix="opentype-shaper-$VER/" -o "$OUT/opentype-shaper-$VER.tar.gz" "$REF"
TMP=$(mktemp -d); P="$TMP/opentype-shaper-harfbuzz-$VER"
mkdir -p "$P"
# these paths are export-ignore for the library's archive: lift that for this one (info/attributes takes precedence)
GD=$(git -C "$ROOT" rev-parse --absolute-git-dir); mkdir -p "$GD/info"; ATTR="$GD/info/attributes"
[ -f "$ATTR" ] && cp "$ATTR" "$TMP/attributes.saved"
printf '/wasm -export-ignore\n/packages -export-ignore\n/LICENSE-WASI-LIBC -export-ignore\n' > "$ATTR"
git -C "$ROOT" archive --format=tar "$REF" packages/harfbuzz wasm LICENSE LICENSE-HARFBUZZ LICENSE-WASI-LIBC | tar -x -C "$TMP"
if [ -f "$TMP/attributes.saved" ]; then mv "$TMP/attributes.saved" "$ATTR"; else rm -f "$ATTR"; fi
mv "$TMP/packages/harfbuzz/"* "$P/"; mv "$TMP/wasm" "$TMP/LICENSE" "$TMP/LICENSE-HARFBUZZ" "$TMP/LICENSE-WASI-LIBC" "$P/"
rm -rf "$P/wasm/build-harfbuzz.sh" "$P/wasm/harfbuzz.wasm" "$P/wasm/waddiwasi"   # the package ships the compiled HarfBuzz only
# the library's LICENSE without its notes on the library's own files (src/Internal, data/, test fonts), with the package's
{ sed '/^---$/,$d' "$P/LICENSE"; printf '%s\n' '---' '' \
  'wasm/harfbuzz.php is HarfBuzz, compiled to WebAssembly and translated to PHP by opentype-shaper' \
  "(tools/wasm2php.php): HarfBuzz's license is in LICENSE-HARFBUZZ; the parts of wasi-libc, musl and libc++ it" \
  'contains are under the licenses in LICENSE-WASI-LIBC.'; } > "$P/LICENSE.new" && mv "$P/LICENSE.new" "$P/LICENSE"
tar -czf "$OUT/opentype-shaper-harfbuzz-$VER.tar.gz" -C "$TMP" "opentype-shaper-harfbuzz-$VER"
rm -rf "$TMP"
# tools and tests, under the library's top folder so that they unpack over it
[ -f "$ATTR" ] && cp "$ATTR" "$OUT/.attributes.saved"
printf '/tools -export-ignore\n/tests -export-ignore\n/phpunit.xml.dist -export-ignore\n' > "$ATTR"
git -C "$ROOT" archive --format=tar.gz --prefix="opentype-shaper-$VER/" -o "$OUT/opentype-shaper-tools-$VER.tar.gz" "$REF" tools tests phpunit.xml.dist
if [ -f "$OUT/.attributes.saved" ]; then mv "$OUT/.attributes.saved" "$ATTR"; else rm -f "$ATTR"; fi
ls -l "$OUT/opentype-shaper-$VER.tar.gz" "$OUT/opentype-shaper-harfbuzz-$VER.tar.gz" "$OUT/opentype-shaper-tools-$VER.tar.gz"
