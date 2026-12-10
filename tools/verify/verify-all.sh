#!/bin/bash
# Full verification of opentype-shaper against HarfBuzz compiled to PHP, to run after every change:
#   tools/verify/verify-all.sh
# Environment:
#   HB_SRC        HarfBuzz source tree with its tests (test/shape/data), required for step 2
#   OTS_FONTS     directory of the corpus fonts (tools/fetch-fonts.php), required for steps 3 and 4
#   OTS_RTL_FONTS directory of right-to-left fonts (optional; Arabic, Hebrew, Syriac by file name)
#   OPENTYPE_SHAPER_HARFBUZZ_PHP  the compiled HarfBuzz to compare with (default wasm/harfbuzz.php)
#   JOBS (4), RANDOM_STRINGS (300 random strings per font; not RANDOM, which bash sets), WORK (a temporary directory),
#   STEPS (123456: the steps to run), SAMPLE (1: every n-th font only, for a quick check), SEED (0: another value tries
#   other random and mixed strings; give it to reproduce a run), RESUME=1 (continue an interrupted run in the same WORK)
# Steps: 1 unit tests (targeted inputs included), 2 HarfBuzz's tests, 3 all fonts (corpus, random, mixed text), 4 PHP
# warnings, 5 malformed fonts (both engines), 6 hostile text (ill-formed UTF-8, random code points, long runs; both engines,
# FUZZ_TEXTS per font, default 60). Exit status 0 only if every step passed (known differences excepted).
set -u
ROOT=$(cd "$(dirname "$0")/../.." && pwd); V=$ROOT/tools/verify
WORK=${WORK:-$(mktemp -d)}; JOBS=${JOBS:-4}; RANDOM_N=${RANDOM_STRINGS:-300}; PHP=${PHP:-php}
P="$PHP -d xdebug.mode=off -d memory_limit=3G"; fail=0; mkdir -p "$WORK"; STEPS=${STEPS:-123456}; SAMPLE=${SAMPLE:-1}
step() { [[ $STEPS == *$1* ]]; }
log() { echo "== $*"; }
if step 1; then log "1 unit tests"
(cd "$ROOT" && $P vendor/bin/phpunit 2>/dev/null || $P "${PHPUNIT:-phpunit}" --bootstrap tests/bootstrap.php tests) > "$WORK/unit.txt" 2>&1
grep -E "^OK|^Tests:" "$WORK/unit.txt" | tail -1; grep -q "^OK\|^Tests:.*Skipped" "$WORK/unit.txt" && ! grep -q "FAILURES\|ERRORS" "$WORK/unit.txt" || fail=1
fi
if [ -n "${HB_SRC:-}" ] && step 2; then
  log "2 HarfBuzz's tests ($HB_SRC)"
  python3 "$V/collect-hb-tests.py" "$HB_SRC" "$WORK/hbtests.json" && $P "$V/hbsuite.php" "$WORK/hbtests.json" "$V/known-hbsuite.tsv" "$WORK/hbsuite.json" || fail=1
