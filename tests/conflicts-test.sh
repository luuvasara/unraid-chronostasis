#!/bin/bash
# conflicts-test.sh FIXTURES FEED - the plugin conflict detectors against example servers (tests/conflicts/make-sets.sh).
# Run it in a container (it needs php and strace), never on a server: tests/conflicts/run-t540p.sh does that.
# Checks: every expected finding appears on the busy set; the clean set gives none (control for false positives);
# the scan writes nothing (checksums of every file before and after); the scan opens nothing under /dev or /mnt and
# runs no program (strace), with a control run that does both and must be caught.
set -uo pipefail
HERE=$(cd "$(dirname "$0")/.." && pwd)
FX=${1:?fixtures dir} FEED=${2:?feed.json}
W=${CC_WORK:-$HERE/tests/.work/conflicts}; rm -rf "$W"; mkdir -p "$W"
S=$HERE/src/usr/local/emhttp/plugins/unraid-chronostasis/scripts/conflicts.php
fail=0; ok() { echo "ok   $*"; }; bad() { echo "FAIL $*"; fail=1; }
NOW=$(date +%s)

bash "$HERE/tests/conflicts/make-sets.sh" "$W/sets" "$FX" "$FEED" || { echo "FAIL make-sets"; exit 1; }
for s in clean toolkit missing busy livecases clash removed noclash fcphas fcplacks ${TIMETABLE:+timetable}; do
  php "$S" --json --root "$W/sets/$s" --now "$NOW" >"$W/$s.json" 2>"$W/$s.err"; rc=$?
  [ $rc = 0 ] && [ ! -s "$W/$s.err" ] && ok "$s: scan rc=0, no PHP messages" || { bad "$s: rc=$rc"; cat "$W/$s.err"; }
  php "$S" --root "$W/sets/$s" --now "$NOW" >"$W/$s.txt" 2>&1
done

# has SET KEY-REGEX SEVERITY: a finding whose key matches, with that severity
has() { php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if(preg_match($argv[2],$f["key"]) && $f["severity"]===$argv[3]) exit(0); exit(1);' "$W/$1.json" "$2" "$3"; }
count() { php -r '$r=json_decode(file_get_contents($argv[1]),true); echo count($r["findings"]);' "$W/$1.json"; }

N=$(count clean); [ "$N" = 0 ] && ok "clean: no findings" || { bad "clean: $N findings"; cat "$W/clean.txt"; }
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if($f["class"]==="runtime") exit(1);' "$W/toolkit.json" && ok "toolkit: python3 from Python Toolkit gives no runtime finding" || bad "toolkit: runtime finding"
php -r 'require $argv[1]; $s=new CcScan($argv[2]); $p=$s->provider("python3"); exit($p && $p["plugin"]==="python.toolkit" ? 0 : 1);' "$HERE/src/usr/local/emhttp/plugins/unraid-chronostasis/include/conflicts.php" "$W/sets/toolkit" && ok "toolkit: provider is the Toolkit wrapper" || bad "toolkit provider"
has toolkit '/^vfs-pressure-left-low$/' notice && ok "toolkit: vfs_cache_pressure 10 with no Cache Directories is reported" || bad "vfs leftover not reported"
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if($f["class"]==="flash" && $f["key"]!=="flash-disk.talkers") exit(1);' "$W/busy.json" && ok "busy: only the recently written file counts as a flash write" || bad "old files counted as flash writes"
has missing '/^python3-missing$/' warning && ok "missing: python3 missing with consumers" || bad "missing: python3-missing"
has missing '/^dps-needs-python$/' warning && ok "missing: Docker Page Speedup without python3" || bad "missing: dps"
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f){ if($f["class"]==="flash") exit(1); if($f["key"]==="python3-missing" && strpos(implode(" ",$f["facts"]),"unraid-chronostasis")!==false) exit(1);} exit(0);' "$W/missing.json" && ok "missing (test VM regressions): Chronostasis is no python3 user; Unraid's own flash writes are no plugin's" || bad "missing: self-scan or Unraid flash writes reported"

while IFS='|' read -r key sev what; do
  [ -z "$key" ] && continue
  has busy "$key" "$sev" && ok "busy: $what" || bad "busy: $what ($key $sev)"
