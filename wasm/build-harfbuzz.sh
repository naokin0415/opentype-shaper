#!/bin/bash
# Build HarfBuzz as WebAssembly (wasm32-wasip1 reactor), compiled to PHP for the self-check and the verification.
#   wasm/build-harfbuzz.sh <wasi-sdk directory> <harfbuzz source tree> [output]
# Tested with wasi-sdk 25.0 and HarfBuzz 8.5.0 and 12.3.2. HarfBuzz: "Old MIT" license (see LICENSE-HARFBUZZ).
set -e
W=$1; HB=$2; OUT=${3:-$(dirname "$0")/harfbuzz.wasm}
EXP=""
for f in malloc free hb_version_string hb_blob_create hb_blob_destroy hb_face_create hb_face_destroy hb_face_get_upem \
         hb_font_create hb_font_destroy hb_buffer_create hb_buffer_destroy hb_buffer_add_utf8 hb_buffer_guess_segment_properties \
         hb_buffer_set_flags hb_language_from_string hb_buffer_set_language hb_shape hb_buffer_get_length \
         hb_buffer_get_glyph_infos hb_buffer_get_glyph_positions; do EXP="$EXP -Wl,--export=$f"; done
"$W/bin/clang++" --target=wasm32-wasip1 --sysroot="$W/share/wasi-sysroot" -Os -fno-exceptions -fno-rtti -DHB_NO_MT -DHB_NO_MMAP \
  -mexec-model=reactor $EXP -I"$HB/src" "$HB/src/harfbuzz.cc" -o "$OUT"
echo "$OUT: $(wc -c < "$OUT") bytes"