elif step 2; then log "2 skipped (HB_SRC not set)"; fi
if [ -n "${OTS_FONTS:-}" ] && step 3; then
  log "3 all fonts"
  awk -F'\t' -v d="$OTS_FONTS" 'NR>1 && $1!~/^#/ {print $1"\t"d"/"$2}' "$ROOT/tools/fonts.tsv" > "$WORK/fonts.tsv"
  for f in ${OTS_RTL_FONTS:+$OTS_RTL_FONTS/*.ttf}; do k=arab; case $f in *Hebrew*|*David*|*Frank*) k=hebr;; *Syriac*) k=syrc;; esac; printf '%s\t%s\n' $k "$f"; done >> "$WORK/fonts.tsv"
  for f in "$ROOT"/tests/fixtures/kern/*; do case $f in *latn*|*cff*|*lig-*) k=latn;; *arab*) k=arab;; *hebr*) k=hebr;; *syrc*) k=syrc;; *) continue;; esac; printf '%s\t%s\n' $k "$f"; done >> "$WORK/fonts.tsv"
  awk -v s=$SAMPLE '(NR - 1) % s == 0' "$WORK/fonts.tsv" > "$WORK/fonts.sel" && mv "$WORK/fonts.sel" "$WORK/fonts.tsv"
  [ "${RESUME:-0}" = 1 ] && [ -f "$WORK/part_00" ] || { rm -f "$WORK"/part_*; split -n l/$JOBS -d "$WORK/fonts.tsv" "$WORK/part_"; }   # RESUME=1: continue a run
  for p in "$WORK"/part_??; do $P "$V/fonts.php" "$p" "$p.json" "$RANDOM_N" > "$p.log" 2>&1 & done; wait
  $P -r '
    $known = []; foreach (file($argv[1], FILE_IGNORE_NEW_LINES) as $l) if ($l !== "" && $l[0] !== "#") $known[explode("\t", $l)[0]] = 1;
    $n = $m = 0; $bad = [];
    foreach (array_slice($argv, 2) as $f) foreach (json_decode(file_get_contents($f), true) ?: [] as $font => $r) {
      if (!isset($r["st"])) { $bad[] = basename($font) . " error"; continue; }
      foreach ($r["st"] as [$a, $b]) { $n += $a; $m += $b; }
      $miss = array_sum(array_map(fn($p) => $p[0] - $p[1], $r["st"]));
      if ($miss && !isset($known[basename($font)])) $bad[] = basename($font) . " $miss " . json_encode($r["ex"][0] ?? null, JSON_UNESCAPED_UNICODE);
    }
    echo "fonts: $m/$n match; unexpected differences on ", count($bad), " fonts\n"; foreach ($bad as $b) echo "  NEW $b\n"; exit($bad ? 1 : 0);' "$ROOT/tools/known-differences.tsv" "$WORK"/part_??.json || fail=1
  if step 4; then log "4 PHP warnings"
  $P "$V/warnings.php" "$WORK/fonts.tsv" "${HB_SRC:+$WORK/hbtests.json}" || fail=1
  fi
elif step 3; then log "3, 4 skipped (OTS_FONTS not set)"; fi
if step 5; then log "5 malformed fonts"
K=$ROOT/tests/fixtures/kern
for spec in "latn-kern.ttf|kern|AVAWA To.F, AV" "latn-kern.ttf|glyf|$(printf 'a\u0301\u0323e\u0308 i\u0302')" "latn-kern.ttf|loca|$(printf 'a\u0301\u0323e\u0308')" \
            "cff-nogpos.otf|CFF |$(printf '\u03b1\u0301\u03b2\u0313A\u0308 Va')" "arab-fallback.ttf|cmap|$(printf '\u0628\u0633\u0645 \u0627\u0644\u0644\u0647')" \
            "hebr-nogpos.ttf|GSUB|$(printf '\u05e9\u05c1\u05b8 \u05d1\u05bc')" "lig-a.ttf|GSUB|$(printf 'f\u0301i\u0300 fix')" "syrc-dflt.ttf|GPOS|$(printf '\u0710\u0712\u0713')"; do
  IFS='|' read -r font tag text <<< "$spec"
  $P "$V/fuzzfont.php" "$K/$font" "$tag" 200 "$text" || fail=1
  $P "$V/fuzzfont.php" "$K/$font" "$tag" 200 "$text" harfbuzz || fail=1
done
fi
if step 6; then log "6 hostile text"
F=$ROOT/tests/fixtures/fonts; K=$ROOT/tests/fixtures/kern
SEED=${SEED:-1} $P "$V/fuzztext.php" "${FUZZ_TEXTS:-60}" $F/{deva,beng,guru,gujr,orya,taml,telu,knda,mlym,sinh,thai,lao,khmr,mymr,tibt}.ttf \
  $K/{latn-kern,latn-kern-mark,arab-kern,arab-fallback,hebr-gposdflt,hebr-nogpos,syrc-dflt}.ttf || fail=1
fi
log "seed ${SEED:-0}"
log "result: $([ $fail = 0 ] && echo PASS || echo FAIL)  (details in $WORK)"
exit $fail
