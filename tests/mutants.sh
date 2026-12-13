#!/bin/bash
# mutants.sh SUITE [FIXTURES FEED] - break the code on purpose, one change at a time, in a copy of the repository, and
# check that the suite fails each time ("killed"). A mutant the suite does not catch ("SURVIVED") fails this script.
# SUITE: plugins (unit.sh + render/plugins-test.sh; needs php and Chrome) or conflicts (conflicts-test.sh; needs php
# and strace, FIXTURES and FEED as for conflicts-test.sh). Run in a container on a test machine, never on a server.
set -uo pipefail
HERE=$(cd "$(dirname "$0")/.." && pwd)
SUITE=${1:?plugins or conflicts}; FX=${2:-}; FEED=${3:-}
W=${MUTANT_WORK:-$HERE/tests/.work/mutants}; rm -rf "$W"; mkdir -p "$W"
P=src/usr/local/emhttp/plugins/unraid-chronostasis
fail=0; n=0; killed=0
# mutant NAME FILE OLD NEW TEST: replace OLD (must occur once) by NEW in FILE, run TEST in the copy, expect failure
mutant() {
  local name=$1 file=$2 old=$3 new=$4 test=$5 M=$W/m
  rm -rf "$M"; mkdir -p "$M"
  (cd "$HERE" && cp -a src tests CHANGELOG.md README.md LICENSE build.sh unraid-chronostasis.plg "$M/") 2>/dev/null
  rm -rf "$M/tests/.work"; mkdir -p "$M/tests/.work"
  [ -d "$HERE/tests/.work/webgui" ] && cp -a "$HERE/tests/.work/webgui" "$M/tests/.work/"
  [ -f "$HERE/tests/.work/axe.min.js" ] && cp "$HERE/tests/.work/axe.min.js" "$M/tests/.work/"
  if ! php -r '$f=$argv[1]; $s=file_get_contents($f); if (substr_count($s,$argv[2])!==1) exit(1); file_put_contents($f, str_replace($argv[2],$argv[3],$s));' "$M/$file" "$old" "$new"; then
    echo "FAIL mutant $name: the text to change is not in $file exactly once"; fail=1; return
  fi
  n=$((n + 1))
  case $test in
    unit) bash "$M/tests/unit.sh" >"$W/$name.log" 2>&1 ;;
    plugins) bash "$M/tests/render/plugins-test.sh" >"$W/$name.log" 2>&1 ;;
    conflicts) CC_WORK=$M/tests/.work/conflicts bash "$M/tests/conflicts-test.sh" "$FX" "$FEED" >"$W/$name.log" 2>&1 ;;
  esac
  local rc=$?
  if [ $rc -ne 0 ]; then killed=$((killed + 1)); echo "ok   mutant $name killed: $(grep -m1 '^FAIL' "$W/$name.log" | cut -c1-150)"
  else echo "FAIL mutant $name SURVIVED (log $W/$name.log)"; fail=1; fi
}
if [ "$SUITE" = plugins ]; then
  mutant no-escape "$P/include/plugins.php" "function cc_h(\$s): string { return htmlspecialchars((string)\$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }" "function cc_h(\$s): string { return (string)\$s; }" plugins
  mutant any-link "$P/include/plugins.php" "preg_match('#^(https://[^\\s()<>\"\\']+)(.*)\$#s', \$ref, \$m) && cs_http_url(\$m[1]) !== ''" "preg_match('#^([a-z]+:[^\\s()<>\"\\']+)(.*)\$#s', \$ref, \$m)" plugins
  mutant share-raw-key "$P/include/plugins.php" "\$safeKey((string)(\$f['shareKey'] ?? '(hidden)'))" "\$safeKey((string)(\$f['key'] ?? '(hidden)')) . ''" plugins
  mutant share-private-listed "$P/include/plugins.php" "if (!empty(\$p['public']) && preg_match" "if (preg_match" plugins
  mutant sharekey-err "$P/include/conflicts.php" "return isset(\$pub[\$m[1]]) ? \$key : 'err-(private plugin)';" "return \$key;" plugins
  mutant no-post-only "$P/include/action.php" "if ((\$_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') cs_out(405" "if (false) cs_out(405" plugins
  mutant no-lock "$P/scripts/chronostasis" 'flock -n 9 || { echo "A plugin check is already running."; exit 3; }' 'true' plugins
  mutant button-stays-on "$P/assets/plugins.js" "    check.disabled = true;" "    check.disabled = false;" plugins
  mutant state-not-running "$P/include/lib.php" "\$held = !flock(\$fh, LOCK_SH | LOCK_NB);" "\$held = false; flock(\$fh, LOCK_SH | LOCK_NB);" plugins
  mutant kb-gate-no-recheck "tests/kb-gate.php" "&& \$e['recheck'] < \$today)" "&& false)" unit
  mutant kb-gate-no-private "tests/kb-gate.php" "if (preg_match_all(\$local, \$raw, \$m))" "if (false && preg_match_all(\$local, \$raw, \$m))" unit
  mutant heuristic-back "$P/include/conflicts.php" "  private function fuseLayers(): void" "  private const H = 'heuristic';
  private function fuseLayers(): void" unit
  mutant private-note-shipped "$P/include/plugins.php" "/* unraid-chronostasis: the Plugins tab." "/* see notes/DESIGN.md:12. unraid-chronostasis: the Plugins tab." unit
  # 2026.12.11c (audit T2): overlaps only, gone pools left out, times written out when the page is shown
  mutant overlap-by-count "$P/include/conflicts.php" "is_array(\$x) && in_array(\$x['rule'] ?? '', self::TT_OVERLAP, true)" "is_array(\$x)" unit
  mutant gone-pools-kept "$P/include/conflicts.php" "if (\$this->ttGone(\$j)) \$gone[\$j['id']] = true;" "" unit
  mutant other-fs-kept "$P/include/conflicts.php" "return preg_match('/^[a-z0-9]{2,12}\$/', \$fs) && \$fs !== 'auto' && \$fs !== \$want;" "return false;" unit
  mutant weekday-at-check "$P/include/conflicts.php" "', first {{at:' . (int)\$x['window'][0] . '}}'" "', next ' . date('D H:i', (int)\$x['window'][0])" unit
  mutant age-at-check "$P/include/conflicts.php" "\"/boot{\$x[0]}, written {{at:\" . (\$this->now - \$x[1]) . '}}'" "\"/boot{\$x[0]}, \" . intdiv(\$x[1], 60) . ' min ago'" unit
  mutant facts-raw "$P/include/plugins.php" "cc_fact_html(cs_fact(\$x, \$now)," "cc_fact_html(\$x," unit
  mutant no-old-report-note "$P/include/plugins.php" "\$old = \$r && (\$t = strtotime" "\$old = false && (\$t = strtotime" unit
  mutant script-facts-raw "$P/scripts/conflicts.php" "cs_fact(\$x, time())" "\$x" unit
  mutant future-age "$P/include/lib.php" "if (\$t === false || \$t > \$now + 60) return '';" "if (\$t === false) return '';" unit
