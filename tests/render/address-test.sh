#!/bin/bash
# address-test.sh - the image and template address cards, with the example apps in tests/fixtures/address: a template
# the same author moved (old address still answers, or gone), one from another GitHub account, one with no template
# left, and an image on two registries. The cards name both sides, the old address as text and the current one as a
# link, say why it does not affect the app, and keep the reinstall advice only where the owner or image differs.
set -uo pipefail
HERE=$(cd "$(dirname "$0")/../.." && pwd)
W=$HERE/tests/.work/address; rm -rf "$W"; mkdir -p "$W"
fail=0; ok() { echo "ok   $*"; }; bad() { echo "FAIL $*"; fail=1; }
"$HERE/tests/render/fetch-webgui.sh" >/dev/null || { echo "FAIL fetch"; exit 1; }
PORT=${ADDRESS_PORT:-18793}; SITE=$((PORT + 1)); F=$HERE/tests/fixtures/address; P=$HERE/src/usr/local/emhttp/plugins/unraid-chronostasis
R=$W/black; WR=$R/web; mkdir -p "$WR/plugins" "$R/run" "$R/cache" "$R/config" "$R/fake/c"
cp -a "$P" "$WR/plugins/"; cp "$HERE/CHANGELOG.md" "$WR/plugins/unraid-chronostasis/"
cp -a "$HERE/tests/.work/webgui/webGui" "$WR/"; printf 'csrf_token="TOKEN123"\n' >"$R/var.ini"
cp -a "$F/templates" "$R/tpl"
PIDS=(); trap 'for p in "${PIDS[@]}"; do kill "$p" 2>/dev/null; done' EXIT
# a stand-in for raw.githubusercontent.com: files under site/ answer 200, the rest 404
php -S 127.0.0.1:"$SITE" -t "$F/site" >"$W/site.log" 2>&1 & PIDS+=($!)
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$SITE/" && break; sleep 0.1; done
[ "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$SITE/example/docker-templates/master/example/mirrorbox.xml")" = 200 ] \
  && [ "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$SITE/example/unraid-templates/main/movedpad.xml")" = 404 ] && ok "control: the stand-in answers 200 and 404" || bad "stand-in"
CS_TEST_DNS=raw.githubusercontent.com=185.199.108.133 CS_URLCHECK_BASE="https://raw.githubusercontent.com/=http://127.0.0.1:$SITE/" CS_TEMPLATES=$R/tpl CS_FCPFEED=$F/feed.json CS_CACHE=$R/cache CS_RUN=$R/run CS_DOCKER=/bin/false \
  CS_NO_REGISTRYCHECK=1 php "$P/scripts/check.php" >"$W/check.log" 2>&1 || { echo "FAIL check.php: $(tail -3 "$W/check.log")"; exit 1; }
env THEME=black WEBROOT="$WR" WEBGUI= CS_VARINI="$R/var.ini" CS_TEMPLATES="$R/tpl" CS_CACHE="$R/cache" CS_RUN="$R/run" CS_CONFIG="$R/config" \
  CS_DOCKER="$HERE/tests/render/fake-docker.sh" CS_FAKE_DOCKER="$R/fake" CS_SETTLE=0 CS_UP=0 CS_SCRIPT=/bin/true CS_PLUGIN_VERSION=2026.11.05 CS_UNRAID_VERSION=7.3.4 CS_TEST_FAILJOBS="$R/failjobs" \
  php -S 127.0.0.1:"$PORT" -t "$WR" "$HERE/tests/render/router.php" >"$R/php.log" 2>&1 & PIDS+=($!)
SRV=$!   # the page's server: its PHP writes the job list as <file>.<this pid> first (cs_write_json)
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && break; sleep 0.1; done
chrome() { google-chrome --headless=new --disable-gpu --no-first-run --no-default-browser-check --hide-scrollbars --no-sandbox \
             --user-data-dir="$(mktemp -d "$W/chrome-profile.XXXXXX")" --virtual-time-budget=6000 "$@" 2>/dev/null; }
J=$(python3 -I -c 'import json,sys; r=json.load(open(sys.argv[1])); print(json.dumps({a["name"]:[f for f in a["findings"] if f["kind"] in ("address","image")] for a in r["apps"]}))' "$R/cache/report.json")
python3 -I -c 'import json,sys; j=json.loads(sys.argv[1]); a=lambda n:[f for f in j[n] if f["kind"]=="address"][0]
sys.exit(0 if a("mirrorbox")["key"]=="other" and a("mirrorbox")["author"]=="same" and a("mirrorbox")["answers"] and a("movedpad")["key"]=="dead" and a("movedpad")["author"]=="same" and a("otherpad")["author"]=="other" and a("gonepad")["key"]=="dead" and a("gonepad")["feed"]=="" else 1)' "$J" \
  && ok "report: moved by the same author (answers, gone), another account, no template left" || bad "report: $J"
