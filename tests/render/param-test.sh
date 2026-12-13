#!/bin/bash
# param-test.sh - the Extra Parameters and Post Arguments findings on the page, with the example apps in
# tests/fixtures/params: a template that added --tmpfs=/run (missing, other spelling, own options, quotes, shell use),
# a secret-like value, and Post Arguments with the same or another command. The card and the walk name the template's
# words and never yours, the add answer says what it adds, a refused one offers no answer and says why.
set -uo pipefail
HERE=$(cd "$(dirname "$0")/../.." && pwd)
W=$HERE/tests/.work/paramrender; rm -rf "$W"; mkdir -p "$W"
fail=0; ok() { echo "ok   $*"; }; bad() { echo "FAIL $*"; fail=1; }
"$HERE/tests/render/fetch-webgui.sh" >/dev/null || { echo "FAIL fetch"; exit 1; }
PORT=${PARAM_PORT:-18797}; SITE=$((PORT + 1)); F=$HERE/tests/fixtures/params; P=$HERE/src/usr/local/emhttp/plugins/unraid-chronostasis
THEME=${THEME:-black}
R=$W/$THEME; WR=$R/web; mkdir -p "$WR/plugins" "$R/run" "$R/cache" "$R/config" "$R/fake/c"
cp -a "$P" "$WR/plugins/"; cp "$HERE/CHANGELOG.md" "$WR/plugins/unraid-chronostasis/"
cp -a "$HERE/tests/.work/webgui/webGui" "$WR/"; printf 'csrf_token="TOKEN123"\n' >"$R/var.ini"
cp -a "$F/templates" "$R/tpl"
PIDS=(); trap 'for p in "${PIDS[@]}"; do kill "$p" 2>/dev/null; done' EXIT
# a stand-in for raw.githubusercontent.com: the template files with their change logs
php -S 127.0.0.1:"$SITE" -t "$F/site" >"$W/site.log" 2>&1 & PIDS+=($!)
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$SITE/" && break; sleep 0.1; done
[ "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$SITE/example/templates/main/canarypad.xml")" = 200 ] && ok "control: the stand-in serves the template file" || bad "stand-in"
MARK=$(($(stat -c %s "$W/site.log") + 1))   # the requests from here on are the check's own, not the readiness ones above
CS_TEST_DNS=raw.githubusercontent.com=185.199.108.133 CS_URLCHECK_BASE="https://raw.githubusercontent.com/=http://127.0.0.1:$SITE/" CS_TEMPLATES=$R/tpl CS_FCPFEED=$F/feed.json CS_CACHE=$R/cache CS_RUN=$R/run CS_DOCKER=/bin/false \
  CS_NO_REGISTRYCHECK=1 php "$P/scripts/check.php" >"$W/check.log" 2>&1 || { echo "FAIL check.php: $(tail -3 "$W/check.log")"; exit 1; }
CHK=$(tail -c +"$MARK" "$W/site.log"); grep -q 'GET /example/templates/main/canarypad.xml' <<<"$CHK" && ! grep -q 'GET /example/templates/main/cmdpad.xml' <<<"$CHK" && ok "check reads the template file only where the feed says it has a change log" || bad "template file reads: $(grep -c GET "$W/site.log")"
env THEME="$THEME" WEBROOT="$WR" WEBGUI= CS_VARINI="$R/var.ini" CS_TEMPLATES="$R/tpl" CS_CACHE="$R/cache" CS_RUN="$R/run" CS_CONFIG="$R/config" \
  CS_DOCKER="$HERE/tests/render/fake-docker.sh" CS_FAKE_DOCKER="$R/fake" CS_SETTLE=0 CS_UP=0 CS_SCRIPT=/bin/true CS_PLUGIN_VERSION=2026.12.13 CS_UNRAID_VERSION=7.4.0 \
  php -S 127.0.0.1:"$PORT" -t "$WR" "$HERE/tests/render/router.php" >"$R/php.log" 2>&1 & PIDS+=($!)
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && break; sleep 0.1; done
chrome() { google-chrome --headless=new --disable-gpu --no-first-run --no-default-browser-check --hide-scrollbars --no-sandbox \
             --disable-extensions --disable-component-extensions-with-background-pages \
             --user-data-dir="$(mktemp -d "$W/chrome-profile.XXXXXX")" --virtual-time-budget=6000 "$@" 2>/dev/null; }
