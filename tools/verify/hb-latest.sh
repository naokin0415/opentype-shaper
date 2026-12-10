#!/bin/bash
# Is the bundled HarfBuzz the newest release? Prints both versions; exit 1 when a newer release exists.
#   tools/verify/hb-latest.sh        (needs git and access to github.com)
# Choosing the version: newer is not always the choice (e.g. the version of a current LTS distribution is easy to verify
# against with its hb-shape); this only tells you that one exists. Then follow it with tools/verify/hb-update.sh.
set -eu
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
bundled=$(sed -n 's/.*from harfbuzz-\([0-9.]*\)\.wasm.*/\1/p' "$ROOT/wasm/harfbuzz.php" | head -1)
latest=$(git ls-remote --tags --refs https://github.com/harfbuzz/harfbuzz.git | sed -n 's#.*refs/tags/\([0-9]*\.[0-9]*\.[0-9]*\)$#\1#p' | sort -V | tail -1)
echo "bundled HarfBuzz ${bundled:-unknown}, latest release ${latest:-unknown}"
[ -n "$latest" ] && [ "$bundled" != "$latest" ] && [ "$(printf '%s\n%s\n' "$bundled" "$latest" | sort -V | tail -1)" = "$latest" ] && exit 1
exit 0
