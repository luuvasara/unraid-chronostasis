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
  $mk('flash', 'notice', 'flash-example.private-plugin', 'example.private-plugin wrote to the flash drive in the last hour', ['/boot/config/plugins/example.private-plugin/data.db, 3 min ago'], 'flash-writer'),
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
$base = ['schema' => 1, 'time' => '2026-12-07T10:15:00+02:00', 'unraid' => '7.4.1', 'plugins' => count($list), 'kbUpdated' => $kb['updated'], 'kbDue' => []];
$w = fn($name, $r) => file_put_contents("$out/$name.json", json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
@mkdir($out, 0777, true);
$w('report', $base + ['findings' => $f, 'list' => $list, 'notes' => [
  'flash: 12 file(s) written in the last day by Unraid itself (its own settings folders), not counted',
  'Schedules: install Timetable for overlap warnings that know how long jobs run.']]);
$w('clear', ['plugins' => 3] + $base + ['findings' => [], 'list' => array_slice($list, 4, 3), 'notes' => []]);
$w('oldkb', ['kbUpdated' => '2026-11-01', 'kbDue' => ['unwake-cachedirs']] + $base + ['findings' => [$f[1]], 'list' => $list, 'notes' => []]);
echo "wrote report.json (" . count($f) . " findings), clear.json, oldkb.json to $out\n";