done <<'EOF'
/^python3-side-effect$/|notice|python3 as a side effect of cache-mover
/^python3-several$/|notice|several python3 packages at boot (cache-mover + /boot/extra)
/^unwake-cachedirs$/|warning|Unwake with Cache Directories running
/^fuse-\/mnt\/user$/|notice|FUSE layer on /mnt/user
/^patch-.*docker_load$/|notice|two plugins can patch docker_load
/^patch-.*DockerClient\.php$/|notice|Docker Page Speedup patches DockerClient.php
/^smart-several$/|info|several SMART pollers
/^diskviewer-dashboard$/|info|Disk Viewer second view
/^autotweak-tipsandtweaks$/|info|autotweak with Tips and Tweaks
/^knob-governor$/|notice|governor set to different values by two plugins
/^autotweak-tcp-disabled$/|notice|autotweak TCP disabled
/^realtek-r8169-blacklist$/|notice|two Realtek driver plugins
/^shared-r8169\.conf$/|notice|r8169.conf written by two plugins
/^opt-r8125$/|warning|r8125 options in two files
/^blloaded-r8169$/|notice|blacklisted r8169 loaded
/^autotweak-r8125-conf$/|info|autotweak and System Drivers both on r8125.conf
/^ca\.mover\.tuning-deprecated$/|warning|deprecated fork, from the cached feed
/^active\.directory-maxver$/|warning|MaxVer exceeded on 7.4.1
/^disk\.talkers-requires-deprecated$/|notice|Requires names a deprecated plugin
/^simple-mover-cacomment$/|info|CA comment shown
/^simplemover-movertuning$/|notice|Simple Mover with Mover Tuning
/^os-theme\.engine$/|info|plugin retired by Unraid
/^files-otherpkg.*sharedlib/|warning|two packages own one file
/^orphan-oldtool/|warning|package from a removed plugin's folder
/^boot-extra$/|info|/boot/extra packages
/^port-8080$/|warning|two plugins on port 8080
/^cron-03:00/|info|two jobs at 03:00
/^flash-disk\.talkers$/|notice|recent flash write by disk.talkers
EOF
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if(strpos($f["key"],"smart-nostandby")===0 || !empty($f["heuristic"])) exit(1); exit(0);' "$W/busy.json" && grep -q 'example.diskpoller' "$W/busy.txt" && ok "busy: a plugin calling smartctl without a guard on its line is counted, not judged (heuristic left out)" || bad "busy: heuristic finding"
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if($f["shareKey"]!==$f["key"] && !preg_match("/\\((package|private plugin)\\)$/",$f["shareKey"])) exit(1); foreach($r["list"] as $p) if(!isset($p["name"],$p["version"],$p["public"])) exit(1); exit(isset($r["list"]) ? 0 : 1);' "$W/busy.json" && ok "busy: every finding has a share id, the report lists plugins with versions" || bad "busy: shareKey or list"
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if($f["key"]==="vfs-pressure-left-low") exit(1);' "$W/busy.json" && ok "busy: no vfs_cache_pressure leftover while Cache Directories runs" || bad "vfs rule fired with cache_dirs running"
php -r '$r=json_decode(file_get_contents($argv[1]),true); $c=0; foreach($r["findings"] as $f) if($f["kb"] && !$f["sources"]) $c++; exit($c);' "$W/busy.json" && ok "busy: every knowledge-base finding carries a source" || bad "finding without source"
grep -q 'same plugin from another maintainer, not deprecated in Community Applications (not assessed here): Mover Tuning by masterwishx' "$W/busy.txt" && ok "busy: names the kept-up fork of the deprecated plugin" || bad "no fork named"

if [ -n "${TIMETABLE:-}" ]; then
  php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if(strpos($f["key"],"cron-0")===0) exit(1); foreach($r["notes"] as $n) if(strpos($n,"install Timetable")!==false) exit(1);' "$W/timetable.json" \
    && ok "timetable: with Timetable installed the schedule check is Timetable's, not the fallback" || bad "timetable: fallback used"
  grep -h 'cron' "$W/timetable.txt" | head -3
fi

