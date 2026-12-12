#!/bin/bash
# plugins-test.sh - the Plugins tab in the local harness (Unraid's stylesheets, headless Chrome), with example reports
# from plugins-fixture.php: every state of the page, hostile strings stay text, Copy report keeps private names out,
# the buttons do what they say, a real check runs end to end, axe-core finds nothing, and screenshots of both themes
# at 1300 and 390 px. Run it in a container (tests/run-tests.sh on the T540p), not on a server.
set -uo pipefail
HERE=$(cd "$(dirname "$0")/../.." && pwd)
P=$HERE/src/usr/local/emhttp/plugins/unraid-chronostasis
W=$HERE/tests/.work/plugins; rm -rf "$W"; mkdir -p "$W"
SHOTS=${SHOTS:-$HERE/tests/.work/render/plugins}; mkdir -p "$SHOTS"
fail=0; ok() { echo "ok   $*"; }; bad() { echo "FAIL $*"; fail=1; }
"$HERE/tests/render/fetch-webgui.sh" >/dev/null || { echo "FAIL fetch webgui"; exit 1; }
AXE=$("$HERE/tests/render/fetch-axe.sh") || { echo "FAIL fetch axe"; exit 1; }
php "$HERE/tests/render/plugins-fixture.php" "$P/include/conflicts-kb.json" "$W/fx" || { echo "FAIL fixture"; exit 1; }
PORT=${PLUGINS_PORT:-18791}
PIDS=(); trap 'for p in "${PIDS[@]}"; do kill "$p" 2>/dev/null; done' EXIT
# scenario NAME PORT THEME REPORT(file or '') [SCRIPT]: one server with its own cache, run and config folders
scenario() {
  local name=$1 port=$2 theme=$3 report=$4 script=${5:-/bin/true}
  local R=$W/$name WR=$W/$name/web; mkdir -p "$WR/plugins" "$R/run" "$R/cache" "$R/config"
  cp -a "$P" "$WR/plugins/"; cp "$HERE/CHANGELOG.md" "$WR/plugins/unraid-chronostasis/"
  cp -a "$HERE/tests/.work/webgui/webGui" "$WR/"
  printf 'csrf_token="TOKEN123"\n' >"$R/var.ini"
  [ -n "$report" ] && cp "$report" "$R/cache/plugins.json"
  env THEME="$theme" WEBROOT="$WR" WEBGUI= CS_VARINI="$R/var.ini" CS_CACHE="$R/cache" CS_RUN="$R/run" CS_CONFIG="$R/config" \
    CS_SCRIPT="$script" CS_NOW=1796633100 CS_PLUGIN_VERSION=2026.12.07a CS_UNRAID_VERSION=7.4.1 AXE_JS="$AXE" \
    php -d date.timezone=Europe/Helsinki -S 127.0.0.1:"$port" -t "$WR" "$HERE/tests/render/router.php" >"$R/php.log" 2>&1 & PIDS+=($!)
  for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$port/" && break; sleep 0.1; done
}
# every Chrome call has a time limit: a page that reloads itself for ever must fail the step, not stop the suite
chrome() { timeout 90 google-chrome --headless=new --disable-gpu --no-first-run --no-default-browser-check --hide-scrollbars --no-sandbox \
             --disable-extensions --disable-component-extensions-with-background-pages \
             --user-data-dir="$(mktemp -d "$W/chrome-profile.XXXXXX")" --virtual-time-budget=${VTB:-4000} "$@" 2>/dev/null; }
dom() { chrome --dump-dom "http://127.0.0.1:$1/?plugins=1${2:-}"; }
text() { sed -E 's/<[^>]*>/ /g; s/&nbsp;/ /g' <<<"$1" | tr -s ' \n' ' '; }
act() { curl -s -w ' %{http_code}' -d "csrf_token=${2-TOKEN123}" -d "action=$1" "http://127.0.0.1:$3/plugins/unraid-chronostasis/include/action.php"; }

