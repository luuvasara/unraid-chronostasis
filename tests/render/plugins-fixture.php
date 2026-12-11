<?php
/* plugins-fixture.php KB.json OUT_DIR - example reports for the Plugins tab harness (render-test.sh, plugins-shots.sh).
 * Example data: findings shaped like the detectors' output, with the knowledge-base text (why, example, what to do,
 * undo, sources) taken from KB.json the way CcScan::add() does, so the pages show the shipped wording. Names starting
 * with "example." are invented. One finding carries hostile strings that must stay text.
 * Writes OUT_DIR/{report,clear,oldkb}.json. */
[$_, $kbFile, $out] = $argv + [null, null, null];
$kb = json_decode((string)file_get_contents($kbFile), true);
if (!is_array($kb) || !$out) { fwrite(STDERR, "usage: php plugins-fixture.php KB.json OUT_DIR\n"); exit(2); }
$byId = array_column($kb['entries'], null, 'id');
$mk = function (string $class, string $sev, string $key, string $title, array $facts, ?string $kbId) use ($kb, $byId) {
  $k = $kbId ? ($byId[$kbId] ?? null) : ($kb['classes'][$class] ?? []);
  if ($k === null) { fwrite(STDERR, "no knowledge base entry $kbId\n"); exit(1); }
  return ['class' => $class, 'severity' => $sev, 'key' => $key, 'title' => $title, 'facts' => $facts, 'kb' => $kbId,
    'why' => $k['why'] ?? '', 'example' => $k['example'] ?? '', 'resolution' => $k['resolution'] ?? [], 'undo' => $k['undo'] ?? '',
    'sources' => $k['sources'] ?? [], 'fcp' => $k['fcp'] ?? ''];
};
$f = [
  $mk('feed', 'error', 'example.oldtool-blacklist', 'example.oldtool is blacklisted in Community Applications', ['feed entry: Old Tool by example (https://raw.githubusercontent.com/example/oldtool/main/example.oldtool.plg)'], 'ca-blacklist'),
  $mk('overlap', 'warning', 'unwake-cachedirs', 'Unwake and Dynamix Cache Directories are both installed', ['unwake is installed (/var/log/plugins/unwake.plg)', 'dynamix.cache.dirs is installed (/var/log/plugins/dynamix.cache.dirs.plg)', 'cache_dirs is running (/proc/2211/comm)'], 'unwake-cachedirs'),
  $mk('runtime', 'warning', 'python3-missing', 'python3 is missing, and 2 installed plugins use it', ['no python3 in /usr/local/sbin, /usr/local/bin, /usr/sbin, /sbin, /usr/bin, /bin', 'used by disk.talkers', 'used by docker.page.speedup'], 'runtime-missing'),
  $mk('feed', 'notice', 'disk.talkers-requires-deprecated', 'Disk Talkers asks for Python 3 for UNRAID, which is deprecated', ['feed entry: Disk Talkers (https://raw.githubusercontent.com/silkyclouds/unraid-disk-talkers/main/disk.talkers.plg)', 'requires: Python 3 for UNRAID (6.11+)'], 'ca-requires-deprecated'),
  $mk('patch', 'notice', 'patch-/usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php', "docker.page.speedup changes Unraid's DockerClient.php", ['file: /usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php', 'docker.page.speedup: /var/log/plugins/docker.page.speedup.plg:164 (patches)', 'changed now: backup copy /usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php.dpspeedup.orig'], null),
  $mk('flash', 'notice', 'flash-example.private-plugin', 'example.private-plugin wrote to the flash drive in the hour before the check', ['/boot/config/plugins/example.private-plugin/data.db, written {{at:1796631120}}'], 'flash-writer'),
  $mk('leftover', 'info', 'err-example.private-plugin.plg', 'example.private-plugin.plg is in plugins-error: Unraid did not install it at boot', ['/boot/config/plugins-error/example.private-plugin.plg'], 'plugins-error'),
  $mk('smart', 'info', 'smart-several', '2 installed plugins can ask drives for SMART data or power state, besides Unraid itself: fix.common.problems, unassigned.devices', ['fix.common.problems: 2 call(s) of smartctl/hdparm in its code', 'unassigned.devices: 2 call(s) of smartctl/hdparm in its code'], null),
  $mk('feed', 'info', 'example.evil-cacomment', 'Community Applications has a note on <img src=x onerror="document.documentElement.dataset.pwned=1">EVILTITLE', ['CA comment: <script>document.documentElement.dataset.pwned=1</script>EVILFACT', 'project javascript:document.documentElement.dataset.pwned=1'], 'ca-comment'),
];
$f[count($f) - 1]['sources'][] = ['ref' => 'javascript:document.documentElement.dataset.pwned=1 EVILREF', 'date' => '2026-12-07', 'quote' => '"><svg onload="document.documentElement.dataset.pwned=1">EVILQUOTE'];
$pub = array_flip(array_merge($kb['official_plugins'] ?? [], ['unwake', 'dynamix.cache.dirs', 'disk.talkers', 'docker.page.speedup', 'example.oldtool', 'example.evil']));
require dirname(__DIR__, 2) . '/src/usr/local/emhttp/plugins/unraid-chronostasis/include/conflicts.php';
foreach ($f as &$x) $x['shareKey'] = CcScan::shareKey($x['key'], $pub);
unset($x);
$list = [];
foreach (['unwake' => '2026.11.30', 'dynamix.cache.dirs' => '2026.10.01', 'disk.talkers' => '2026.12.01', 'docker.page.speedup' => '2026.11.02',
          'fix.common.problems' => '2026.11.20', 'unassigned.devices' => '2026.11.25', 'example.oldtool' => '2020.01.01',
          'example.evil' => '1.0', 'example.private-plugin' => '2026.12.01'] as $n => $v)
  $list[] = ['name' => $n, 'version' => $v, 'public' => isset($pub[$n])];