# F38-F41, F47 (2026.12.07b): each detector on the clash set, silent on the noclash set (negative control)
fact() { php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if(preg_match($argv[2],$f["key"]) && preg_match($argv[3],implode(" | ",$f["facts"]))) exit(0); exit(1);' "$W/$1.json" "$2" "$3"; }
while IFS='|' read -r key sev what; do
  [ -z "$key" ] && continue
  has clash "$key" "$sev" && ok "clash: $what" || bad "clash: $what ($key $sev)"
done <<'EOF'
/^unraidfile-radeontop-2023\.02\.22$/|notice|F38 Radeon-TOP's package holds Unraid's amdgpu.ids (record without arch and build)
/^unraidfile-unraid-ltfs-2025\.01\.22$/|notice|F38 LTFS's package holds the three ICU links
/^sysdir-owner-mode$/|warning|F38/F47 / and /usr mode 775, /usr/local owned by uid 1000
/^rootpkg-unraid-ltfs-2025\.01\.22$/|notice|F38 LTFS package known to set mode 775
/^rootpkg-networkstats-2022\.08\.25-x86_64-1$/|notice|F47 Network Stats package known to set uid 1000
/^networkstats-dvm$/|warning|F39 Network Stats next to Data Volume Monitor
/^networkstats-dvm-error$/|warning|F39 Data Volume Monitor in plugins-error because of Network Stats
/^sharedpkg-net-snmp$/|notice|F39 net-snmp from SNMP, NUT v3 brings its own copy
/^perlxs-net-snmp-5\.9\.4-x86_64-5$/|warning|F40 NetSNMP modules built for perl 5.40 on perl 5.44
/^python3-split$/|warning|F41 pip and pip3 from Python Toolkit, python3 from Cache Mover
/^sharedpkg-vnstat/|notice|F39 vnstat from Data Volume Monitor, Network Stats brings its own copy
EOF
has removed '/^unraidfile-gone-radeontop-2023\.02\.22$/' warning && ok "removed: amdgpu.ids gone after Radeon-TOP's removal, its removed record named" || bad "removed: unraidfile-gone"
fact clash '/^sysdir-owner-mode$/' '#/: mode 775 .*\| /usr: mode 775.*\| /usr/local: owned by uid 1000#' && ok "clash: folder finding names each folder with what is wrong" || bad "clash: folder facts"
fact clash '/^sysdir-owner-mode$/' '#installed package unraid-ltfs-2025\.01\.22 .*seen in 2025\.01\.22.*installed package networkstats-2022\.08\.25-x86_64-1#' && ok "clash: folder finding names the known packages" || bad "clash: folder finding without packages"
fact clash '/^python3-split$/' '#pip3? is /usr/bin/pip3?, from the plugin python\.toolkit .*runs Python Toolkit instance 2fd58dea, not /usr/bin/python3\.12#' && ok "clash: split finding says which interpreter each runs" || bad "clash: split facts"
fact clash '/^sharedpkg-net-snmp$/' '#nut3 brings its own copy: /boot/config/plugins/nut3/net-snmp-5\.9\.4-x86_64-1\.txz.*removing snmp removes.*libnetsnmp\.so\.40#' && ok "clash: shared package names both plugins and NUT's library" || bad "clash: shared facts"
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if($f["key"]==="err-dwdvm.plg") exit(1); exit(0);' "$W/clash.json" && ok "clash: the plugins-error file the Network Stats finding explains is not listed again" || bad "clash: dwdvm.plg listed twice"
# plugin versions: equal (Network Stats 2022.08.25: no note), newer (LTFS 2026.01.01: not yet checked), older (Data Volume Monitor 2026.01.01)
fact clash '/^unraidfile-unraid-ltfs/' '#unraid-ltfs: seen in 2025\.01\.22; not yet checked in 2026\.01\.01, so it may be fixed#' && php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if($f["key"]==="unraidfile-unraid-ltfs-2025.01.22") exit(empty($f["unverified"])?1:0); exit(1);' "$W/clash.json" && ok "versions: newer plugin than seen: finding kept, marked not yet checked" || bad "versions: newer"
fact clash '/^unraidfile-radeontop/' '#unraid-ltfs:#' && bad "versions: a version note for a plugin the finding does not name" || ok "versions: the note names only the plugins of the finding"
fact clash '/^networkstats-dvm$/' '#dvm: seen in 2026\.11\.23\.03; this server has 2026\.01\.01#' && ok "versions: older plugin than seen: finding with the version seen" || bad "versions: older"
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if($f["key"]==="networkstats-dvm") { foreach($f["facts"] as $x) if(strpos($x,"networkstats:")===0) exit(1); exit(empty($f["unverified"])?0:1);} exit(1);' "$W/clash.json" && ok "versions: same version as seen: no version note" || bad "versions: equal"
fact clash '/^unraidfile-/' '#Fix Common Problems is not installed#' && ok "fcp: not installed: own finding, says so" || bad "fcp: not installed"
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if(preg_match($argv[2],$f["key"])) {fwrite(STDERR,"  hit: ".$f["key"]."\n"); exit(1);} exit(0);' "$W/noclash.json" '/^(unraidfile|sysdir|rootpkg|networkstats-dvm|sharedpkg|perlxs|python3-split)/' && ok "noclash: the same plugins without the conflicts give none of these findings (negative control)" || bad "noclash: false positive"
# Fix Common Problems: has the check (in tests.php and its scan list) -> pointer only; defined but not run -> own finding
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if(preg_match("/^(unraidfile|sysdir-owner-mode|networkstats-dvm-error|perlxs|python3-split)/",$f["key"])) {fwrite(STDERR,"  hit: ".$f["key"]."\n"); exit(1);} $c=array_column($r["fcpPointers"],"check"); foreach(["systemDirectoryOwnership","unraidFileFromPlugin","pipPython3Mismatch","perlModulesForOtherPerl","pluginInstallFailedAtBoot"] as $x) if(!in_array($x,$c,true)) {fwrite(STDERR,"  no pointer $x\n"); exit(1);} exit(0);' "$W/fcphas.json" && ok "fcphas: FCP runs the checks: pointers only, no second finding" || bad "fcphas: duplicate finding or missing pointer"
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if($f["key"]==="err-dwdvm.plg") exit(1); exit(0);' "$W/fcphas.json" && ok "fcphas: the plugins-error file FCP covers is not listed by Chronostasis either" || bad "fcphas: err-dwdvm.plg listed"
has fcphas '/^rootpkg-unraid-ltfs/' notice && has fcphas '/^sharedpkg-net-snmp$/' notice && ok "fcphas: what FCP does not check (known packages, shared packages) stays" || bad "fcphas: kept findings missing"
fact fcplacks '/^sysdir-owner-mode$/' '#Fix Common Problems 2026\.12\.01 does not check this yet \(no systemDirectoryOwnership in its scan list\)#' && fact fcplacks '/^python3-split$/' '#does not check this yet \(no pipPython3Mismatch#' && ok "fcplacks: a check commented out of FCP's scan list, or missing: own finding, says FCP does not check it yet" || bad "fcplacks"
php -r '$r=json_decode(file_get_contents($argv[1]),true); exit(empty($r["fcpPointers"])?0:1);' "$W/fcplacks.json" && ok "fcplacks: no pointers" || bad "fcplacks: pointer without a running check"
# live run regressions: each line is a finding the first read-only run on two test servers got wrong or right
lhas() { has livecases "$1" "$2"; }
lnone() { php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f){ $t=$f["key"]." ".$f["title"]; if(preg_match($argv[2],$t)) {fwrite(STDERR,"  hit: ".$f["key"]." | ".$f["title"]."\n"); exit(1);} } exit(0);' "$W/livecases.json" "$1"; }
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if(strpos(implode(" ",$f["facts"]),"unRAIDServer")!==false) exit(1);' "$W/livecases.json" && ok "live: Unraid's own update plugin is not reported as a patcher" || bad "live: unRAIDServer reported"
lhas '#^patch-/usr/local/sbin/mdcmd$#' notice && grep -q 'parity.check.tuning changed Unraid.s mdcmd' "$W/livecases.txt" && ok "live: Parity Check Tuning's mdcmd, changed now (backup copy)" || bad "live: mdcmd"
lhas '#^patch-/usr/local/emhttp/plugins/dynamix/scripts/parity_history$#' notice && ok "live: parity_history once, under its real path" || bad "live: parity_history"
lnone '/patch-\S*(\.orig|\.old|page-)\b|webGui|Something changes/' && ok "live: backup copies and the webGui alias are folded into the file they belong to" || bad "live: unfolded copies"
lhas '#^patch-/usr/local/emhttp/plugins/dynamix/OpenDevices\.page$#' info && ok "live: Unassigned Devices' Open Devices rename, one finding, Limetech plugin = info" || bad "live: OpenDevices"
lnone '/font-cases|rc\.diskinfo|preclear_disk_ori|age_mover|rc\.tweaks/' && ok "live: a tested file and plugins' own files in sbin and rc.d are not patches" || bad "live: own files reported"
lnone '#^patch-/usr/local/sbin/mover #' && grep -q "ca.mover.tuning changes Unraid's mover only on Unraid below 7.2.1 (" "$W/livecases.txt" && ok "live: Mover Tuning backs up mover only below 7.2.1: no finding on 7.3.6, a note says why" || bad "live: mover"
lnone '/orphan-r8125/' && ok "live: r8125 package belongs to unraid-r8125 (folder r8125-driver via nested entities)" || bad "live: r8125 orphan"
lnone '/unraid-flux-capacitor|unraid-cve-lens/' && ok "live: reads and data files are not writes or uses (Flux Capacitor, CVE Lens)" || bad "live: reader reported"
lhas '#^knob-governor$#' info && grep -q 'to the same value (powersave)' "$W/livecases.txt" && ok "live: same governor in both plugins is info, named, with the value" || bad "live: governor same value"
lhas '#^knob-turbo$#' info && ok "live: same turbo setting is info" || bad "live: turbo"
lnone '/syslinux-after-cr|knob-cmdline|shared-r8125|^flash-/' && ok "live: CRLF file with nothing after a carriage return, a read of syslinux.cfg, one writer, Unraid's own flash writes: no findings" || bad "live: extra findings"
# second live run
lnone '/DashboardCustomTileExample|CA_preHook|CA_postHook|00-folderview|ParityHistory|DockerClient/' && ok "live 2: Unraid's own disabled copy, plugins' hook files in Unraid's folders, a branch for old Unraid: no findings" || bad "live 2: stock-folder files reported"
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) foreach($f["facts"] as $x) if(strpos($x,"ca.update.applications: /usr/local/emhttp/plugins/community.applications")===0) exit(1);' "$W/livecases.json" && ok "live 2: a plugin that only tests CA's folder is not handed CA's code" || bad "live 2: CA code attributed to Auto Update"
lhas '#^patch-/etc/rc\.d/rc\.local_shutdown$#' info && grep -q "names tips.and.tweaks's folder" "$W/livecases.txt" && ok "live 2: Tips and Tweaks' lines in rc.local_shutdown are seen as a change now" || bad "live 2: rc.local_shutdown"
lhas '#^nut-dw-deprecated$#' warning && grep -q 'not deprecated in Community Applications (not assessed here): Network UPS Tools (NUT) v3 by andrebrait' "$W/livecases.txt" && ok "live 2: deprecated NUT names the fork of the same repository with a new file name" || bad "live 2: NUT successor"
lhas '#^ulldpd-deprecated$#' warning && grep -q 'LLDP for UNRAID by davidcoulson' "$W/livecases.txt" && ok "live 2: deprecated LLDP names the fork with the same file name" || bad "live 2: LLDP successor"
# third live run
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if($f["key"]==="nut-dw-deprecated") { $res=implode(" ",$f["resolution"]); exit($f["kb"]==="ca-deprecated-nosuccessor" && stripos($res,"successor first")===false && stripos($res,"choice is yours")!==false && preg_match("/andrebrait \\(.*\\): in CA since \\d{4}-\\d\\d-\\d\\d, version .*downloads in CA/", implode(" ",$f["facts"])) ? 0 : 1); } exit(1);' "$W/livecases.json" && ok "live 3: no successor named by CA: candidates listed with facts, the choice is the user's, nothing endorsed" || bad "live 3: NUT resolution endorses a fork"
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) if($f["key"]==="nut-deprecated") exit($f["kb"]==="ca-deprecated" && stripos(implode(" ",$f["resolution"]),"successor first")!==false ? 0 : 1); exit(1);' "$W/livecases.json" && ok "live 3: a successor named in CA's moderator comment: install-the-successor steps" || bad "live 3: named successor"
php -r '$r=json_decode(file_get_contents($argv[1]),true); foreach($r["findings"] as $f) foreach($f["facts"] as $x) if(preg_match("/(\S+:\d+) \(.*\\1 \(/",$x)) exit(1);' "$W/livecases.json" && ok "live 3: one fact per line of code" || bad "live 3: a line of code cited twice"
# the date sign is supporting only
php -r '$r=json_decode(file_get_contents($argv[1]),true); $a=$b=false; foreach($r["findings"] as $f){ $x=implode(" | ",$f["facts"]); if($f["key"]==="patch-/usr/local/sbin/sdspin") $a=strpos($x,"not changed now")!==false && strpos($x,"dated")===false; if($f["key"]==="patch-/usr/local/sbin/mdcmd") $b=strpos($x,"backup copy")!==false && strpos($x,"most files beside it")!==false; } exit($a&&$b?0:1);' "$W/livecases.json" && ok "live 4: a newer date alone is not a change; next to a backup copy it is shown as support" || bad "live 4: date sign"
# shipped files name no server of ours (the knowledge base and comments say "a test server")
# shipped files name none of our own hosts: the names come from an untracked list outside the repository
# (HOST_BLOCKLIST, one extended regex per line), never from this file; without it the check is skipped and says so
if [ -n "${HOST_BLOCKLIST:-}" ] && [ -s "$HOST_BLOCKLIST" ]; then
  # a missing path must fail the check, not pass it (grep exits 2 for it, and the leading ! turned that into ok)
  [ -f "$HERE/README.md" ] && [ -d "$HERE/src" ] && [ -d "$HERE/tests/conflicts" ] && ! grep -rniEf "$HOST_BLOCKLIST" "$HERE/src" "$HERE/README.md" "$HERE/tests/conflicts" && ok "shipped files: no own host names" || bad "shipped files name a host"
