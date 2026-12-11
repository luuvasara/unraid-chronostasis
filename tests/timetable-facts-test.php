<?php
/* timetable-facts-test.php - the "schedule overlaps (from Timetable)" and "wrote to the flash drive" findings, on
 * example data shaped like a server seen in the plugin truth audit of 2026-12-11: a report made with an older Timetable
 * that still listed scrubs and balances of pools that are gone, its "array does not start by itself" advice counted as
 * an overlap, and times written at the check ("next Thu", "54 min ago") that were wrong 41 h later.
 * A stand-in for Timetable (its TtCollect and TtAnalyse) gives the jobs and warnings as that version did.
 * Run: php tests/timetable-facts-test.php (exit 0 = all passed). Nothing here touches a server. */
date_default_timezone_set('Europe/Helsinki');
$HERE = dirname(__DIR__);
$P = "$HERE/src/usr/local/emhttp/plugins/unraid-chronostasis";
require_once "$P/include/conflicts.php";
require_once "$P/include/plugins.php";
$fail = 0; $n = 0;
function t(bool $c, string $what, $got = null): void
{
  global $fail, $n; $n++;
  if ($c) return;
  $fail++;
  echo "FAIL $what" . ($got === null ? '' : ' -> ' . json_encode($got, JSON_UNESCAPED_SLASHES)) . "\n";
}
$now = strtotime('2026-12-10 01:16');   // when the check ran, a Thursday
$later = $now + 41 * 3600;             // when the page was looked at
$R = "$HERE/tests/.work/timetable-facts"; exec('rm -rf ' . escapeshellarg($R)); @mkdir($R, 0755, true);
$put = function (string $f, string $text, ?int $mtime = null) use ($R) {
  @mkdir(dirname("$R$f"), 0755, true); file_put_contents("$R$f", $text);
  if ($mtime !== null) touch("$R$f", $mtime);
};
// the server: pools "fast" (btrfs) and "ssd-appdata" (zfs now); ssd120a and ssd120b are gone; disk2 and disk3 are xfs
$put('/var/local/emhttp/disks.ini', "[\"disk2\"]\nname=\"disk2\"\nstatus=\"DISK_OK\"\nfsType=\"xfs\"\n[\"disk3\"]\nname=\"disk3\"\nstatus=\"DISK_OK\"\nfsType=\"luks:xfs\"\n"
  . "[\"fast\"]\nname=\"fast\"\nstatus=\"DISK_OK\"\nfsType=\"luks:btrfs\"\n[\"ssd-appdata\"]\nname=\"ssd-appdata\"\nstatus=\"DISK_OK\"\nfsType=\"zfs\"\n");
