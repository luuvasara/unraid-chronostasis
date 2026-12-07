#!/bin/bash
# make-sets.sh OUT FIXTURES FEED - example servers for the conflict detectors, each a directory laid out like "/".
# Hardware and Unraid's disk state come from storage-hardware-fixtures (hwfx); the plugins are example data written
# here. Plugins named example.* are invented; the real plugin names carry only lines that match what those plugins
# do by their own source or documentation (cited in include/conflicts-kb.json), so no claim about them is invented.
set -euo pipefail
OUT=$1 FX=$2 FEED=$3
mkdir -p "$OUT"

load() { php -r 'require $argv[1]."/lib/hwfx.php"; hwfx_load($argv[1]."/hosts/".$argv[2], $argv[3]);' "$FX" "$1" "$2"; }
w() { mkdir -p "$(dirname "$R$1")"; cat >"$R$1"; }          # w PATH <<< content
plg() { # plg NAME URL [BODY]: /boot/config/plugins/NAME.plg and the /var/log/plugins link the plugin manager makes
  # (PV=VERSION plg ... gives the plugin another version than 2026.12.01)
  local n=$1 u=$2 body=${3:-}
  w "/boot/config/plugins/$n.plg" <<EOF
<?xml version='1.0' standalone='yes'?>
<!DOCTYPE PLUGIN [
<!ENTITY name "$n">
<!ENTITY author "example">
<!ENTITY version "${PV:-2026.12.01}">
<!ENTITY pluginURL "$u">
]>
<PLUGIN name="&name;" author="&author;" version="&version;" pluginURL="&pluginURL;">
$body
</PLUGIN>
EOF
  mkdir -p "$R/var/log/plugins"; ln -sf "../../../boot/config/plugins/$n.plg" "$R/var/log/plugins/$n.plg"
}
record() { # record FULLNAME LOCATION FILE...: a pkgtools record
  local full=$1 loc=$2; shift 2
  { echo "PACKAGE NAME:     $full"; echo "PACKAGE LOCATION: $loc"; echo "FILE LIST:"; echo "./"; printf '%s\n' "$@"; } | w "/var/lib/pkgtools/packages/$full"
}
base() { # every set: Unraid's version, its stock webGUI files, shfs on /mnt/user, empty /proc parts
  echo "version=\"$1\"" | w /etc/unraid-version
  echo '<?php /* stock */' | w /usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php
  echo '<?php sleep(1);' | w /usr/local/emhttp/plugins/dynamix.docker.manager/nchan/docker_load
  echo '<?php /* stock */' | w /usr/local/emhttp/plugins/dynamix/include/Helpers.php
  # the flash drive is the device Unraid's disks.ini (from the fixture) names in its ["flash"] section
  local fl; fl=$(awk '/^\["flash"\]/{f=1;next} /^\[/{f=0} f&&/^device=/{gsub(/device=|"/,"");print}' "$R/var/local/emhttp/disks.ini")
  [ -n "$fl" ] || { echo "no flash device in the fixture" >&2; return 1; }
  printf 'rootfs / rootfs rw 0 0\n/dev/%s1 /boot vfat rw 0 0\nshfs /mnt/user fuse.shfs rw 0 0\n' "$fl" | w /proc/mounts
  printf '   8       1 %s1 100 0 2000 10 6838 0 75298 50 0 0 0\n   8       0 %s 120 0 2400 12 6875 0 75460 52 0 0 0\n' "$fl" "$fl" | w /proc/diskstats
  echo '86400.00 100.00' | w /proc/uptime
  : | w /proc/modules
  echo 100 | w /proc/sys/vm/vfs_cache_pressure
  mkdir -p "$R/var/lib/pkgtools/packages" "$R/var/lib/pkgtools/scripts" "$R/boot/config/plugins"
}

# ---- clean: no plugins at all. Every detector must stay silent (the control for false positives).
R=$OUT/clean; rm -rf "$R"; mkdir -p "$R"; load nvme-mini "$R"; base 7.4.0
record aaa_base-15.1-x86_64-1 "" etc/profile
cp "$FEED" "$R/tmp-feed.json"; mkdir -p "$R/tmp/fix.common.problems"; mv "$R/tmp-feed.json" "$R/tmp/fix.common.problems/templates.json"

# ---- toolkit: python3 from Python Toolkit, one consumer. No runtime finding expected.
R=$OUT/toolkit; rm -rf "$R"; mkdir -p "$R"; load nvme-mini "$R"; base 7.4.0
plg python.toolkit https://raw.githubusercontent.com/Kurotaku-sama/unraid.python.toolkit/main/python.toolkit.plg
printf '#!/bin/bash\n# python.toolkit:173443f8:python\nexec /boot/config/plugins/python.toolkit/x "$@"\n' | w /usr/bin/python3
plg disk.talkers https://raw.githubusercontent.com/silkyclouds/unraid-disk-talkers/main/disk.talkers.plg '<FILE Name="/usr/local/emhttp/plugins/disk.talkers/collector.py"/>'
echo 10 | w /proc/sys/vm/vfs_cache_pressure
printf '#!/usr/bin/env python3\nimport subprocess\nsubprocess.run(["smartctl", "-n", "standby", "-A", dev])\n' | w /usr/local/emhttp/plugins/disk.talkers/collector.py