// times in facts are {{at:unix time}}, written out as of CS_NOW (plugins-test.sh: 2026-12-07 10:45, 30 min after the check)
$base = ['schema' => 2, 'time' => '2026-12-07T10:15:00+02:00', 'unraid' => '7.4.1', 'plugins' => count($list), 'kbUpdated' => $kb['updated'], 'kbDue' => []];
$w = fn($name, $r) => file_put_contents("$out/$name.json", json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
@mkdir($out, 0777, true);
$w('report', $base + ['findings' => $f, 'list' => $list, 'notes' => [
  'flash: 12 file(s) written in the last day by Unraid itself (its own settings folders), not counted',
  'Schedules: install Timetable for overlap warnings that know how long jobs run.']]);
$w('clear', ['plugins' => 3] + $base + ['findings' => [], 'list' => array_slice($list, 4, 3), 'notes' => []]);
// a report from the version before 2026.12.11c (times written at the check), looked at 41 h later
$w('stale', ['schema' => 1, 'time' => '2026-12-05T17:45:00+02:00'] + $base + ['findings' => [
  $mk('cron', 'notice', 'cron-timetable', '3 schedule overlaps in the next 7 days (from Timetable)', ['The array does not start by itself after a reboot [Balance, pool example-gone (btrfs)], 16 times', 'Appdata backup stops containers while Mover runs [Appdata backup + Mover], 7 times, next Thu 04:30'], 'cron-overlap'),
  array_replace($f[5], ['title' => 'example.private-plugin wrote to the flash drive in the last hour', 'facts' => ['/boot/config/plugins/example.private-plugin/data.db, 3 min ago']])], 'list' => $list, 'notes' => []]);
// the same check made by 2026.12.11c: times stored, written out when the page is shown, overlaps only
$at = fn(string $t) => '{{at:' . strtotime($t) . '}}';
$w('tt', ['time' => '2026-12-05T17:45:00+02:00'] + $base + ['findings' => [
  $mk('cron', 'notice', 'cron-timetable', '2 schedule overlaps in the 7 days after the check (from Timetable)', ['from Timetable 2026.12.11d, for the 7 days after the check of ' . $at('2026-12-05T17:45:00+02:00'), 'Appdata backup stops containers while Mover runs [Appdata backup + Mover], 7 times, first ' . $at('2026-12-06T04:30:00+02:00'), 'Mover overlaps Scrub, pool example-fast (btrfs) [Mover + Scrub, pool example-fast (btrfs)], 2 times, first ' . $at('2026-12-08T22:00:00+02:00')], 'cron-overlap'),
  array_replace($f[5], ['facts' => ['/boot/config/plugins/example.private-plugin/data.db, written ' . $at('2026-12-05T17:42:00+02:00')]])], 'list' => $list, 'notes' => ['Schedules: 2 scrub or balance job(s) of a pool or array disk that is gone, or that has another file system now, left out of the overlaps']]);
$w('oldkb', ['kbUpdated' => '2026-11-01', 'kbDue' => ['unwake-cachedirs']] + $base + ['findings' => [$f[1]], 'list' => $list, 'notes' => []]);
// 2026.12.07b: the F38-F41 and F47 detections, shaped as the clash set of tests/conflicts gives them, and two checks
// Fix Common Problems runs itself (pointers instead of findings)
$c = [
  $mk('sysdir', 'warning', 'sysdir-owner-mode', '3 system folders are not root-only', ['/: mode 775 (writable by group)', '/usr: mode 775 (writable by group)', '/usr/local: owned by uid 1000', 'installed package unraid-ltfs-2025.01.22 (directory entries ./, usr/ and usr/local/ with mode 775; seen in 2025.01.22), from the plugin unraid-ltfs', 'Fix Common Problems 2026.10.12 does not check this yet (no systemDirectoryOwnership in its scan list)'], 'sysdir-owner-mode'),
  $mk('runtime', 'warning', 'python3-split', 'pip3 and pip install modules for another python3 than the one that runs', ['python3 is /usr/bin/python3 (/usr/bin/python3.12), from the plugin cache-mover (package python3-3.12.8-x86_64-1)', 'pip3 is /usr/bin/pip3, from the plugin python.toolkit (package wrapper of instance 2fd58dea), and runs Python Toolkit instance 2fd58dea, not /usr/bin/python3.12', 'pip is /usr/bin/pip, from the plugin python.toolkit (package wrapper of instance 2fd58dea), and runs Python Toolkit instance 2fd58dea, not /usr/bin/python3.12'], 'runtime-split'),
  $mk('runtime', 'warning', 'perlxs-net-snmp-5.9.4-x86_64-5', "2 perl modules of a plugin's package do not load with this server's perl 5.44.0", ['package net-snmp-5.9.4-x86_64-5, from the plugin snmp', 'NetSNMP/OID/OID.so (built for perl 5.40)', 'SNMP/SNMP.so (built for perl 5.40)', 'installed perl: 5.44.0 (its package record)'], 'perl-xs-mismatch'),
  $mk('overlap', 'warning', 'networkstats-dvm', 'Network Stats and Data Volume Monitor are both installed', ['networkstats is installed (/var/log/plugins/networkstats.plg)', 'dvm is installed (/var/log/plugins/dvm.plg)'], 'networkstats-dvm'),
  $mk('files', 'notice', 'unraidfile-unraid-ltfs-2025.01.22', "A plugin's package replaces 3 of Unraid's own files", ['package unraid-ltfs-2025.01.22, from the plugin unraid-ltfs', '/usr/lib64/libicuuc.so (a link to Unraid\'s ICU library), now a link to libicuuc.so.72.1', 'no Unraid package record lists these files, so removing the package deletes them until the next reboot', 'unraid-ltfs: seen in 2025.01.22; not yet checked in 2026.01.01, so it may be fixed'], 'unraid-file-in-plugin') + ['unverified' => true],
  $mk('files', 'notice', 'sharedpkg-net-snmp', 'net-snmp comes from snmp; nut3 also brings it', ['net-snmp in use: net-snmp-5.9.4-x86_64-5, installed from snmp\'s folder (/boot/config/plugins/snmp/net-snmp-5.9.4-x86_64-5.txz)', 'nut3 brings its own copy: /boot/config/plugins/nut3/net-snmp-5.9.4-x86_64-1.txz', 'removing snmp removes net-snmp-5.9.4-x86_64-5; nut3 then lacks it until the next reboot'], 'shared-package'),
  $mk('sysdir', 'notice', 'rootpkg-networkstats-2022.08.25-x86_64-1', 'The package of networkstats sets the owner of /, /usr and /usr/local to uid 1000 when it is installed', ['package networkstats-2022.08.25-x86_64-1: entries owned by uid 1000, ./ and usr/ included (seen in 2022.08.25-1)', 'the folders are as Unraid sets them now (root, 755): an install, update or reinstall of the plugin while the server runs changes them again; a reboot puts them back'], 'networkstats-package-owner'),
];
foreach ($c as &$x) $x['shareKey'] = CcScan::shareKey($x['key'], $pub);
unset($x);
$w('clash', $base + ['unraid' => '7.4.0', 'findings' => $c, 'list' => $list, 'notes' => [], 'fcpPointers' => [
  ['check' => 'blacklistedPluginsInstalled', 'fcp' => '2026.10.12', 'titles' => ['example.oldtool is blacklisted in Community Applications'], 'covers' => []],
  ['check' => 'pluginNotCompatible', 'fcp' => '2026.10.12', 'titles' => ['example.oldtool is marked for Unraid 6.12.99 or older; this server runs 7.4.0'], 'covers' => []]]]);
echo "wrote report.json (" . count($f) . " findings), clear.json, stale.json, tt.json, oldkb.json, clash.json to $out\n";