# a fake script for the button test: holds the lock for a while, as the real one does while it scans
FAKE=$W/fake-script; cat >"$FAKE" <<EOF
#!/bin/bash
[ "\$1" = plugins ] || exit 2
mkdir -p "$W/none/run"; ( flock "$W/none/run/plugins.lock" sleep 8 ) >/dev/null 2>&1 &
echo "Plugin check started."
EOF
chmod +x "$FAKE"
scenario none $PORT black '' "$FAKE"
scenario report $((PORT + 1)) black "$W/fx/report.json"
scenario white $((PORT + 2)) white "$W/fx/report.json"
scenario clear $((PORT + 3)) black "$W/fx/clear.json"
scenario oldkb $((PORT + 4)) white "$W/fx/oldkb.json"
scenario running $((PORT + 5)) black "$W/fx/report.json"
scenario error $((PORT + 6)) black ''
scenario live $((PORT + 7)) black '' "$P/scripts/chronostasis"
scenario clash $((PORT + 8)) black "$W/fx/clash.json"
scenario clashwhite $((PORT + 9)) white "$W/fx/clash.json"
scenario stale $((PORT + 10)) black "$W/fx/stale.json"
scenario tt $((PORT + 11)) white "$W/fx/tt.json"

# never checked
D=$(dom $PORT); T=$(text "$D")
grep -q 'Not checked yet' <<<"$T" && ok "none: says nothing was checked and what Check now reads" || bad "none: status"
grep -q 'id="cc-copy"[^>]*disabled' <<<"$D" && ok "none: Copy report is off until there is a report" || bad "none: copy enabled"
grep -q 'What is checked' <<<"$T" && grep -q 'Nothing under /mnt or /dev is opened' <<<"$T" && ok "none: the list of checks and the no-wake promise" || bad "none: checks list"