$put('/boot/config/pools/fast.cfg', "diskFsType=\"btrfs\"\n");
$put('/boot/config/pools/ssd-appdata.cfg', "diskFsType=\"zfs\"\n");
$put('/var/log/plugins/unraid-timetable.plg', "<?xml version='1.0' standalone='yes'?>\n<!DOCTYPE PLUGIN [\n<!ENTITY name \"unraid-timetable\">\n<!ENTITY version \"2026.12.10a\">\n]>\n<PLUGIN name=\"&name;\" version=\"&version;\">\n</PLUGIN>\n");
// flash writes: a database 54 min before the check, three scripts 29 min before
$put('/boot/config/plugins/disk.talkers/history.sqlite3', 'x', $now - 54 * 60);
foreach (['swapctl.sh', 'sampler.sh', 'utils.sh'] as $f) $put("/boot/config/plugins/swap-manager/2026.12.05/$f", 'x', $now - 29 * 60);
// the stand-in for Timetable 2026.12.10a: its jobs and warnings for that week
$thu = strtotime('2026-12-10 00:30'); $thu2 = strtotime('2026-12-10 04:30'); $thu3 = strtotime('2026-12-10 14:00'); $fri = strtotime('2026-12-11 22:00');
$jobs = [
  ['id' => 'cum', 'title' => 'Parity check, cumulative part', 'category' => 'parity'],
  ['id' => 'chk', 'title' => 'Parity check', 'category' => 'parity'],
  ['id' => 'mover', 'title' => 'Mover (Mover Tuning)', 'category' => 'mover'],
  ['id' => 'ab', 'title' => 'Appdata backup', 'category' => 'backup'],
  ['id' => 'bal2', 'title' => 'Balance, array disk disk2 (btrfs)', 'category' => 'pool', 'pool' => 'disk2', 'command' => '/usr/local/emhttp/plugins/dynamix/scripts/btrfs_balance start /mnt/disk2 -dusage=75'],
  ['id' => 'bal3', 'title' => 'Balance, array disk disk3 (btrfs)', 'category' => 'pool', 'pool' => 'disk3', 'command' => '/usr/local/emhttp/plugins/dynamix/scripts/btrfs_balance start /mnt/disk3 -dusage=75'],
  ['id' => 'balapp', 'title' => 'Balance, pool ssd-appdata (btrfs)', 'category' => 'pool', 'pool' => 'ssd-appdata', 'command' => '/usr/local/emhttp/plugins/dynamix/scripts/btrfs_balance start /mnt/ssd-appdata'],
  ['id' => 'bala', 'title' => 'Balance, pool ssd120a (btrfs)', 'category' => 'pool', 'pool' => 'ssd120a', 'command' => '/usr/local/emhttp/plugins/dynamix/scripts/btrfs_balance start /mnt/ssd120a'],
  ['id' => 'scra', 'title' => 'Scrub, pool ssd120a (btrfs)', 'category' => 'pool', 'pool' => 'ssd120a', 'command' => '/usr/local/emhttp/plugins/dynamix/scripts/btrfs_scrub start /mnt/ssd120a'],
  ['id' => 'scrb', 'title' => 'Scrub, pool ssd120b (btrfs)', 'category' => 'pool', 'pool' => 'ssd120b', 'command' => '/usr/local/emhttp/plugins/dynamix/scripts/btrfs_scrub start /mnt/ssd120b'],
  ['id' => 'scrf', 'title' => 'Scrub, pool fast (btrfs)', 'category' => 'pool', 'pool' => 'fast', 'command' => '/usr/local/emhttp/plugins/dynamix/scripts/btrfs_scrub start /mnt/fast'],
];
$warn = [
  ['rule' => 'mover-parity', 'jobs' => ['cum', 'mover'], 'window' => [$thu, $thu + 2820], 'count' => 120, 'title' => 'Parity check, cumulative part and Mover (Mover Tuning) run at the same time'],
  ['rule' => 'array-manual', 'jobs' => ['bal2', 'bal3', 'balapp', 'bala'], 'window' => null, 'count' => 16, 'sev' => 'warning', 'title' => 'The array does not start by itself after a reboot'],
  ['rule' => 'mover-blocked-by-check', 'jobs' => ['mover', 'chk'], 'window' => null, 'count' => 1, 'title' => 'The mover waits while a parity check runs'],
  ['rule' => 'duplicate', 'jobs' => ['ab', 'mover'], 'window' => null, 'count' => 2, 'title' => 'Two lines run the same job'],
  ['rule' => 'backup-mover', 'jobs' => ['ab', 'mover'], 'window' => [$thu2, $thu2 + 1020], 'count' => 7, 'title' => 'Appdata backup stops containers while Mover (Mover Tuning) runs'],
  ['rule' => 'backup-parity', 'jobs' => ['cum', 'ab'], 'window' => [$thu2, $thu2 + 3600], 'count' => 7, 'title' => 'Appdata backup stops containers during Parity check, cumulative part'],
  ['rule' => 'pool-mover', 'jobs' => ['mover', 'scra'], 'window' => [$thu3, $thu3 + 1020], 'count' => 3, 'title' => 'Mover (Mover Tuning) overlaps Scrub, pool ssd120a (btrfs)'],
  ['rule' => 'pool-mover', 'jobs' => ['mover', 'scrb'], 'window' => [$fri, $fri + 1020], 'count' => 3, 'title' => 'Mover (Mover Tuning) overlaps Scrub, pool ssd120b (btrfs)'],
  ['rule' => 'pool-mover', 'jobs' => ['mover', 'scrf'], 'window' => [$fri, $fri + 1020], 'count' => 2, 'title' => 'Mover (Mover Tuning) overlaps Scrub, pool fast (btrfs)'],
];
$put('/usr/local/emhttp/plugins/unraid-timetable/include/Collect.php', '<?php
class TtCollect { public function __construct(string $r, int $n) {} public function collect(): array { return ["jobs" => ' . var_export($jobs, true) . ', "context" => []]; } }
class TtAnalyse { public static function prepare(array &$j): void {} public static function warnings(array $j, int $n, int $d, array $c): array { return ' . var_export($warn, true) . '; } }
');

$scan = new CcScan($R, null, $now);
$r = $scan->run(['cron', 'flashWriters']);
$by = array_column($r['findings'], null, 'key');
$tt = $by['cron-timetable'] ?? null;
t($tt !== null, 'the Timetable finding is there', array_keys($by));
$facts = $tt['facts'] ?? [];
$all = implode("\n", $facts);
t(!str_contains($all, 'array does not start'), 'the "array does not start by itself" advice is not an overlap', $facts);
t(!str_contains($all, 'waits while a parity check') && !str_contains($all, 'same job'), 'other advice that names two jobs is not an overlap either (mover-blocked-by-check, duplicate)', $facts);
t(!str_contains($all, 'ssd120a') && !str_contains($all, 'ssd120b'), 'no overlap with a scrub of a pool that is gone', $facts);
t(str_contains($all, 'Scrub, pool fast (btrfs)'), 'a scrub of a pool that is there stays (luks:btrfs is btrfs)', $facts);
t(($tt['title'] ?? '') === '4 schedule overlaps in the 7 days after the check (from Timetable)', 'the count is of the overlaps that are left, of the week after the check', $tt['title'] ?? null);
t(($facts[0] ?? '') === 'from Timetable 2026.12.10a, for the 7 days after the check of {{at:' . $now . '}}', 'the first fact names the Timetable version and when it was asked', $facts[0] ?? null);
t(!preg_match('/\b(Mon|Tue|Wed|Thu|Fri|Sat|Sun) \d\d:\d\d/', $all) && str_contains($all, 'first {{at:' . $thu2 . '}}'), 'no weekday written at check time; the time is stored for the page', $facts);
t((bool)array_filter($r['notes'], fn($x) => str_contains($x, '6 scrub or balance job(s) of a pool or array disk that is gone')), 'a note counts the scrubs and balances left out (4 gone, ssd-appdata and the xfs disks have another file system)', $r['notes']);
$fl = $by['flash-disk.talkers'] ?? null;
t($fl !== null && ($fl['title'] ?? '') === 'disk.talkers wrote to the flash drive in the hour before the check', 'flash writes: the title says the hour before the check, not "the last hour"', $fl['title'] ?? null);
t(($fl['facts'][0] ?? '') === '/boot/config/plugins/disk.talkers/history.sqlite3, written {{at:' . ($now - 54 * 60) . '}}', 'flash writes: the time of the write is stored, not "54 min ago"', $fl['facts'] ?? null);
t(($r['schema'] ?? 0) === 2, 'the report says its times are stored (schema 2)', $r['schema'] ?? null);

// the page: times written out when it is shown
$h1 = cc_render($r, ['running' => false, 'error' => ''], '', $now + 60);
$h2 = cc_render($r, ['running' => false, 'error' => ''], '', $later);
t(str_contains($h1, 'history.sqlite3, written Thu 2026-12-10 00:22 (55 min ago)'), 'right after the check: the write was 55 min ago');
t(str_contains($h2, 'history.sqlite3, written Thu 2026-12-10 00:22 (42 h ago)'), '41 h later: the same write is 42 h ago, not still "54 min ago"');
t(str_contains($h1, 'first Thu 2026-12-10 04:30 (in 3 h)') && str_contains($h2, 'first Thu 2026-12-10 04:30 (38 h ago)'), 'the first overlap has its date, and it is in the past 41 h later');
t(str_contains($h2, 'from Timetable 2026.12.10a, for the 7 days after the check of Thu 2026-12-10 01:16 (41 h ago)'), 'the Timetable fact says how old it is');
t(str_contains($h2, 'Checked 2026-12-10 01:16 (41 h ago)') && str_contains($h2, 'This report is 41 h old.'), 'the page says how old the report is, and that it is old after a day');
t(!str_contains($h1, 'This report is') && str_contains($h1, 'Checked 2026-12-10 01:16 (1 min ago)'), 'a fresh report gets no old-report note');
t(!str_contains($h1, '{{at:') && !str_contains($h2, '{{at:'), 'no stored time is shown as code');
$old = $r; $old['schema'] = 1; $old['findings'] = [['class' => 'flash', 'severity' => 'notice', 'key' => 'flash-x', 'title' => 'x wrote to the flash drive in the last hour', 'facts' => ['/boot/config/plugins/x/a.db, 54 min ago']]];
t(str_contains(cc_render($old, ['running' => false, 'error' => ''], '', $now + 60), 'made by an earlier version of Chronostasis'), 'a report from an earlier version says its times are as they were at the check');
// a report stamped later than now (clock set back) shows no age, rather than "0 min ago"
t(cs_age(date('c', $now + 3600), $now) === '' && cs_age(date('c', $now - 1800), $now) === '30 min', 'a report from the future has no age; one from 30 min ago says 30 min', [cs_age(date('c', $now + 3600), $now), cs_age(date('c', $now - 1800), $now)]);
// the text output of the check script
$out = shell_exec('php -d date.timezone=Europe/Helsinki ' . escapeshellarg("$P/scripts/conflicts.php") . ' --root ' . escapeshellarg($R) . " --now $now --only cron,flashWriters 2>&1");
t(is_string($out) && str_contains($out, 'first Thu 2026-12-10 04:30 (') && !str_contains($out, '{{at:'), 'the script\'s text output writes the times out too', $out);

echo $fail ? "FAILED $fail of $n timetable-facts checks\n" : "ok   timetable-facts: $n checks (overlaps only, gone pools left out, times written out when shown, report age)\n";
exit($fail ? 1 : 0);