python3 -I -c 'import json,sys; r=json.load(open(sys.argv[1])); sys.exit(0 if not [f for a in r["apps"] for f in a["findings"] if f["kind"]=="address" and f.get("check")] else 1)' "$R/cache/report.json" && ok "an address difference is an other difference, not one to check" || bad "address still to check"
# all six apps opened, their other differences too; text without tags
X=.cs-head%5Baria-expanded%3Dfalse%5D; D=$(chrome --dump-dom "http://127.0.0.1:$PORT/?do=$X,$X,$X,$X,$X,$X")
T=$(python3 -I -c 'import re,sys,html; print(re.sub(r"\s+"," ",html.unescape(re.sub(r"<[^>]+>"," ",sys.stdin.read()))))' <<<"$D")
has() { grep -qF -- "$1" <<<"$T"; }
has 'template mirrorbox from Example' && grep -q 'title="Mirrorbox is an example backup server for example data. It keeps file and image copies and restores them quickly."' <<<"$D" && ok "template name with its description as tooltip, markup removed" || bad "tooltip: $(grep -o '<a[^>]*cs-tip[^>]*>[^<]*' <<<"$D" | head -3)"
grep -q 'title="[^"]*\[b\]\|title="[^"]*<br' <<<"$D" && bad "markup in the tooltip" || ok "no markup in the tooltip"
has 'Matched by the image name: old settings and the template name the same image, example/mirrorbox, on two registries, Docker Hub and ghcr.io.' && ! has 'check that this is the same app' && ok "match line states the fact, no check line" || bad "match line"
has 'Old settings: example/mirrorbox on Docker Hub . Template: ghcr.io/example/mirrorbox on ghcr.io' && grep -q 'href="https://hub.docker.com/r/example/mirrorbox"' <<<"$D" && grep -q 'href="https://github.com/example/mirrorbox/pkgs/container/mirrorbox"' <<<"$D" && ok "image: both named, each with its registry page" || bad "image line"
has 'Same image name on two registries. Upgrade keeps your image' && ok "image: what upgrade does" || bad "image upgrade"
has 'example moved this template to a new address; the old one still answers, but Community Applications lists the new one.' && has 'In your settings: https://raw.githubusercontent.com/example/docker-templates/master/example/mirrorbox.xml.' \
  && grep -q 'href="https://raw.githubusercontent.com/example/templates/main/mirrorbox.xml"[^>]*>https://raw.githubusercontent.com/example/templates/main/mirrorbox.xml</a>' <<<"$D" && ok "moved, old still answers: old as text, current as a link" || bad "mirrorbox address: $(grep -o 'example moved this template.\{0,400\}' <<<"$T" | head -2)"
