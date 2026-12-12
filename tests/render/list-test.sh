#!/bin/bash
# list-test.sh - a template default with "|" on the Check tab, with the example listshelf app in tests/fixtures/compare.
# Unraid's form shows such a Variable as a list and sets the first choice, so the page must show that value first, ex.
# "yes (a list: yes or no; Unraid picks the first)", say why once, name a value that is off the list, keep a "|" in a
# Label as text, and never show a masked default.
set -uo pipefail
HERE=$(cd "$(dirname "$0")/../.." && pwd)
W=$HERE/tests/.work/list; rm -rf "$W"; mkdir -p "$W"
fail=0; ok() { echo "ok   $*"; }; bad() { echo "FAIL $*"; fail=1; }
"$HERE/tests/render/fetch-webgui.sh" >/dev/null || { echo "FAIL fetch"; exit 1; }
PORT=${LIST_PORT:-18791}; F=$HERE/tests/fixtures/compare; P=$HERE/src/usr/local/emhttp/plugins/unraid-chronostasis
R=$W/black; WR=$R/web; mkdir -p "$WR/plugins" "$R/run" "$R/cache" "$R/config" "$R/fake/c"
cp -a "$P" "$WR/plugins/"; cp "$HERE/CHANGELOG.md" "$WR/plugins/unraid-chronostasis/"
cp -a "$HERE/tests/.work/webgui/webGui" "$WR/"; printf 'csrf_token="TOKEN123"\n' >"$R/var.ini"
cp -a "$F/templates" "$R/tpl"
CS_HISTORY=$F/history.json CS_TEMPLATES=$R/tpl CS_FCPFEED=$F/feed.json CS_CACHE=$R/cache CS_RUN=$R/run CS_DOCKER=/bin/false \
  CS_NO_URLCHECK=1 CS_NO_REGISTRYCHECK=1 php "$P/scripts/check.php" >"$W/check.log" 2>&1 || { echo "FAIL check.php: $(tail -3 "$W/check.log")"; exit 1; }
env THEME=black WEBROOT="$WR" WEBGUI= CS_VARINI="$R/var.ini" CS_TEMPLATES="$R/tpl" CS_CACHE="$R/cache" CS_RUN="$R/run" CS_CONFIG="$R/config" \
  CS_DOCKER="$HERE/tests/render/fake-docker.sh" CS_FAKE_DOCKER="$R/fake" CS_SETTLE=0 CS_UP=0 CS_SCRIPT=/bin/true CS_PLUGIN_VERSION=2026.11.05 CS_UNRAID_VERSION=7.3.4 \
  php -S 127.0.0.1:"$PORT" -t "$WR" "$HERE/tests/render/router.php" >"$R/php.log" 2>&1 & PID=$!
trap 'kill "$PID" 2>/dev/null' EXIT
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && break; sleep 0.1; done
chrome() { google-chrome --headless=new --disable-gpu --no-first-run --no-default-browser-check --hide-scrollbars --no-sandbox \
             --user-data-dir="$(mktemp -d "$W/chrome-profile.XXXXXX")" --virtual-time-budget=6000 "$@" 2>/dev/null; }
# the open difference as plain text: the comparison, the notes below it and the heading line of the walk
pv() { chrome --dump-dom "http://127.0.0.1:$PORT/?do=%23cs-walkother,find:$1" | python3 -I -c 'import re,sys,html; d=sys.stdin.read(); m=re.search(r"id=\"cs-walk\".*?(?=<div class=\"cs-answers|$)",d,re.S); print(re.sub(r"\s+"," ",html.unescape(re.sub(r"<[^>]+>"," ",re.sub(r"<span class=\"cs-diff\">([^<]*)</span>",r"\1",m.group(0))))) if m else "NO WALK")'; }
has() { grep -qF -- "$2" <<<"$1"; }
H2=$(pv 'Variable%20ENABLE_HEALTHCHECK')
has "$H2" 'Template ENABLE_HEALTHCHECK yes (a list: yes or no; Unraid picks the first)' && ok "new list field: the value set, then the choices" || bad "two choices: $H2"
has "$H2" 'The template writes this default as yes|no.' && has "$H2" 'Include it sets yes; you can pick another in the form.' && ok "new list field: why, once, with the default as written" || bad "two choices, why: $H2"
C=$(chrome --dump-dom "http://127.0.0.1:$PORT/?do=open:listshelf" | python3 -I -c 'import re,sys,html; print(re.sub(r"\s+"," ",html.unescape(re.sub(r"<[^>]+>"," ",sys.stdin.read()))))')
has "$C" 'Variable ENABLE_HEALTHCHECK, template default yes (a list: yes or no; Unraid picks the first)' && ok "the difference line on the card names the value set too" || bad "difference line: $(grep -o 'ENABLE_HEALTHCHECK[^.]*' <<<"$C" | head -3)"
H3=$(pv 'Variable%20COLOR_MODE')
has "$H3" 'Template COLOR_MODE auto (a list: auto, light or dark; Unraid picks the first)' && has "$H3" 'Include it sets auto' && ok "three choices: the first, and all three in words" || bad "three choices: $H3"
HO=$(pv 'Variable%20CACHE_MODE')
has "$HO" 'Old settings CACHE_MODE on (a list: on or off; Unraid picks the first)' && has "$HO" 'Your value: fast (not changed)' && has "$HO" 'The template default is now full (a list: full, partial or off; Unraid picks the first).' \
  && has "$HO" "it is not one of the choices: in Unraid's form this field shows full, and Apply saves that." && ok "Default differs, value off the list: the form's choice is named" || bad "off the list: $HO"