# ---- missing: consumers installed, no python3 anywhere.
R=$OUT/missing; rm -rf "$R"; mkdir -p "$R"; load nvme-mini "$R"; base 7.4.0
# Chronostasis itself names python3 in its help text and is no user of it; Unraid's own flash writes (disk.cfg,
# ident.cfg at array start, a .plg saved by the plugin manager) belong to no plugin (both seen on a 7.4.0 test VM)
plg unraid-chronostasis https://raw.githubusercontent.com/luuvasara/unraid-chronostasis/main/unraid-chronostasis.plg
echo "<?php const T = ['Shared commands', 'python3 comes with a cache plugin, and a disk plugin uses it.'];" | w /usr/local/emhttp/plugins/unraid-chronostasis/include/plugins.php
echo 'x' | w /boot/config/disk.cfg; echo 'x' | w /boot/config/ident.cfg; echo 'x' | w /boot/config/pools/cache.cfg
# a plugin installed a minute ago: its packages and settings file are on the flash drive, which is no flash writer
plg example.fresh https://example.invalid/example.fresh.plg
echo x | w /boot/config/plugins/example.fresh/tool-1.0-x86_64-1.txz; echo x | w /boot/config/plugins/example.fresh/example.fresh-2026.12.01-x86_64-1.txz; echo 'A=1' | w /boot/config/plugins/example.fresh/example.fresh.cfg
plg disk.talkers https://raw.githubusercontent.com/silkyclouds/unraid-disk-talkers/main/disk.talkers.plg
plg docker.page.speedup https://raw.githubusercontent.com/ghzgod/unraid-docker-page-speedup/main/docker.page.speedup.plg