text() { python3 -I -c 'import re,sys,html; print(re.sub(r"\s+"," ",html.unescape(re.sub(r"<[^>]+>"," ",sys.stdin.read()))))'; }
RJ=$(python3 -I -c 'import json,sys; print(json.dumps(json.load(open(sys.argv[1]))))' "$R/cache/report.json")
python3 -I -c 'import json,sys
r=json.load(open(sys.argv[1])); k={a["name"]:[(f["key"],f.get("action"),f.get("refused")) for f in a["findings"] if f["kind"]=="param"] for a in r["apps"]}
want={"canarypad":[("param:--tmpfs /run","add","")],"canaryspelled":[],"canaryown":[("param:--tmpfs /run","add","")],"canaryquoted":[("param:--tmpfs /run","add","")],
 "canaryshell":[("param:*","","shell")],"secretpad":[("param:--init","add","")],"cmdpad":[("post:--log-level","add","")],"cmdother":[("post:--log-level","","command")]}
print(json.dumps(k)); sys.exit(0 if k==want else 1)' "$R/cache/report.json" >"$W/kinds.txt" && ok "report: one finding each, the control none, refused ones without action" || bad "report: $(cat "$W/kinds.txt")"
for w in example-secret example.id 512m '"--cpus'; do grep -qF -- "$w" <<<"$RJ" && bad "report holds old settings' words: $w"; done; ok "report: no word of old settings (secret, shell, own options)"
X=.cs-head%5Baria-expanded%3Dfalse%5D; D=$(chrome --dump-dom "http://127.0.0.1:$PORT/?do=$X,$X,$X,$X,$X,$X,$X,$X")
T=$(text <<<"$D"); has() { grep -qF -- "$1" <<<"$T"; }
has 'The template sets --tmpfs=/run; old settings do not set --tmpfs /run' && ok "card: what the template sets, what old settings lack" || bad "card add"
has 'Extra Parameters in old settings use the shell, so they are not compared; the template sets --tmpfs=/run' && ok "card: shell use named, not compared" || bad "card shell"
has 'Post Arguments: the template sets --log-level=info; old settings do not set --log-level' && ok "card: Post Arguments named" || bad "card post"
has 'Your Extra Parameters set 2 options the template does not set.' && ok "card: options only in yours, as a count" || bad "card only-yours"
grep -qF 'example-secret' <<<"$D" && bad "secret on the page" || ok "no secret value on the page"
walk() { chrome --dump-dom "http://127.0.0.1:$PORT/?do=%23cs-walkother,$1" | text; }
G1=$(walk 'find:old%20settings%20do%20not%20set%20--tmpfs')
grep -qF 'The template'"'"'s change log says: "Add --tmpfs=/run to Extra Parameters' <<<"$G1" && grep -qF 'Add to Extra Parameters' <<<"$G1" && grep -qF 'Leave it out of mine' <<<"$G1" && ! grep -qF "Use the template's" <<<"$G1" \
  && [ "$(grep -o 'Docker mounts an empty folder' <<<"$G1" | wc -l)" = 1 ] && grep -qF 'Docker on --tmpfs:' <<<"$G1" && grep -qF "can't tell whether the template added this" <<<"$G1" && ok "walk: add, the reason, Docker's note, the cannot-tell line" || bad "walk add: $G1"
G2=$(walk 'find:use%20the%20shell')
grep -qF 'not shown: they use the shell' <<<"$G2" && ! grep -qF 'Add to Extra Parameters' <<<"$G2" && ! grep -qF 'example.id' <<<"$G2" && ok "walk: shell use, no answer, yours not shown" || bad "walk shell: $G2"
G3=$(walk 'find:start%20with%20other%20words')
grep -qF 'start with other words than the template' <<<"$G3" && ! grep -qF 'Add to Post Arguments' <<<"$G3" && ok "walk: another command, says why, no answer" || bad "walk command: $G3"
G4=$(walk 'find:secretpad')
grep -qF 'secretpad' <<<"$G4" && ! grep -qF 'example-secret' <<<"$G4" && ok "walk: the app with a secret-like value never shows it" || bad "walk secret: $G4"
grep -q 'PHP \(Warning\|Fatal\|Notice\|Deprecated\)' "$R/php.log" "$W/check.log" && bad "PHP messages" || ok "no PHP warnings"
[ "$fail" = 0 ] && echo "param-test: ALL PASSED" || echo "param-test: FAILED"; exit "$fail"
