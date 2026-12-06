#!/bin/bash
# bundle.sh OUT.php - one self-contained PHP file (detectors + knowledge base + command line) to pipe into `php` on a
# server over SSH, so nothing is copied onto the server: ssh root@HOST 'php -d memory_limit=768M -- --json' < OUT.php
set -euo pipefail
HERE=$(cd "$(dirname "$0")/../.." && pwd); P=$HERE/src/usr/local/emhttp/plugins/unraid-chronostasis
OUT=${1:?out file}
{
  echo '<?php'
  echo "/* Chronostasis plugin conflicts, read-only bundle built $(date -u +%FT%TZ) from $(git -C "$HERE" rev-parse --short HEAD) */"
  sed '1d' "$P/include/conflicts.php"
  printf '$CC_KB = json_decode(%s, true);\n' "$(php -r 'var_export(file_get_contents($argv[1]));' "$P/include/conflicts-kb.json")"
  sed -e '1d' -e "s#^require_once dirname(__DIR__) . '/include/conflicts.php';##" \
      -e 's#^\$kb = isset(\$o\[.kb.\]) ? json_decode((string)file_get_contents(\$o\[.kb.\]), true) : null;#$kb = $CC_KB;#' "$P/scripts/conflicts.php"
} >"$OUT"
php -l "$OUT" >/dev/null
grep -q '^\$kb = \$CC_KB;' "$OUT" || { echo "bundle: knowledge base not wired" >&2; exit 1; }
echo "$OUT"