# ---- busy: one of each class, on the SATA + HBA + NVMe example host, Unraid 7.4.1.
R=$OUT/busy; rm -rf "$R"; mkdir -p "$R"; load sata-hba-nvme "$R"; base 7.4.1
mkdir -p "$R/tmp/fix.common.problems"; cp "$FEED" "$R/tmp/fix.common.problems/templates.json"
# runtime: python3 3.12.8 as a side effect of Cache Mover (cache-mover.plg:217-241 installs its bundled package)
plg cache-mover https://raw.githubusercontent.com/alturismo/unraid-cache-mover/master/cache-mover.plg 'upgradepkg --install-new /boot/config/plugins/cache-mover/python3-3.12.8-x86_64-1.txz'
: | w /boot/config/plugins/cache-mover/python3-3.12.8-x86_64-1.txz
record python3-3.12.8-x86_64-1 /boot/config/plugins/cache-mover/python3-3.12.8-x86_64-1.txz usr/bin/python3.12 usr/lib64/libpython3.12.so.1.0
echo '( cd usr/bin ; rm -rf python3 )
( cd usr/bin ; ln -sf python3.12 python3 )' | w /var/lib/pkgtools/scripts/python3-3.12.8-x86_64-1
echo bin | w /usr/bin/python3.12; ln -sf python3.12 "$R/usr/bin/python3"
: | w /boot/extra/python3-3.11.9-x86_64-1.txz
# consumer that also keeps a database on the flash drive
plg disk.talkers https://raw.githubusercontent.com/silkyclouds/unraid-disk-talkers/main/disk.talkers.plg
printf '#!/usr/bin/env python3\nsubprocess.run(["smartctl", "-n", "standby", "-A", dev])\n' | w /usr/local/emhttp/plugins/disk.talkers/collector.py
echo db | w /boot/config/plugins/disk.talkers/history.sqlite3
# webGUI patchers: Docker Page Speedup (its .plg) and an invented second one on the same file
plg docker.page.speedup https://raw.githubusercontent.com/ghzgod/unraid-docker-page-speedup/main/docker.page.speedup.plg 'DC="/usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php"
DL="/usr/local/emhttp/plugins/dynamix.docker.manager/nchan/docker_load"
sed -i "s/sleep(1);/sleep(3);/" /usr/local/emhttp/plugins/dynamix.docker.manager/nchan/docker_load'
echo '<?php /* stock */' | w /usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php.dpspeedup.orig
plg example.dockerpoll https://example.invalid/example.dockerpoll.plg 'sed -i "s/sleep(1);/sleep(2);/" /usr/local/emhttp/plugins/dynamix.docker.manager/nchan/docker_load'
# Unwake on /mnt/user and Cache Directories still running (forum 201382)
plg unwake https://github.com/kaedinger/unwake/releases/latest/download/unwake.plg
plg dlandon.cache.dirs https://raw.githubusercontent.com/unraid/cache_dirs/master/dlandon.cache.dirs.plg
echo cache_dirs | w /proc/4242/comm
printf 'unwaked /mnt/user fuse.unwaked rw,nosuid,nodev 0 0\n' >>"$R/proc/mounts"
echo 10 | w /proc/sys/vm/vfs_cache_pressure
# SMART pollers: Disk Viewer with a standby guard (its own description), an invented one without
plg diskviewer https://github.com/Lazaros-Chalkidis/unraid-diskviewer/raw/main/diskviewer.plg
echo 'exec("smartctl -n standby -A /dev/$dev");' | w /usr/local/emhttp/plugins/diskviewer/include/smart.php
plg example.diskpoller https://example.invalid/example.diskpoller.plg
echo 'smartctl -a /dev/$d >> /tmp/example.log' | w /usr/local/emhttp/plugins/example.diskpoller/poll.sh
# power settings: autotweak and Tips and Tweaks, CRLF syslinux.cfg, TCP disabled
plg autotweak https://github.com/fuzzy01/autotweak/releases/latest/download/autotweak.plg
printf '#!/bin/bash\necho "$gov" > /sys/devices/system/cpu/cpu$i/cpufreq/scaling_governor\necho "options r8125 aspm=$v" > /boot/config/modprobe.d/r8125.conf\nawk -f x /boot/syslinux/syslinux.cfg\n' | w /usr/local/emhttp/plugins/autotweak/scripts/autotweak
echo '#!/bin/bash' | w /usr/local/emhttp/plugins/autotweak/event/started
echo 'TWEAK_TCP="disable"' | w /boot/config/plugins/autotweak/autotweak.cfg
echo 33554432 | w /proc/sys/net/core/rmem_max      # autotweak's restore_tcp value
plg tips.and.tweaks https://raw.githubusercontent.com/unraid/tips.and.tweaks/master/tips.and.tweaks.plg
echo 'cpufreq-set -c $cpu -g $CPU_GOVERNOR' | w /usr/local/emhttp/plugins/tips.and.tweaks/scripts/rc.tweaks
echo '#!/bin/bash' | w /usr/local/emhttp/plugins/tips.and.tweaks/event/started
# a parameter appended after the carriage return of a CRLF line: lost
printf 'default menu.c32\r\nlabel Unraid OS\r\n  kernel /bzimage\r nmi_watchdog=0\r\n  append initrd=/bzroot\r\n' | w /boot/syslinux/syslinux.cfg
echo 'BOOT_IMAGE=/bzimage initrd=/bzroot' | w /proc/cmdline
echo powersave | w /sys/devices/system/cpu/cpu0/cpufreq/scaling_governor
# Realtek driver plugins sharing r8169.conf (r8125-aspm/prs/plg-r8127-blacklist)
plg unraid-r8125 https://raw.githubusercontent.com/jinlife/unraid-r8125-r8152-driver/main/unraid-r8125.plg 'echo "blacklist r8169" >> /boot/config/modprobe.d/r8169.conf
echo "options r8125 aspm=1" > /boot/config/modprobe.d/r8125-aspm.conf'
plg unraid-r8127 https://raw.githubusercontent.com/jinlife/unraid-r8125-r8152-driver/main/unraid-r8127.plg 'echo "blacklist r8169" >> /boot/config/modprobe.d/r8169.conf'
echo 'blacklist r8169' | w /boot/config/modprobe.d/r8169.conf
echo 'options r8125 aspm=0' | w /boot/config/modprobe.d/r8125.conf
echo 'options r8125 aspm=1' | w /boot/config/modprobe.d/r8125-aspm.conf
echo 'r8169 118784 0 - Live 0x0000000000000000' | w /proc/modules
# CA feed status: a deprecated fork (Mover Tuning by hugenbdd), Simple Mover next to it, a MaxVer plugin on 7.4.1
plg ca.mover.tuning https://raw.githubusercontent.com/hugenbd/ca.mover.tuning/master/plugins/ca.mover.tuning.plg
plg simple-mover https://raw.githubusercontent.com/alturismo/unraid-simple-mover/master/simple-mover.plg
plg active.directory https://raw.githubusercontent.com/joshmans/unraid-active-directory-extras/main/active.directory.plg
echo x | w /boot/config/plugins-error/theme.engine.plg
# files: two invented plugins whose packages share a library; a package from a removed plugin's folder
plg example.alpha https://example.invalid/example.alpha.plg 'upgradepkg --install-new /boot/config/plugins/example.alpha/sharedlib-1.0-x86_64-1.txz'
plg example.beta https://example.invalid/example.beta.plg 'upgradepkg --install-new /boot/config/plugins/example.beta/otherpkg-2.0-x86_64-1.txz'
record sharedlib-1.0-x86_64-1 /boot/config/plugins/example.alpha/sharedlib-1.0-x86_64-1.txz usr/lib64/libshared.so.1
record otherpkg-2.0-x86_64-1 /boot/config/plugins/example.beta/otherpkg-2.0-x86_64-1.txz usr/bin/othertool usr/lib64/libshared.so.1
record oldtool-1.0-x86_64-1 /boot/config/plugins/example.removed/oldtool-1.0-x86_64-1.txz usr/bin/oldtool
# ports and schedules of the two invented plugins
echo 'WEBPORT="8080"' | w /boot/config/plugins/example.alpha/example.alpha.cfg
echo 'PORT="8080"' | w /boot/config/plugins/example.beta/example.beta.cfg
echo '0 3 * * * /usr/local/emhttp/plugins/example.alpha/backup.sh' | w /boot/config/plugins/example.alpha/backup.cron
echo '0 3 * * * /usr/local/emhttp/plugins/example.beta/scrub.sh' | w /boot/config/plugins/example.beta/scrub.cron
printf '  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n   0: 00000000:1F90 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 5555 1\n' | w /proc/net/tcp
echo x | w /proc/200/cmdline; mkdir -p "$R/proc/200/fd"; ln -sf 'socket:[5555]' "$R/proc/200/fd/3"
printf '/usr/bin/docker-proxy\0-host-port\08080\0' | w /proc/200/cmdline
# ---- timetable: two jobs at 03:00 with Timetable installed: the schedule check uses Timetable's collectors
if [ -n "${TIMETABLE:-}" ]; then
  R=$OUT/timetable; rm -rf "$R"; mkdir -p "$R"; load nvme-mini "$R"; base 7.4.0
  plg unraid-timetable https://raw.githubusercontent.com/luuvasara/unraid-timetable/main/unraid-timetable.plg
  mkdir -p "$R/usr/local/emhttp/plugins/unraid-timetable"; cp -a "$TIMETABLE/include" "$R/usr/local/emhttp/plugins/unraid-timetable/"
  plg example.alpha https://example.invalid/example.alpha.plg; plg example.beta https://example.invalid/example.beta.plg
  echo '0 3 * * * /usr/local/emhttp/plugins/example.alpha/backup.sh' | w /boot/config/plugins/example.alpha/backup.cron
  echo '0 3 * * * /usr/local/emhttp/plugins/example.beta/scrub.sh' | w /boot/config/plugins/example.beta/scrub.cron
  printf '# Generated\n0 3 * * * /usr/local/emhttp/plugins/example.alpha/backup.sh\n0 3 * * * /usr/local/emhttp/plugins/example.beta/scrub.sh\n' | w /etc/cron.d/root
fi

