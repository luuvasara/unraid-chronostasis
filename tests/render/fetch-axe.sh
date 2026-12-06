#!/bin/bash
# fetch-axe.sh - axe-core for the Plugins tab harness (tests/.work/axe.min.js), pinned by version and sha256. Not part
# of this repository.
set -euo pipefail
HERE=$(cd "$(dirname "$0")/../.." && pwd)
VER=4.14.1
SUM=29348999450cdf2849a8e70b7912fc2da85a849da39c0d0d5394f51d4a9ed95c
OUT=$HERE/tests/.work/axe.min.js
[ -f "$OUT" ] && echo "$SUM  $OUT" | sha256sum -c --quiet - 2>/dev/null && { echo "$OUT"; exit 0; }
mkdir -p "$HERE/tests/.work"
curl -fsS --retry 2 -o "$OUT.tmp" "https://unpkg.com/axe-core@$VER/axe.min.js"
echo "$SUM  $OUT.tmp" | sha256sum -c --quiet - || { echo "fetch-axe: checksum differs" >&2; rm -f "$OUT.tmp"; exit 1; }
mv "$OUT.tmp" "$OUT"; echo "$OUT"