# a report
D=$(dom $((PORT + 1))); T=$(text "$D")
for c in '1 Act now' '2 Check' '3 Good to know' '3 For reference'; do grep -q "$c" <<<"$T" && ok "report: count $c" || bad "report: count $c"; done
[ "$(grep -o '<details class="cc-item' <<<"$D" | wc -l)" = 9 ] && ok "report: 9 findings" || bad "report: findings $(grep -o '<details class="cc-item' <<<"$D" | wc -l)"
[ "$(grep -o '<details class="cc-item[^>]*open' <<<"$D" | wc -l)" = 1 ] && ok "report: only the first finding is open" || bad "report: open count"
grep -q 'Act now .*example.oldtool is blacklisted' <<<"$T" && ok "report: the most important finding comes first" || bad "report: order"
for h in 'What was found' 'Why it matters' 'What to do' 'To undo:' 'Sources' 'Finding id'; do grep -q "$h" <<<"$T" && ok "report: a finding has '$h'" || bad "report: no '$h'"; done
grep -q 'also in Fix Common Problems' <<<"$T" && ok "report: findings Fix Common Problems flags too are tagged" || bad "report: fcp tag"
grep -q '<a href="https://' <<<"$D" && ok "report: a source with an https address is a link" || bad "report: no source link"
grep -q 'href="javascript' <<<"$D" && bad "report: a javascript: link" || ok "report: no javascript: link"
grep -q 'data-pwned' <<<"$(grep -o '<html[^>]*>' <<<"$D")" && bad "report: a hostile string ran" || ok "report: hostile strings did not run"
grep -q '&lt;img src=x' <<<"$D" && grep -q 'EVILQUOTE' <<<"$D" && grep -q '&lt;script&gt;' <<<"$D" && ok "report: hostile strings are shown as text" || bad "report: hostile text missing"
grep -q 'Notes from the check (2)' <<<"$T" && ok "report: notes, closed, with a count" || bad "report: notes"
grep -qi 'runtime finding' <<<"$T" && bad "report: the page names findings by a class key" || ok "report: findings are named by their tags, never by a class key"
grep -q 'no python3 on this server now' <<<"$T" && grep -q 'Related findings python3 is missing, and 2 installed plugins use it (Shared command, Check)' <<<"$T" && ok "report: the requirement says python3 is missing and links the Shared command finding" || bad "report: requirement without python3 not concrete"
grep -q 'class="cc-note"' <<<"$D" && bad "report: stale-knowledge-base note on a current report" || ok "report: no stale note when the knowledge base matches"
grep -qiE '\b(bad|broken|wrong|dangerous)\b' <<<"$(sed -n '/id="cc-root"/,$p' <<<"$T" | sed 's/EVIL[A-Z]*//g')" && bad "report: judging words about plugins" || ok "report: no judging words in the page text"

# Copy report: allow list only
S=$(act pluginsshare TOKEN123 $((PORT + 1)))
grep -q ' 200$' <<<"$S" && grep -q 'Chronostasis plugin check' <<<"$S" && ok "share: text built" || bad "share: $S"
grep -q 'example.private-plugin' <<<"$S" && bad "share: a private plugin name in the text" || ok "share: no private plugin name"
grep -q 'err-(private plugin)' <<<"$S" && grep -q 'flash-(private plugin)' <<<"$S" && ok "share: private ids replaced, the finding kept" || bad "share: replaced ids"
grep -q 'unwake 2026.11.30' <<<"$S" && grep -q 'plus 1 not in Community Applications (not listed)' <<<"$S" && ok "share: public plugins with versions, private ones counted only" || bad "share: plugin list"
grep -qE '/mnt|/boot/config|192\.168|EVIL|<' <<<"$S" && bad "share: a path, address or hostile string" || ok "share: no path, address or hostile string"
grep -q 'Chronostasis 2026.12.07a, Unraid 7.4.1' <<<"$S" && ok "share: versions" || bad "share: versions"
S=$(act pluginsshare BAD $((PORT + 1))); grep -q ' 403$' <<<"$S" && ok "share: a bad token is refused" || bad "share token: $S"
S=$(act plugins '' $((PORT + 1))); grep -q ' 403$' <<<"$S" && ok "check: no token, refused" || bad "check token: $S"
S=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$((PORT + 1))/plugins/unraid-chronostasis/include/action.php?action=plugins"); [ "$S" = 405 ] && ok "check: GET refused" || bad "check GET: $S"
S=$(act pluginsshare TOKEN123 $PORT); grep -q 'No check has run yet' <<<"$S" && ok "share: before any check it says so" || bad "share none: $S"

# 2026.12.11c: times are written out when the page is shown (CS_NOW = 2026-12-07 10:45, 30 min after the check)
T=$(text "$(dom $((PORT + 1)))")
grep -q 'Checked 2026-12-07 10:15 (30 min ago)' <<<"$T" && ok "report: the check's age is shown" || bad "report: no check age"
grep -q 'data.db, written Mon 2026-12-07 10:12 (33 min ago)' <<<"$T" && ok "report: a stored time is written out with its age as of now" || bad "report: flash time"
grep -q '{{at:' <<<"$T" && bad "report: a stored time shown as code" || ok "report: no stored time shown as code"
T=$(text "$(dom $((PORT + 10)))")
grep -q 'Checked 2026-12-05 17:45 (41 h ago)' <<<"$T" && grep -q 'This report is 41 h old' <<<"$T" && ok "stale: a report older than a day says how old it is" || bad "stale: age note"
grep -q 'made by an earlier version of Chronostasis' <<<"$T" && ok "stale: a report from before 2026.12.11c says its times are as they were at the check" || bad "stale: earlier version note"
T=$(text "$(dom $((PORT + 11)))")
grep -q 'for the 7 days after the check of Sat 2026-12-05 17:45 (41 h ago)' <<<"$T" && grep -q 'first Sun 2026-12-06 04:30 (30 h ago)' <<<"$T" && grep -q 'first Tue 2026-12-08 22:00 (in 35 h)' <<<"$T" && ok "tt: Timetable's times with their dates and ages as of now" || bad "tt: times"
grep -q 'made by an earlier version' <<<"$T" && bad "tt: earlier-version note on a current report" || ok "tt: no earlier-version note on a current report"

# all clear, old knowledge base, running, stopped
T=$(text "$(dom $((PORT + 3)))")
grep -q 'Nothing found' <<<"$T" && grep -q 'Nothing found in the checks listed below' <<<"$T" && ok "clear: nothing found, and what was looked at" || bad "clear"
grep -qE '<details class="cc-notes" open(="")?><summary>What is checked' <<<"$(dom $((PORT + 3)))" && ok "clear: the list of checks is open" || bad "clear: checks closed"
T=$(text "$(dom $((PORT + 4)))")
grep -q 'made with the knowledge base of 2026-11-01' <<<"$T" && grep -q 'past recheck date' <<<"$T" && grep -q 'past the date by which they must be read again' <<<"$T" && ok "oldkb: the older knowledge base and the due entry are said" || bad "oldkb"
mkdir -p "$W/running/run"; ( flock "$W/running/run/plugins.lock" sleep 60 ) & PIDS+=($!); sleep 0.5
D=$(dom $((PORT + 5)))
grep -q 'Checking plugins' <<<"$D" && grep -q 'id="cc-check"[^>]*disabled' <<<"$D" && ok "running: says so, Check now is off" || bad "running"
S=$(act pluginsstate TOKEN123 $((PORT + 5))); grep -q '"running":true' <<<"$S" && ok "running: pluginsstate says running" || bad "running state: $S"
printf '{"rc":255}' >"$W/error/run/plugins-last.json"; echo 'PHP Fatal error: Allowed memory size exhausted' >"$W/error/run/plugins.err"
D=$(dom $((PORT + 6)))
grep -q 'role="alert">The last check stopped (exit code 255): PHP Fatal error' <<<"$D" && ok "error: a stopped check is shown with its message" || bad "error"

# Check now in the browser: the button posts, the status changes, the button turns off
D=$(dom $PORT '&do=%23cc-check')
grep -q 'Checking plugins' <<<"$D" && grep -q 'id="cc-check"[^>]*disabled' <<<"$D" && ok "button: Check now starts a check and says so" || bad "button: check"
D=$(dom $((PORT + 1)) '&do=%23cc-copy')
grep -q 'id="cc-share" hidden' <<<"$D" && bad "button: Copy report shows nothing" || ok "button: Copy report shows the text box"

# end to end with the real script: a scan of this container's own / (not Unraid) writes a report the page draws
S=$(act plugins TOKEN123 $((PORT + 7))); grep -q ' 200$' <<<"$S" && ok "live: Check now starts the real script" || bad "live start: $S"
S2=$(act plugins TOKEN123 $((PORT + 7))); grep -q '"running":true.* 409$' <<<"$S2" && ok "live: a second press while it runs is refused, and says it runs" || bad "live second: $S2"
for _ in $(seq 1 120); do act pluginsstate TOKEN123 $((PORT + 7)) | grep -q '"running":false' && break; sleep 1; done
[ -s "$W/live/cache/plugins.json" ] && grep -q '{"rc":0}' "$W/live/run/plugins-last.json" && ok "live: the scan ended with rc 0 and wrote its report" || { bad "live: no report"; cat "$W/live/run/plugins.err"; }
[ ! -s "$W/live/run/plugins.err" ] && ok "live: no PHP messages" || { bad "live: PHP messages"; head -5 "$W/live/run/plugins.err"; }
T=$(text "$(dom $((PORT + 7)))"); grep -qE 'Checked [0-9-]+ [0-9:]+( \([0-9]+ (min|h|days) ago\))? ·' <<<"$T" && ok "live: the page draws the new report" || bad "live: page"
find "$W/live/cache" -mindepth 1 ! -name plugins.json | grep . && bad "live: the scan left other files" || ok "live: the report is the only file the scan wrote"

# 2026.12.07b: new findings, version notes, and what Fix Common Problems checks itself
D=$(dom $((PORT + 8))); T=$(text "$D")
[ "$(grep -o '<details class="cc-item' <<<"$D" | wc -l)" = 8 ] && ok "clash: 8 findings" || bad "clash: findings $(grep -o '<details class="cc-item' <<<"$D" | wc -l)"
grep -q 'Also found by Fix Common Problems' <<<"$T" && grep -q 'Fix Common Problems checks this: blacklistedPluginsInstalled , see its results' <<<"$T" && ok "clash: one line per check Fix Common Problems runs itself" || bad "clash: no FCP pointers"
[ "$(grep -o 'not yet checked in this version' <<<"$T" | wc -l)" = 1 ] && ok "clash: the finding from a newer plugin version than seen is marked, the others are not" || bad "clash: unverified tag count"
grep -q 'System folders' <<<"$T" && ok "clash: the system folder class has its label" || bad "clash: no sysdir label"
grep -q 'also in Fix Common Problems' <<<"$T" && bad "clash: 'also in Fix Common Problems' on a finding FCP does not check" || ok "clash: no FCP tag where FCP lacks the check"
# 2026.12.12: every short name in a listing has its full path as title and tooltip; links between findings
grep -q 'tabindex="0" title="/usr/lib64/perl5/vendor_perl/auto/NetSNMP/OID/OID.so" aria-describedby="cc-p-[0-9]*">NetSNMP/OID/OID.so<' <<<"$D" && grep -q 'title="/var/lib/pkgtools/packages/perl-5.44.0-x86_64-1" aria-describedby="cc-p-[0-9]*">its package record<' <<<"$D" && ok "clash: a perl module and 'its package record' carry their full paths" || bad "clash: perl module tooltips"
n=$(grep -o 'class="cc-pathref"' <<<"$D" | wc -l); m=$(grep -o 'class="cc-pathref" tabindex="0" title="/[^"]*" aria-describedby="cc-p-[0-9]*"' <<<"$D" | wc -l); t=$(grep -o 'class="cc-pathtip" id="cc-p-[0-9]*" role="tooltip">/' <<<"$D" | wc -l)
[ "$n" -ge 9 ] && [ "$n" = "$m" ] && [ "$n" = "$t" ] && ok "clash: $n short names, each focusable with a full path as title and as its tooltip" || bad "clash: short names $n, with title $m, tooltips $t"
grep -q 'python3 3.12.8 is on this server now: /usr/bin/python3, from the plugin cache-mover' <<<"$T" && grep -q 'Related findings pip3 and pip install modules for another python3 than the one that runs (Shared command, Check)' <<<"$T" && ok "clash: the requirement says where python3 comes from and links its Shared command finding" || bad "clash: requirement made concrete"
D=$(dom $((PORT + 8)) '&do=a.cc-jump')
grep -qE 'class="cc-item cc-sev-warning cc-hit" id="cc-f-[0-9a-f]+" open' <<<"$D" && ok "clash: a related-finding link opens and marks the finding it names" || bad "clash: related link did not open its finding"
S=$(act pluginsshare TOKEN123 $((PORT + 8)))
grep -q -- '- checked by Fix Common Problems: blacklistedPluginsInstalled' <<<"$S" && ok "clash share: names the checks left to Fix Common Problems" || bad "clash share: no FCP line"
grep -qE 'unraid-ltfs-2025|net-snmp-5\.9' <<<"$S" && bad "clash share: a package name in the report" || ok "clash share: package names replaced"
# axe-core on the plugin's part of the page, every finding open, both themes and each state
for s in none:$PORT report:$((PORT + 1)) white:$((PORT + 2)) clear:$((PORT + 3)) oldkb:$((PORT + 4)) error:$((PORT + 6)) clash:$((PORT + 8)) clashwhite:$((PORT + 9)) stale:$((PORT + 10)) tt:$((PORT + 11)); do
  n=${s%%:*} p=${s#*:}
  A=$(VTB=8000 dom "$p" '&axe=1&openall=1' | sed -n 's/.*<pre id="axe-out">\(.*\)<\/pre>.*/\1/p')
  [ "$A" = '[]' ] && ok "axe: $n, 0 violations (target-size on, all findings open)" || bad "axe: $n: ${A:-no result}"
  echo "$n $A" >>"$SHOTS/axe.txt"
done
# screenshots, as the user sees the page: black and white at 1300 x 1000 (first screen and the whole page) and 390 px
for s in black:$((PORT + 1)) white:$((PORT + 2)); do
  t=${s%%:*} p=${s#*:}
  chrome --window-size=1300,1000 --screenshot="$SHOTS/plugins-$t.png" "http://127.0.0.1:$p/?plugins=1" >/dev/null
  chrome --window-size=1300,5200 --screenshot="$SHOTS/plugins-$t-full.png" "http://127.0.0.1:$p/?plugins=1" >/dev/null
  chrome --window-size=390,1400 --screenshot="$SHOTS/plugins-$t-390.png" "http://127.0.0.1:$p/?plugins=1" >/dev/null
done
for s in black:$((PORT + 8)) white:$((PORT + 9)); do
  t=${s%%:*} p=${s#*:}
  chrome --window-size=1300,5200 --screenshot="$SHOTS/plugins-clash-$t.png" "http://127.0.0.1:$p/?plugins=1&openall=1" >/dev/null
done
chrome --window-size=1300,1000 --screenshot="$SHOTS/plugins-none.png" "http://127.0.0.1:$PORT/?plugins=1" >/dev/null
chrome --window-size=1300,1000 --screenshot="$SHOTS/plugins-clear.png" "http://127.0.0.1:$((PORT + 3))/?plugins=1" >/dev/null
chrome --window-size=1300,1400 --screenshot="$SHOTS/plugins-stale.png" "http://127.0.0.1:$((PORT + 10))/?plugins=1&openall=1" >/dev/null
chrome --window-size=1300,1400 --screenshot="$SHOTS/plugins-tt.png" "http://127.0.0.1:$((PORT + 11))/?plugins=1&openall=1" >/dev/null
chrome --window-size=1300,1000 --screenshot="$SHOTS/plugins-copy.png" "http://127.0.0.1:$((PORT + 1))/?plugins=1&do=%23cc-copy" >/dev/null
n=$(ls "$SHOTS"/plugins-*.png 2>/dev/null | wc -l); [ "$n" = 13 ] && ok "screenshots: $n in $SHOTS" || bad "screenshots: $n"
exit $fail