# ---- livecases: every pattern the first live run on two servers (2026-12-06)
# got wrong or right, as short replicas of the lines named there. Plugin names are the real ones; the lines are reduced
# copies of the cited plg lines, so each case can be checked against its source.
R=$OUT/livecases; rm -rf "$R"; mkdir -p "$R"; load nvme-mini "$R"; base 7.3.6
ln -sfn plugins/dynamix "$R/usr/local/emhttp/webGui"      # webgui emhttp/webGui -> plugins/dynamix
for f in mdcmd mover mover.old plugin; do echo stock | w /usr/local/sbin/$f; done
echo stock | w /usr/local/emhttp/plugins/dynamix/scripts/parity_history
echo stock | w /usr/local/emhttp/plugins/dynamix/scripts/parity_control
echo stock | w /usr/local/emhttp/plugins/dynamix/scripts/notify
echo stock | w /usr/local/emhttp/plugins/dynamix/styles/font-cases.ttf
echo stock | w /usr/local/emhttp/plugins/dynamix/OpenDevices.page-
echo stock | w /etc/rc.d/rc.local_shutdown
# 1. Unraid's own update plugin (unRAIDServer.plg:129,345 on both servers): not a third party
plg unRAIDServer https://stable.example.invalid/unRAIDServer.plg 'PLUGIN=/usr/local/sbin/plugin
sed -i "s/x/y/" /usr/local/sbin/mdcmd'
# 2. Parity Check Tuning (its .plg): mdcmd and parity_history replaced, .orig copies kept
plg parity.check.tuning https://raw.githubusercontent.com/itimpi/parity.check.tuning/master/parity.check.tuning.plg '<!ENTITY plugin "parity.check.tuning">
mv -f /usr/local/sbin/mdcmd /usr/local/sbin/mdcmd.orig
cp /usr/local/emhttp/plugins/&plugin;/&plugin;.mdcmd /usr/local/sbin/mdcmd
mv -f /usr/local/emhttp/plugins/dynamix/scripts/parity_history /usr/local/emhttp/plugins/dynamix/scripts/parity_history.orig
cp /usr/local/emhttp/plugins/&plugin;/parity.check.history.php /usr/local/emhttp/plugins/dynamix/scripts/parity_history'
echo stock | w /usr/local/sbin/mdcmd.orig; echo stock | w /usr/local/emhttp/plugins/dynamix/scripts/parity_history.orig
# 3. Unassigned Devices (its .plg): Unraid's Open Devices page renamed away
plg unassigned.devices https://raw.githubusercontent.com/unraid/unassigned.devices/master/unassigned.devices.plg 'if [[ -e /usr/local/emhttp/plugins/dynamix/OpenDevices.page ]]; then
  mv -f /usr/local/emhttp/plugins/dynamix/OpenDevices.page /usr/local/emhttp/plugins/dynamix/OpenDevices.page-
fi'
# 4. Community Applications (its .plg): tests a stock file, edits its own page
plg community.applications https://raw.githubusercontent.com/unraid/community.applications/master/plugins/community.applications.plg 'if [[ -e /usr/local/emhttp/plugins/dynamix/styles/font-cases.ttf ]]; then sed -i "s/f0db/e942/g" /usr/local/emhttp/plugins/community.applications/Apps.page; fi'
# 5. Preclear (its .plg, lib.php): its own files under /etc/rc.d and /usr/local/sbin, not Unraid's
plg unassigned.devices.preclear https://raw.githubusercontent.com/unraid/unassigned.devices/master/unassigned.devices.preclear.plg 'ln -sf /usr/local/emhttp/plugins/unassigned.devices.preclear/scripts/rc.diskinfo /etc/rc.d/rc.diskinfo'
echo '<?php file_put_contents("/usr/local/sbin/preclear_disk_ori.sh", $x);' | w /usr/local/emhttp/plugins/unassigned.devices.preclear/include/lib.php
# 6. Tips and Tweaks (its .plg; rc.tweaks): own rc.tweaks link; appends to Unraid's rc.local_shutdown
plg tips.and.tweaks https://raw.githubusercontent.com/unraid/tips.and.tweaks/master/tips.and.tweaks.plg 'ln -sf /usr/local/emhttp/plugins/tips.and.tweaks/scripts/rc.tweaks /usr/local/sbin'
printf '#!/bin/bash\necho "x" >> /etc/rc.d/rc.local_shutdown\ncpufreq-set -c $cpu -g $CPU_GOVERNOR\necho 0 > /sys/devices/system/cpu/intel_pstate/no_turbo\n' | w /usr/local/emhttp/plugins/tips.and.tweaks/scripts/rc.tweaks
echo '#!/bin/bash' | w /usr/local/emhttp/plugins/tips.and.tweaks/event/started
printf 'CPU_GOVERNOR="powersave"\nTURBO_BOOST="yes"\n' | w /boot/config/plugins/tips.and.tweaks/tips.and.tweaks.cfg
# 7. Mover Tuning (its .plg): backs up mover only below 7.2.1 (this set runs 7.3.6); age_mover is its own link
plg ca.mover.tuning https://raw.githubusercontent.com/masterwishx/ca.mover.tuning/master/plugins/ca.mover.tuning.plg 'if version_ge "$UNRAID_VERSION" "7.2.1"; then
    echo "Unraid 7.2.1 or newer - skipping mover script backup."
else
    if [[ ! -f /usr/local/sbin/mover.old ]]; then
        mv /usr/local/sbin/mover /usr/local/sbin/mover.old
    fi
    cp /usr/local/emhttp/plugins/ca.mover.tuning/mover /usr/local/sbin/mover
fi
ln -sf /usr/local/emhttp/plugins/ca.mover.tuning/age_mover /usr/local/sbin/age_mover
<FILE Run="/bin/bash" Method="remove"><INLINE>
if [[ -n "$UNRAID_VERSION" ]] &amp;&amp; ! version_ge "$UNRAID_VERSION" "7.2.1"; then
  if [[ -e /usr/local/sbin/mover.old ]]; then
    mv -f /usr/local/sbin/mover.old /usr/local/sbin/mover
  fi