HS=$(pv 'Variable%20SYNC_MODE')
has "$HS" 'The template default is now pull (a list: pull or push; Unraid picks the first). The value in old settings stays.' && ! has "$HS" 'not one of the choices' && ok "Default differs, value on the list: it stays" || bad "on the list: $HS"
# Default differs compares the two defaults; your value is a line of its own (example app ramshelf, the RAM_SIZE card)
HR=$(pv 'Variable%20RAM_SIZE')
has "$HR" 'Key Default Old settings RAM_SIZE 2048M Template RAM_SIZE 2G' && has "$HR" 'Your value: 2048M (not changed)' && ok "RAM_SIZE: the old default and the template default under Default, your value apart" || bad "RAM_SIZE rows: $HR"
has "$HR" 'As sizes, 2048M and 2G are the same amount when 1G counts as 1024M' && ! has "$HR" 'already the new default' && ok "RAM_SIZE: 2048M and 2G named as one size, with the condition" || bad "RAM_SIZE size note: $HR"
HU=$(pv 'Variable%20CPU_CORES')
has "$HU" 'Old settings CPU_CORES 1 Template CPU_CORES 2' && has "$HU" 'Your value: 2 (not changed)' && has "$HU" 'Your value is already the new default.' && ! has "$HU" 'As sizes' && ok "CPU_CORES: your value is the new default, said so" || bad "CPU_CORES: $HU"
HD=$(pv 'Variable%20DISK_SIZE')
has "$HD" 'Old settings DISK_SIZE 16G Template DISK_SIZE 256G' && has "$HD" 'Your value: 64G (not changed)' && ! has "$HD" 'As sizes' && ! has "$HD" 'already the new default' && ok "control: sizes that differ get no note" || bad "DISK_SIZE: $HD"
HP=$(pv 'Variable%20DISPLAY')
has "$HP" 'Old settings DISPLAY none (not required) Template DISPLAY vnc (required)' && has "$HP" 'Your value: web (not changed)' && ok "required and default differ: both defaults, with the flag" || bad "DISPLAY: $HP"
# whenever the finding says the defaults differ, the two rows differ (the old wording showed your value twice)
for k in RAM_SIZE CPU_CORES DISK_SIZE DISPLAY CACHE_MODE SYNC_MODE; do
  chrome --dump-dom "http://127.0.0.1:$PORT/?do=%23cs-walkother,find:Variable%20$k" >"$W/rows-$k.html"
  python3 -I -c 'import re,sys,html; d=open(sys.argv[1]).read(); w=d[d.find("id=\"cs-walk\""):]; v=[html.unescape(re.sub(r"<[^>]+>","",x)) for x in re.findall(r"<span class=\"cs-pv-value[^\"]*\">(.*?)</span>(?=<span class=\"cs-pv-side|</div>)", w, re.S)][:2]; print(v); sys.exit(0 if len(v)==2 and v[0]!=v[1] else 1)' "$W/rows-$k.html" >"$W/rows-$k.txt" \
    && ok "rows differ: $k $(cat "$W/rows-$k.txt")" || bad "rows the same or missing: $k $(cat "$W/rows-$k.txt")"
done
HM=$(pv 'Variable%20ACCESS_MODE')
has "$HM" 'ACCESS_MODE hidden' && ! has "$HM" 'open' && ! has "$HM" 'closed' && ! has "$HM" 'a list' && ok "masked list: hidden, no choice named" || bad "masked: $HM"
HL=$(pv 'example.router.rule')
has "$HL" 'Host(`a.example`) || Host(`b.example`)' && ! has "$HL" 'a list' && ok 'a Label default with "||" is shown whole, no list' || bad "label: $HL"
HC=$(pv 'Variable%20LOG_FORMAT')
has "$HC" 'Template LOG_FORMAT json' && ! has "$HC" 'a list' && ok "control: a plain default has no list words" || bad "control: $HC"
grep -q 'PHP \(Warning\|Fatal\|Notice\|Deprecated\)' "$R/php.log" && bad "PHP messages: $(grep -m3 'PHP ' "$R/php.log")" || ok "no PHP warnings"
[ "$fail" = 0 ] && echo "list-test: ALL PASSED" || echo "list-test: FAILED"; exit "$fail"