elif [ "$SUITE" = conflicts ]; then
  [ -n "$FX" ] && [ -n "$FEED" ] || { echo "usage: mutants.sh conflicts FIXTURES FEED"; exit 2; }
  mutant reads-mnt "$P/include/conflicts.php" "  private function cron(): void
  {" "  private function cron(): void
  {
    @file_exists(\$this->p('/mnt/disk1/f'));" conflicts
  mutant writes-file "$P/include/conflicts.php" "  private function cron(): void
  {" "  private function cron(): void
  {
    @file_put_contents(\$this->p('/boot/config/cc-mutant'), 'x');" conflicts
  mutant runs-program "$P/include/conflicts.php" "  private function cron(): void
  {" "  private function cron(): void
  {
    @exec('true');" conflicts
  mutant no-sharekey "$P/include/conflicts.php" "    foreach (\$this->findings as &\$f) \$f['shareKey'] = self::shareKey(\$f['key'], \$pub);" "" conflicts
  mutant self-scan "$P/include/conflicts.php" "if (\$n === 'unraid-chronostasis') { \$this->code[\$n] = []; continue; }" "" conflicts
  mutant flash-any-folder "$P/include/conflicts.php" "if (!preg_match('#^/config/plugins/([^/]+)/#', \$rel, \$m)) { \$other = (\$other ?? 0) + 1; continue; }" "if (!preg_match('#^/config/plugins/([^/]+)/#', \$rel, \$m)) \$m = [1 => '/boot/config'];" conflicts
  mutant flash-packages "$P/include/conflicts.php" "if (preg_match('/\\.(t[gx]z|md5|sha256|plg)\$/i', \$rel))" "if (false)" conflicts
  mutant no-deprecated "$P/include/conflicts.php" "\"\$n-deprecated\"" "\"\$n-depr\"" conflicts
  # 2026.12.07b detectors and the deferral to Fix Common Problems
  mutant fcp-ignores-scan-list "$P/include/conflicts.php" "\$checks = array_values(array_filter(array_unique(\$m[1]), fn(\$n) => isset(\$listed[\$n])));" "\$checks = array_values(array_unique(\$m[1]));" conflicts
  mutant sysdir-no-mode "$P/include/conflicts.php" "if (\$st['mode'] & 0022) \$why[]" "if (false) \$why[]" conflicts
  mutant split-any-pip "$P/include/conflicts.php" "if (\$a !== '' && \$b !== '' && \$a !== \$b) \$split[]" "if (\$b !== '') \$split[]" conflicts
  mutant perl-any-version "$P/include/conflicts.php" "if ((int)\$m[1] !== (int)\$pm[1]) \$bad[]" "if (true) \$bad[]" conflicts
  mutant shared-own-folder "$P/include/conflicts.php" "\$others = array_diff_key(\$copies[\$r['name']] ?? [], [\$o['plugin'] => true]);" "\$others = \$copies[\$r['name']] ?? [];" conflicts
  mutant version-note-any-plugin "$P/include/conflicts.php" "\$title . ' ' . implode(' ', \$facts))) continue;" "\$title . ' ' . implode(' ', \$facts) . ' ' . implode(' ', array_keys((array)(\$kb['verified'] ?? []))))) continue;" conflicts
else echo "unknown suite $SUITE"; exit 2; fi
echo "mutants ($SUITE): $killed of $n killed"
exit $fail