fi
</INLINE></FILE>'
# 8. Realtek r8125 (its .plg): folder r8125-driver through nested entities
plg unraid-r8125 https://raw.githubusercontent.com/jinlife/unraid-r8125-r8152-driver/main/unraid-r8125.plg '<!ENTITY name "r8125-driver">
<!ENTITY packages "/boot/config/plugins/&name;/packages">'
sed -i 's#<!ENTITY name "unraid-r8125">##' "$R/boot/config/plugins/unraid-r8125.plg"
sed -i '0,/<!ENTITY name "r8125-driver">/{s#<!ENTITY name "r8125-driver">##}' "$R/boot/config/plugins/unraid-r8125.plg"
sed -i 's#^<!DOCTYPE PLUGIN \[#<!DOCTYPE PLUGIN [\n<!ENTITY name "r8125-driver">#' "$R/boot/config/plugins/unraid-r8125.plg"
record r8125-20260621-6.18.64-Unraid-1 /boot/config/plugins/r8125-driver/packages/6.18.64/r8125-20260621-6.18.64-Unraid-1.txz lib/modules/6.18.64-Unraid/r8125.ko
# 9. Flux Capacitor (flux-collect:222-259, rules/30-pcie.json:262): reads power settings, names r8125.conf in advice
plg unraid-flux-capacitor https://raw.githubusercontent.com/luuvasara/unraid-flux-capacitor/main/unraid-flux-capacitor.plg
printf '#!/bin/bash\nG=$(rd /sys/devices/system/cpu/cpu0/cpufreq/scaling_governor)\nP=$(rd /sys/module/pcie_aspm/parameters/policy)\n' | w /usr/local/emhttp/plugins/unraid-flux-capacitor/scripts/flux-collect
echo '{"how": "options r8125 aspm=1 in /boot/config/modprobe.d/r8125.conf"}' | w /usr/local/emhttp/plugins/unraid-flux-capacitor/rules/30-pcie.json
# 10. CVE Lens (include/cpe-map.txt:186): a data file naming python3 is not a consumer
plg unraid-cve-lens https://raw.githubusercontent.com/luuvasara/unraid-cve-lens/main/unraid-cve-lens.plg
echo 'cpe:2.3:a:python:python python3' | w /usr/local/emhttp/plugins/unraid-cve-lens/include/cpe-map.txt
# 11. autotweak (scripts/autotweak: paths through local variables), same values as Tips and Tweaks here
plg autotweak https://github.com/fuzzy01/autotweak/releases/latest/download/autotweak.plg
printf '#!/bin/bash\nset_scaling_governor() {\n  for file in /sys/devices/system/cpu/cpu*/cpufreq/scaling_governor; do\n    echo "$1" > "$file"\n  done\n}\nset_no_turbo() {\n  local file="/sys/devices/system/cpu/intel_pstate/no_turbo"\n  echo "$1" > "$file"\n}\nset_aspm() {\n  local filePath="/boot/config/modprobe.d/r8125.conf"\n  echo "options r8125 aspm=$1" > "$filePath"\n}\n' | w /usr/local/emhttp/plugins/autotweak/scripts/autotweak
echo '#!/bin/bash' | w /usr/local/emhttp/plugins/autotweak/event/started
printf 'POWER_PROFILE="balanced"\nTURBO="enable"\n' | w /boot/config/plugins/autotweak/autotweak.cfg
echo 'performance powersave' | w /sys/devices/system/cpu/cpu0/cpufreq/scaling_available_governors
# 12. a test server's syslinux.cfg: CRLF, but the parameter is before the carriage return and reached the kernel
printf 'default menu.c32\r\nlabel Unraid OS\r\n  kernel /bzimage nmi_watchdog=0\r\n  append initrd=/bzroot\r\n' | w /boot/syslinux/syslinux.cfg
echo 'BOOT_IMAGE=/bzimage nmi_watchdog=0 initrd=/bzroot' | w /proc/cmdline
# 13. Fix Common Problems' Update Assistant reads syslinux.cfg (UpdateAssistant.php:308): a read, not a write
plg fix.common.problems https://raw.githubusercontent.com/unraid/fix.common.problems/master/plugins/fix.common.problems.plg
echo '<?php $cfg = file_get_contents("/boot/syslinux/syslinux.cfg");' | w /usr/local/emhttp/plugins/fix.common.problems/scripts/UpdateAssistant.php
# ---- second live run (2026-12-06)
# 15. Unraid ships a disabled copy itself (webgui emhttp/plugins/dynamix/DashboardCustomTileExample.page-): no plugin
#     is to blame, though every plugin's code holds a "-"
echo stock | w /usr/local/emhttp/plugins/dynamix/DashboardCustomTileExample.page-
# 16. Community Applications links its own hooks into the plugin manager's hook folders (Apps.page:110-112); the
#     folders hold Unraid's pre_plugin_checks/post_plugin_checks, the hooks are CA's
echo stock | w /usr/local/emhttp/plugins/dynamix.plugin.manager/pre-hooks/pre_plugin_checks
echo stock | w /usr/local/emhttp/plugins/dynamix.plugin.manager/post-hooks/post_plugin_checks
printf '<?\n@symlink("/usr/local/emhttp/plugins/community.applications/pluginPreAndPostScripts/CA_preHook","/usr/local/emhttp/plugins/dynamix.plugin.manager/pre-hooks/CA_preHook");\n@symlink("/usr/local/emhttp/plugins/community.applications/pluginPreAndPostScripts/CA_postHook","/usr/local/emhttp/plugins/dynamix.plugin.manager/post-hooks/CA_postHook");\n?>\n' | w /usr/local/emhttp/plugins/community.applications/Apps.page
echo '#!/bin/bash' | w /usr/local/emhttp/plugins/community.applications/pluginPreAndPostScripts/CA_preHook
ln -sf /usr/local/emhttp/plugins/community.applications/pluginPreAndPostScripts/CA_preHook "$R/usr/local/emhttp/plugins/dynamix.plugin.manager/pre-hooks/CA_preHook"
# 17. Auto Update Applications (its .plg): tests CA's folder (not its own code); patches DockerClient.php
#     only below Unraid 6.7.9
plg ca.update.applications https://raw.githubusercontent.com/Squidly271/ca.update.applications/master/plugins/ca.update.applications.plg '<FILE Run="/usr/bin/php">
<INLINE>
<?
  $version = parse_ini_file("/etc/unraid-version");
  if ( is_file("/usr/local/emhttp/plugins/community.applications/Backup.page") ) {
    exit(1);
  }
	if ( version_compare($version['"'"'version'"'"'],"6.7.9","<") ) {
		$DockerClient = file_get_contents("/usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php");
		file_put_contents("/usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php",$DockerClient);
	}
