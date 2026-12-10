<?php
/* Offline tests for the whole-repository review round of 2026-12: the page's single state read, the focus ring, the registry
 * budget, the liveness of the template check, the stamp taken before the read, the generation tie of the two data files. */
$H = dirname(__DIR__); $P = "$H/src/usr/local/emhttp/plugins/unraid-chronostasis";
$W = "$H/tests/.work/review"; exec('rm -rf ' . escapeshellarg($W)); mkdir("$W/run", 0777, true); mkdir("$W/cache", 0777, true);
foreach (['CS_RUN' => "$W/run", 'CS_CACHE' => "$W/cache", 'CS_DOCKERCFG' => "$W/none.json"] as $k => $v) putenv("$k=$v");
require "$P/include/lib.php"; require "$P/include/detect.php"; require "$P/include/registry.php";
$fail = 0; $n = 0;
function t(bool $c, string $m): void { global $fail, $n; $n++; if ($c) echo "ok   $m\n"; else { echo "FAIL $m\n"; $fail = 1; } }

/* 4: the Plugins page reads the state once, and before the report */
$page = (string)file_get_contents("$P/ChronostasisPlugins.page");
t(substr_count($page, 'cc_state()') === 1, 'the Plugins page reads the scan state once (a second read can disagree with the first)');
t(strpos($page, 'cc_state()') < strpos($page, 'cc_report()'), 'the state is read before the report');

/* 5: no focus ring in the warning orange (2.16:1 on white, under 3:1) */
$css = (string)file_get_contents("$P/assets/chronostasis.css");
preg_match_all('/[^{}]*:focus-visible[^{}]*\{([^}]*)\}/', $css, $m);
$bad = array_filter($m[1], fn($b) => preg_match('/outline[^;]*--cs-warn/', $b));
$rings = array_filter($m[1], fn($b) => strpos($b, 'outline:') !== false);
t(count($rings) >= 3 && !$bad, 'no focus ring uses the warning colour (' . count($rings) . ' rings)');
t(preg_match('/--cs-focus:\s*var\(--text-color,\s*currentColor\)/', $css) === 1, 'the ring colour is the theme text colour, with currentColor in a theme without variables');

/* 6: the registry check has a total budget; images not reached are unknown and not stored */
$calls = 0; $slow = function (string $url, array $h) use (&$calls) { $calls++; usleep(150000); return [200, [], '']; };
$imgs = []; for ($i = 0; $i < 20; $i++) $imgs[] = "ghcr.io/own/app$i:1";
$t0 = microtime(true); $out = cs_image_states($imgs, $slow, 1000, 0.5); $dt = microtime(true) - $t0;
t($dt < 1.2 && $calls < 20 && $calls >= 1, sprintf('20 slow images, budget 0.5 s: %d asked, done in %.1f s', $calls, $dt));
t(count($out) === 20 && count(array_filter($out, fn($s) => $s === 'ok')) === $calls && count(array_filter($out, fn($s) => $s === 'unknown')) === 20 - $calls, 'the images not reached are unknown');
$store = cs_read_json("$W/cache/registry-state.json");
t(count($store) === $calls, 'only the images that were asked are stored (the rest is asked at the next check)');

/* 7: the state of the template check comes from the lock, and a killed check is told */
$lock = "$W/run/check.lock";
t(cs_check_status(['running' => true, 'pid' => 4242, 'step' => 'x'])['error'] === 'The last check stopped without finishing.' && !cs_check_status(['running' => true, 'step' => 'x'])['running'], 'running in the state file, nothing holds the lock: stopped, with an error');
t(cs_check_status(['running' => false, 'step' => '', 'error' => ''])['error'] === '', 'control: a finished check has no error');
t(cs_check_status(['running' => false, 'error' => 'No feed'])['error'] === 'No feed', 'control: its own error text is kept');
$fh = fopen($lock, 'c'); flock($fh, LOCK_EX);
$s = cs_check_status(['running' => true, 'pid' => 1, 'step' => 'Comparing']);
t($s['running'] && $s['step'] === 'Comparing' && $s['error'] === '', 'a held lock is a running check, whatever the pid says');
flock($fh, LOCK_UN); fclose($fh);
t(!cs_check_status(['running' => true, 'pid' => getmypid()])['running'], 'a live unrelated pid in the state file does not make it running');

/* 8: the stamp is taken before the template is read: a change during the read must not give the new stamp to old fields */
class RaceFs {
  public $context; private $buf = ''; private $pos = 0; private static $f;
  static function real(string $u): string { return substr($u, strlen('race://')); }
  static function arm(string $real): void { self::$f = $real; }
  function stream_open($u, $mode, $o, &$op) { $r = self::real($u); $this->buf = (string)file_get_contents($r);
    if (self::$f === $r) { file_put_contents($r, "\n<!-- edited while read -->", FILE_APPEND); touch($r, time() + 50); clearstatcache(); } return true; }
  function stream_read($n) { $c = substr($this->buf, $this->pos, $n); $this->pos += strlen($c); return $c; }
  function stream_eof() { return $this->pos >= strlen($this->buf); }
  function stream_stat() { return false; }
  function url_stat($u, $fl) { $r = self::real($u); clearstatcache(true, $r); return @stat($r); }
}
stream_wrapper_register('race', 'RaceFs');
$tf = "$W/my-race.xml"; $fx = glob("$H/tests/fixtures/templates/my-*.xml")[0]; copy($fx, $tf); touch($tf, time() - 100); clearstatcache();
$before = cs_stamp($tf);
$ctl = cs_read_template("race://$tf");
t($ctl !== null && $ctl['stamp'] === $before, 'control: nothing changes during the read, the stamp is the file\'s');
RaceFs::arm($tf);
$racy = cs_read_template("race://$tf");
t($racy !== null && $racy['stamp'] === $before && cs_stamp($tf) !== $before, 'the file changes during the read: the stamp is the old one, so the plan says "Old settings changed"');

/* 9: report.json and templates.json belong to one run */
$gen = 'g1';
cs_write_json("$W/cache/templates.json", ['generation' => $gen, 'apps' => ['a' => ['x' => 1]]]);
t(cs_read_templates(['generation' => $gen]) === ['a' => ['x' => 1]], 'control: the same generation reads the field data');
t(cs_read_templates(['generation' => 'g2']) === null, 'a new report with the old template data is refused');
t(cs_read_templates([]) === null && cs_read_templates(['generation' => '']) === null, 'a report with no generation is refused');
cs_write_json("$W/cache/templates.json", ['a' => ['x' => 1]]);
t(cs_read_templates(['generation' => $gen]) === null, 'template data of the old format (no generation) is refused until the next check');
$ck = (string)file_get_contents("$P/scripts/check.php");
t(strpos($ck, 'templates.json') < strpos($ck, 'report.json"'), 'check.php writes templates.json before report.json');

/* 13: the tooling ships README.md to the test machine */
t(strpos((string)file_get_contents("$H/tests/conflicts/run-t540p.sh"), 'src README.md') !== false, 'run-t540p.sh archives README.md, which conflicts-test.sh reads');
echo "$n tests, " . ($fail ? 'FAILED' : 'all passed') . "\n";
exit($fail);