has 'Same author: same image name, example/mirrorbox; same GitHub account, example; same support link.' && ok "the evidence for the same author" || bad "evidence"
has 'example moved this template: the file at the address in your settings is gone (404).' && has 'In your settings: https://raw.githubusercontent.com/example/unraid-templates/main/movedpad.xml.' && ok "moved, old gone (404): said as a move" || bad "movedpad"
has 'so the app is not affected. An upgrade of this app puts the current address and icon in the upgraded settings.' && ok "address: not affected, and what upgrade does" || bad "not affected"
has 'Community Applications lists this template at another address. In your settings:' && has 'Not the same: another GitHub account: newuser (yours: olduser).' && ok "another account: named" || bad "otherpad"
has 'Not the same: another GitHub account: newuser (yours: olduser). Unraid keeps this address' && ok "another account: the difference named on the card" || bad "otherpad facts"
has 'Community Applications lists no template for this image.' && ok "gone, no template: said so" || bad "gonepad"
! has 'no longer answers (404)' && ! has 'Current address' && ok "the old wording is gone" || bad "old wording"
# a moderator comment that names a setting: checked against old settings, explained, with a tooltip on the heading
has 'Your settings run it with Privileged, so this note applies to your container. The template'"'"'s description says: "It needs to run privileged to read the disks directly."' && ok "moderation: runs Privileged, the template's own reason quoted" || bad "modpad"
has 'Your settings do not use Privileged, so this note does not apply to your container.' && ok "moderation: not Privileged, the note does not apply" || bad "quietpad"
grep -q '<h4 title="A note Community Applications keeps for this app in its feed (ModeratorComment[^"]*Attention:[^"]*">Community Applications (1)</h4>' <<<"$D" && has 'The Apps tab shows it under "Attention:" when you open the app'"'"'s info.' && ok "moderation heading: tooltip and the same words on the page" || bad "moderation heading"
# every tag and the match line carry a tooltip
python3 -I -c 'import re,sys; d=sys.stdin.read(); tags=re.findall(r"<span ([^>]*class=\"cs-(?:tag|match)(?: [^\"]*)?\"[^>]*)>([^<]*)<", d); bad=[t for a,t in tags if not re.search(r"title=\"[^\"]{20,}\"", a)]; print(len(tags), bad); sys.exit(0 if tags and not bad else 1)' <<<"$D" >"$W/tags.txt" && ok "every tag and match line has a tooltip ($(cat "$W/tags.txt"))" || bad "tags without tooltip: $(cat "$W/tags.txt")"
grep -q 'class="cs-tag cs-strong" title="Notes from Community Applications about this app' <<<"$D" && grep -q 'class="cs-match cs-conf-high" title="Matched by address: ' <<<"$D" && ok "the moderation tag and matched by address say what they mean" || bad "tag tooltips"
# the walk: guides for the moved template and the one from another account
G1=$(python3 -I -c 'import re,sys,html; print(re.sub(r"\s+"," ",html.unescape(re.sub(r"<[^>]+>"," ",sys.stdin.read()))))' <<<"$(chrome --dump-dom "http://127.0.0.1:$PORT/?do=%23cs-walkother,find:mirrorbox.xml")")
grep -qF 'The differences on this page are with the template at the current address.' <<<"$G1" && grep -qF 'Use the current address is an upgrade on its own' <<<"$G1" && grep -qF 'Keep the old address' <<<"$G1" && ok "walk: moved template, the two answers" || bad "walk moved: $G1"
G2=$(python3 -I -c 'import re,sys,html; print(re.sub(r"\s+"," ",html.unescape(re.sub(r"<[^>]+>"," ",sys.stdin.read()))))' <<<"$(chrome --dump-dom "http://127.0.0.1:$PORT/?do=%23cs-walkother,find:olduser")")
grep -qF 'Not the same: another GitHub account: newuser (yours: olduser).' <<<"$G2" && grep -qF 'The upgraded settings then follow that template, from another GitHub account.' <<<"$G2" && grep -qF 'Use the current address' <<<"$G2" && ok "walk: another account named, same upgrade offered" || bad "walk other: $G2"
G3=$(python3 -I -c 'import re,sys,html; print(re.sub(r"\s+"," ",html.unescape(re.sub(r"<[^>]+>"," ",sys.stdin.read()))))' <<<"$(chrome --dump-dom "http://127.0.0.1:$PORT/?do=%23cs-walkstart,find:Image%20differs")")
grep -qF 'on two registries: Docker Hub in old settings, ghcr.io in the template. Upgrade keeps your image unless you answer Use the template'"'"'s image.' <<<"$G3" && grep -qF 'Keep my image' <<<"$G3" && grep -qF 'Docker Hub allows 100 pulls in 6 hours per IPv4 address or IPv6 /64 subnet without an account' <<<"$G3" && ok "walk: image on two registries, with the sourced reason" || bad "walk image: $G3"
G4=$(python3 -I -c 'import re,sys,html; print(re.sub(r"\s+"," ",html.unescape(re.sub(r"<[^>]+>"," ",sys.stdin.read()))))' <<<"$(chrome --dump-dom "http://127.0.0.1:$PORT/?do=%23cs-walkother,find:Extra%20Parameters")")
grep -qE 'Old settings --restart --restart= ?always' <<<"$G4" && grep -qE 'Template --restart --restart= ?unless-stopped' <<<"$G4" && grep -qF "Use the template's" <<<"$G4" && grep -qF 'Keep mine' <<<"$G4" && ok "walk: Extra Parameters, yours read on request, both answers" || bad "walk param: $G4"
has 'The template sets --restart=unless-stopped; old settings set --restart otherwise' && ! grep -qF 'always' <<<"$(python3 -I -c 'import json,sys; print(json.dumps(json.load(open(sys.argv[1]))))' "$R/cache/report.json")" && ok "card: Extra Parameters named, your words not in the report" || bad "param card"
for t in "$T" "$G1" "$G2" "$G3" "$G4"; do grep -qiF 'reinstall' <<<"$t" && { bad "reinstall advice still shown"; break; }; done; grep -qiF 'reinstall' <<<"$T$G1$G2$G3$G4" || ok "no reinstall advice anywhere"
# "I did not press Apply" when the job list cannot be saved (ex. a full flash drive): the page says so, as Open does, and
# the job stays; control: with a writable job list the same click removes the job and says nothing. The job comes from
# Open through the page's own endpoint; a folder in the place of the temporary file makes the save fail, reads still work.
echo "aaa|running|2020-01-01T00:00:00.000Z|dockerman||bridge|0|" >"$R/fake/c/mirrorbox"
# the finding id is given when the report is read (cs_apply_dismissed): sha1 of app|kind|key, first 16 hex
AID=$(python3 -I -c 'import json,sys,hashlib; r=json.load(open(sys.argv[1])); print([hashlib.sha1(("mirrorbox|address|" + f["key"]).encode()).hexdigest()[:16] for a in r["apps"] if a["name"]=="mirrorbox" for f in a["findings"] if f["kind"]=="address"][0])' "$R/cache/report.json")
act() { curl -s -X POST "http://127.0.0.1:$PORT/plugins/unraid-chronostasis/include/action.php" --data-urlencode csrf_token=TOKEN123 "$@"; }
phase() { act --data-urlencode action=jobs | python3 -I -c 'import json,sys; print(",".join(j["app"] + ":" + j["phase"] for j in json.load(sys.stdin)["jobs"]))'; }
O=$(act --data-urlencode action=open --data-urlencode app=mirrorbox --data-urlencode "answers=[{\"id\":\"$AID\",\"type\":\"address\"}]")
grep -q '"url"' <<<"$O" && [ "$(phase)" = mirrorbox:form ] && ok "Open records the job, waiting for the form" || bad "open for cancel: $O $(phase)"
CX=%23cs-jobs%20.cs-mini; NOREC='The answer could not be recorded, so nothing was changed.'
mkdir "$R/config/upgrades.json.$SRV"
C1=$(python3 -I -c 'import re,sys,html; print(re.sub(r"\s+"," ",html.unescape(re.sub(r"<[^>]+>"," ",sys.stdin.read()))))' <<<"$(chrome --dump-dom "http://127.0.0.1:$PORT/?do=$CX")")
grep -qF "$NOREC" <<<"$C1" && [ "$(phase)" = mirrorbox:form ] && ok "I did not press Apply, not recorded: the page says so, the job stays" || bad "cancel not recorded: no message ($(phase))"
# the message stays when the card is redrawn: a poll that failed before the click leaves a note, and the poll after the
# click, which answers, clears the note and redraws every card (seen in the 13b review); "see:" waits for the note
echo 1 >"$R/failjobs"
C3=$(python3 -I -c 'import re,sys,html; print(re.sub(r"\s+"," ",html.unescape(re.sub(r"<[^>]+>"," ",sys.stdin.read()))))' <<<"$(chrome --dump-dom "http://127.0.0.1:$PORT/?do=see:Could%20not%20ask%20the%20server,$CX")")
POLLNOTE='Could not ask the server how the upgrade stands'
[ ! -e "$R/failjobs" ] && ! grep -qF "$POLLNOTE" <<<"$C3" && grep -qF "$NOREC" <<<"$C3" && [ "$(phase)" = mirrorbox:form ] \
  && ok "not recorded after a failed poll: the cards are redrawn and the message stays" || bad "cancel message lost on redraw (failjobs left: $(cat "$R/failjobs" 2>&1); note shown: $(grep -cF "$POLLNOTE" <<<"$C3"))"
rmdir "$R/config/upgrades.json.$SRV"
C2=$(python3 -I -c 'import re,sys,html; print(re.sub(r"\s+"," ",html.unescape(re.sub(r"<[^>]+>"," ",sys.stdin.read()))))' <<<"$(chrome --dump-dom "http://127.0.0.1:$PORT/?do=$CX")")
! grep -qF "$NOREC" <<<"$C2" && [ -z "$(phase)" ] && ok "control: recorded, the job is gone and nothing is said" || bad "cancel control: $(phase)"
grep -q 'PHP \(Warning\|Fatal\|Notice\|Deprecated\)' "$R/php.log" "$W/check.log" && bad "PHP messages" || ok "no PHP warnings"
[ "$fail" = 0 ] && echo "address-test: ALL PASSED" || echo "address-test: FAILED"; exit "$fail"