?>
</INLINE>
</FILE>'
# 18. FolderView Plus (plg :10642, :11065): its own hook files in the plugin manager's post-hooks folder
plg folderview.plus https://raw.githubusercontent.com/chodeus/folderview.plus/main/folderview.plus.plg 'ln -sf /usr/local/emhttp/plugins/folderview.plus/scripts/registration.sh /usr/local/emhttp/plugins/dynamix.plugin.manager/post-hooks/00-folderview.plus-registration
rm -f /usr/local/emhttp/plugins/dynamix.plugin.manager/post-hooks/00-folderview.plus-removal'
# 19. Parity Check Tuning's branch for Unraid before 6.11 (its .plg): ParityHistory.php is not on 7.3.6
cat >>"$R/boot/config/plugins/parity.check.tuning.plg" <<'PCT'
<FILE Run="/bin/bash"><INLINE>
if [ -f /usr/local/emhttp/plugins/dynamix/include/ParityHistory.php ]; then
  mv -f /usr/local/emhttp/plugins/dynamix/include/ParityHistory.php /usr/local/emhttp/plugins/dynamix/include/ParityHistory.php.orig
  cp /usr/local/emhttp/plugins/parity.check.tuning/parity.check.history.php /usr/local/emhttp/plugins/dynamix/include/ParityHistory.php
fi
</INLINE></FILE>
PCT
perl -0pi -e 's#</PLUGIN>\n(.+)#$1</PLUGIN>\n#s' "$R/boot/config/plugins/parity.check.tuning.plg"   # keep it inside <PLUGIN>
# 20. Tips and Tweaks' syslog archiving appended to Unraid's rc.local_shutdown (rc.tweaks:128; line 48 on a test server)
printf '#!/bin/bash\n# stock\n\n#archive_logs_start\n/usr/local/emhttp/plugins/tips.and.tweaks/scripts/rc.tweaks save_syslog\n#archive_logs_end\n' | w /etc/rc.d/rc.local_shutdown
# 21. desertwitch's NUT and LLDP plugins, deprecated in CA (2026-11-05); forks of the same repositories are not
mkdir -p "$R/tmp/fix.common.problems"; cp "$FEED" "$R/tmp/fix.common.problems/templates.json"
plg nut-dw https://raw.githubusercontent.com/desertwitch/NUT-unRAID/master/plugin/nut-dw.plg
plg ulldpd https://raw.githubusercontent.com/desertwitch/LLDP-unRAID/main/plugin/ulldpd.plg
# 22. a deprecated plugin whose CA moderator comment names the successor (SimonFair's NUT: "install NUT from Rysz instead")
plg nut https://raw.githubusercontent.com/SimonFair/NUT-unRAID/master/plugin/nut.plg

for f in emhttp_event update_cron sdspin; do echo stock | w /usr/local/sbin/$f; done
plg example.newer https://example.invalid/example.newer.plg 'sed -i "s/a/b/" /usr/local/sbin/sdspin'

# 14. flash writes by Unraid itself and a one-off settings save are not flash writers
mkdir -p "$R/boot/config/plugins/dynamix/notifications/unread"