else echo "skip shipped files host-name check: no HOST_BLOCKLIST (the pre-push privacy scan covers it)"; fi
# knowledge base: every entry has sources, added and recheck dates
php -r '$k=json_decode(file_get_contents($argv[1]),true); $bad=[]; foreach($k["entries"] as $e) if(empty($e["sources"])||empty($e["added"])||empty($e["recheck"])||empty($e["resolution"])||empty($e["why"])) $bad[]=$e["id"]; if($bad){echo implode(",",$bad),"\n"; exit(1);}' "$HERE/src/usr/local/emhttp/plugins/unraid-chronostasis/include/conflicts-kb.json" && ok "knowledge base: every entry has why, resolution, sources, added, recheck" || bad "knowledge base incomplete"

# read-only: nothing in the busy set changes (content, size, mode, time)
snap() { (cd "$W/sets/busy" && find . -xdev \( -type f -o -type l \) -printf '%p %s %m %T@ %l\n' | sort; find . -xdev -type f -exec md5sum {} + | sort) | md5sum; }
B=$(snap); php "$S" --root "$W/sets/busy" >/dev/null 2>&1; A=$(snap)
[ "$B" = "$A" ] && ok "read-only: the busy set is unchanged after a scan" || bad "the scan changed files"

# no wake: no open/stat under <root>/dev or <root>/mnt, no exec but php itself
if command -v strace >/dev/null; then
  R=$W/sets/busy; mkdir -p "$R/mnt/disk1"; echo x >"$R/mnt/disk1/f"
  waker() { awk -v r="$R" 'index($0, "\"" r "/dev/") || index($0, "\"" r "/mnt/") || (/execve\(/ && !/php/) {n++} END {print n+0}' "$1"; }
  strace -f -qq -e trace=file,execve -o "$W/strace.scan" php "$S" --root "$R" >/dev/null 2>&1
  N=$(waker "$W/strace.scan"); L=$(wc -l <"$W/strace.scan")
  [ "$N" = 0 ] && [ "$L" -gt 100 ] && ok "no wake: $L file calls traced, none under /dev or /mnt, no program run" || bad "no wake: $N calls under /dev, /mnt or exec ($L traced)"
  strace -f -qq -e trace=file,execve -o "$W/strace.control" bash -c "cat '$R/mnt/disk1/f' '$R/dev/'* >/dev/null 2>&1; ls '$R/dev' >/dev/null"
  N=$(waker "$W/strace.control")
  [ "$N" -gt 0 ] && ok "no-wake control: a reader of /dev and /mnt is caught ($N calls)" || bad "control not caught"
else bad "strace missing"; fi

# smoke: the container's own / (not Unraid): must finish, no PHP messages
php "$S" --json >"$W/self.json" 2>"$W/self.err"; rc=$?
[ $rc = 0 ] && [ ! -s "$W/self.err" ] && ok "smoke: a scan of this container's own / finishes cleanly" || { bad "smoke rc=$rc"; head "$W/self.err"; }
exit $fail