# ---- clash: F38-F41 and F47 as the test servers showed them (2026-12-07), Unraid 7.4.0, no Fix Common Problems.
#      Versions: Network Stats equal to the one seen, LTFS newer (not yet checked), Data Volume Monitor older.
clash() {
  R=$1; rm -rf "$R"; mkdir -p "$R"; load nvme-mini "$R"; base 7.4.0
  record perl-5.44.0-x86_64-2 "" usr/bin/perl
  # F38 Radeon-TOP: its package lists Unraid's amdgpu.ids (radeontop compile.sh:15); the record has no arch or build
  PV=2023.02.22 plg radeontop https://raw.githubusercontent.com/ich777/unraid-radeontop/master/radeontop.plg
  record radeontop-2023.02.22 /boot/config/plugins/radeontop/radeontop-2023.02.22.txz usr/bin/radeontop usr/share/libdrm/amdgpu.ids
  echo "1002, C1, AMD Radeon" | w /usr/share/libdrm/amdgpu.ids
  # F38 LTFS: the three ICU links (packed as links, so in the file list), and / and /usr at mode 775
  PV=2026.01.01 plg unraid-ltfs https://raw.githubusercontent.com/rezo552/unraid-ltfs/main/unraid-ltfs.plg
  record unraid-ltfs-2025.01.22 /boot/config/plugins/unraid-ltfs/unraid-ltfs-2025.01.22.txz usr/bin/ltfs usr/lib64/libicuuc.so.72.1 usr/lib64/libicuuc.so usr/lib64/libicudata.so usr/lib64/libicui18n.so
  mkdir -p "$R/usr/lib64"; ln -sf libicuuc.so.72.1 "$R/usr/lib64/libicuuc.so"; ln -sf libicudata.so.72.1 "$R/usr/lib64/libicudata.so"; ln -sf libicui18n.so.72.1 "$R/usr/lib64/libicui18n.so"
  chmod 775 "$R" "$R/usr"
  # F47 Network Stats: its package owned by uid 1000 made /usr/local owned by uid 1000
  PV=2022.08.25 plg networkstats https://raw.githubusercontent.com/dorgan/Unraid-networkstats/master/networkstats.plg
  record networkstats-2022.08.25-x86_64-1 /boot/config/plugins/networkstats/networkstats-2022.08.25-x86_64-1.txz usr/local/emhttp/plugins/networkstats/README.md
  : | w /boot/config/plugins/networkstats/vnstat-2.6-x86_64-1_slonly.txz
  mkdir -p "$R/usr/local"; chown 1000:1000 "$R/usr/local"
  # F39 Data Volume Monitor next to it (dvm.plg:139-142), and the older dwdvm in plugins-error after a boot
  PV=2026.01.01 plg dvm https://raw.githubusercontent.com/alexphillips-dev/Data-Volume-Monitor/main/plugin/dvm.plg
  record vnstat-2.14-x86_64-1_dvm /boot/config/plugins/dvm/vnstat-2.14-x86_64-1_dvm.txz usr/sbin/vnstatd
  : | w /boot/config/plugins/dvm/vnstat-2.14-x86_64-1_dvm.txz
  echo x | w /boot/config/plugins-error/dwdvm.plg
  # F39 + F40 SNMP next to NUT v3: SNMP's net-snmp build 5 in use, NUT keeps build 1; NetSNMP modules for perl 5.40
  PV=2024.11.01 plg snmp https://raw.githubusercontent.com/kubedzero/unraid-snmp/main/snmp.plg
  PV=2026.11.24 plg nut3 https://raw.githubusercontent.com/andrebrait/NUT-unRAID/master/plugin/nut3.plg
  : | w /boot/config/plugins/snmp/net-snmp-5.9.4-x86_64-5.txz; : | w /boot/config/plugins/nut3/net-snmp-5.9.4-x86_64-1.txz
  record net-snmp-5.9.4-x86_64-5 /boot/config/plugins/snmp/net-snmp-5.9.4-x86_64-5.txz usr/lib64/libnetsnmp.so.40 usr/lib64/perl5/vendor_perl/auto/NetSNMP/OID/OID.so usr/lib64/perl5/vendor_perl/auto/SNMP/SNMP.so
  for m in NetSNMP/OID/OID SNMP/SNMP; do printf '\177ELF\0\0Perl_xs_handshake\0v5.40.0\0OID.c\0' | w "/usr/lib64/perl5/vendor_perl/auto/$m.so"; done
  # F41 Cache Mover's python3 3.12.8, Python Toolkit's pip and pip3 (instance 2fd58dea, helper_commands.php:514, 527-536)
  PV=2025.09.06 plg cache-mover https://raw.githubusercontent.com/alturismo/unraid-cache-mover/master/cache-mover.plg
  PV=2026.12.01 plg python.toolkit https://raw.githubusercontent.com/Kurotaku-sama/unraid.python.toolkit/main/python.toolkit.plg
  record python3-3.12.8-x86_64-1 /boot/config/plugins/cache-mover/python3-3.12.8-x86_64-1.txz usr/bin/python3.12
  echo '( cd usr/bin ; ln -sf python3.12 python3 )' | w /var/lib/pkgtools/scripts/python3-3.12.8-x86_64-1
  echo bin | w /usr/bin/python3.12; ln -sf python3.12 "$R/usr/bin/python3"
  for c in pip pip3; do printf '#!/bin/sh\n# python.toolkit:2fd58dea:pip\nexec /opt/python.toolkit/2fd58dea/bin/python3 -m pip "$@"\n' | w /usr/bin/$c; done
}
clash "$OUT/clash"

# ---- removed: Radeon-TOP removed without a reboot: amdgpu.ids gone, its record in removed_packages
R=$OUT/removed; rm -rf "$R"; mkdir -p "$R"; load nvme-mini "$R"; base 7.4.0
{ echo "PACKAGE NAME:     radeontop-2023.02.22"; echo "PACKAGE LOCATION: /boot/config/plugins/radeontop/radeontop-2023.02.22.txz"; echo "FILE LIST:"; echo "./"; echo usr/bin/radeontop; echo usr/share/libdrm/amdgpu.ids; } | w /var/lib/pkgtools/removed_packages/radeontop-2023.02.22

# ---- noclash: the same plugins, each without the conflict (negative controls); every new detector stays silent
R=$OUT/noclash; rm -rf "$R"; mkdir -p "$R"; load nvme-mini "$R"; base 7.4.0
record perl-5.44.0-x86_64-2 "" usr/bin/perl
PV=2023.02.22 plg radeontop https://raw.githubusercontent.com/ich777/unraid-radeontop/master/radeontop.plg
record radeontop-2023.02.22 /boot/config/plugins/radeontop/radeontop-2023.02.22.txz usr/bin/radeontop usr/local/emhttp/plugins/radeontop/lib/libdrm_amdgpu.so.1
echo "1002, C1, AMD Radeon" | w /usr/share/libdrm/amdgpu.ids
# a removed package that listed amdgpu.ids, but the file is there again (after a reboot)
{ echo "PACKAGE NAME:     radeontop-2023.02.22"; echo "PACKAGE LOCATION: /boot/config/plugins/radeontop/radeontop-2023.02.22.txz"; echo "FILE LIST:"; echo "./"; echo usr/share/libdrm/amdgpu.ids; } | w /var/lib/pkgtools/removed_packages/radeontop-2023.02.22
PV=2026.12.07 plg unraid-ltfs https://raw.githubusercontent.com/rezo552/unraid-ltfs/main/unraid-ltfs.plg
# an older LTFS package than the one seen is not judged
record unraid-ltfs-2024.01.29 /boot/config/plugins/unraid-ltfs/unraid-ltfs-2024.01.29.txz usr/bin/ltfs6
PV=2022.08.25 plg networkstats https://raw.githubusercontent.com/dorgan/Unraid-networkstats/master/networkstats.plg
: | w /boot/config/plugins/networkstats/vnstat-2.6-x86_64-1_slonly.txz
record vnstat-2.6-x86_64-1_slonly /boot/config/plugins/networkstats/vnstat-2.6-x86_64-1_slonly.txz usr/sbin/vnstatd
PV=2024.11.01 plg snmp https://raw.githubusercontent.com/kubedzero/unraid-snmp/main/snmp.plg
: | w /boot/config/plugins/snmp/net-snmp-5.9.4-x86_64-5.txz
# its own older copy in its own folder is no second plugin
: | w /boot/config/plugins/snmp/net-snmp-5.9.3-x86_64-1.txz
record net-snmp-5.9.4-x86_64-5 /boot/config/plugins/snmp/net-snmp-5.9.4-x86_64-5.txz usr/lib64/libnetsnmp.so.40 usr/lib64/perl5/vendor_perl/auto/NetSNMP/OID/OID.so
printf '\177ELF\0\0Perl_xs_handshake\0v5.44.0\0OID.c\0' | w /usr/lib64/perl5/vendor_perl/auto/NetSNMP/OID/OID.so
PV=2025.09.06 plg cache-mover https://raw.githubusercontent.com/alturismo/unraid-cache-mover/master/cache-mover.plg
record python3-3.12.8-x86_64-1 /boot/config/plugins/cache-mover/python3-3.12.8-x86_64-1.txz usr/bin/python3.12 usr/bin/pip3
echo '( cd usr/bin ; ln -sf python3.12 python3 )' | w /var/lib/pkgtools/scripts/python3-3.12.8-x86_64-1
echo bin | w /usr/bin/python3.12; ln -sf python3.12 "$R/usr/bin/python3"
# pip3 of the same package, started with its python3 (#!/usr/bin/python3) and pip through env: the same python3
printf '#!/usr/bin/python3\nimport pip\n' | w /usr/bin/pip3; printf '#!/usr/bin/env python3\nimport pip\n' | w /usr/bin/pip

# ---- fcphas: the clash set with a Fix Common Problems whose scan list runs every check: pointers only
clash "$OUT/fcphas"; R=$OUT/fcphas
plg fix.common.problems https://raw.githubusercontent.com/unraid/fix.common.problems/master/plugins/fix.common.problems.plg
FCPF="systemDirectoryOwnership unraidFileFromPlugin pluginNeedsMissingFile pluginInstallFailedAtBoot pipPython3Mismatch perlModulesForOtherPerl blacklistedPluginsInstalled pluginNotCompatible extraPackages sharedCommandProvidedByPlugin caRequirementMissing"
{ echo '<?php'; for f in $FCPF; do echo "function $f() {"; echo "}"; done; } | w /usr/local/emhttp/plugins/fix.common.problems/include/tests.php
{ echo '<?php'; echo '$autoTests = array('; for f in $FCPF; do echo "	\"$f\","; done; echo ');'; } | w /usr/local/emhttp/plugins/fix.common.problems/scripts/scan.php
# ---- fcplacks: the same with a Fix Common Problems that defines the checks but runs none of them (commented out,
#      as FCP main keeps extraPackages, scan.php:162) and lacks pipPython3Mismatch: every finding is Chronostasis' own
clash "$OUT/fcplacks"; R=$OUT/fcplacks
plg fix.common.problems https://raw.githubusercontent.com/unraid/fix.common.problems/master/plugins/fix.common.problems.plg
{ echo '<?php'; for f in systemDirectoryOwnership unraidFileFromPlugin perlModulesForOtherPerl pluginInstallFailedAtBoot; do echo "function $f() {"; echo "}"; done; } | w /usr/local/emhttp/plugins/fix.common.problems/include/tests.php
{ echo '<?php'; echo '$autoTests = array('; for f in systemDirectoryOwnership unraidFileFromPlugin perlModulesForOtherPerl pluginInstallFailedAtBoot; do echo "//	\"$f\","; done; echo ');'; } | w /usr/local/emhttp/plugins/fix.common.problems/scripts/scan.php

# every file of the sets is two days old, as on a server that booted then; only the flash writer is recent
for x in clean toolkit missing busy livecases clash removed noclash fcphas fcplacks ${TIMETABLE:+timetable}; do find "$OUT/$x" -exec touch -h -d '2 days ago' {} +; done
touch -d '4 minutes ago' "$OUT/busy/boot/config/plugins/disk.talkers/history.sqlite3"
touch -d '1 minute ago' "$OUT"/missing/boot/config/plugins/example.fresh/*
touch -d '3 minutes ago' "$OUT/missing/boot/config/disk.cfg" "$OUT/missing/boot/config/ident.cfg" "$OUT/missing/boot/config/pools/cache.cfg" "$OUT/missing/boot/config/plugins/unraid-chronostasis.plg"
R=$OUT/livecases
# 23. the date sign: a stock file newer than the files beside it is not changed by that alone
#     (example.newer, invented); with a backup copy as well (mdcmd) the date is shown as a supporting fact
touch "$R/usr/local/sbin/sdspin" "$R/usr/local/sbin/mdcmd"
echo n | w /boot/config/plugins/dynamix/notifications/unread/Unraid_Status_1.notify
echo '{}' | w /boot/config/plugins/unraid-chronostasis/upgrades.json
echo "sets in $OUT: clean toolkit missing busy"
