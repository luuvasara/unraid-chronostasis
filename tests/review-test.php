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
// a button's currentColor is its own text colour, orange in 6.12: a button's ring never falls back to it
$btn = array_filter(array_keys($m[1]), fn($i) => preg_match('/button|cs-answer|cs-mini/', $m[0][$i]) && strpos($m[1][$i], 'outline:') !== false);
$btnbad = array_filter($btn, fn($i) => !preg_match('/outline:[^;]*var\(--cs-focus-button\)/', $m[1][$i]));
t(count($btn) >= 1 && !$btnbad && preg_match('/--cs-focus-button:\s*var\(--text-color,\s*#767676\)/', $css) === 1, 'a button ring falls back to grey, not to the button\'s own colour (' . count($btn) . ' rules)');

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
$s = cs_check_status(['running' => false, 'step' => '', 'error' => 'No feed']);
t($s['running'] && $s['error'] === '', 'a held lock is running before the new check wrote Starting (the state file is still the last check\'s)');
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

/* Follow-up of 2026.12.11a. Each case runs action.php or status.php in its own php process, with a stream wrapper over
 * the real files that changes them at the moment a request would race with a check. */
$runner = "$W/race-runner.php";
file_put_contents($runner, <<<'PHP'
<?php
// race-runner.php MODE PLUGIN_DIR REALDIR: MODE flip (report.json changes after its first read), finish (the check ends
// when the page probes check.lock), start (a check starts when the page reads state.json), none (no change)
[, $mode, $P, $R] = $argv;
class Race {
  public $context; private $h; static $mode; static $R; static $reads = 0; static $fired = false; static $held = null;
  static function real(string $u): string { return substr($u, strlen('race://')); }
  static function hook(string $real): void {
    $b = basename($real);
    if (self::$mode === 'flip' && $b === 'report.json' && ++self::$reads > 1) file_put_contents($real, json_encode(['generation' => 'g2', 'apps' => []]));
    if (self::$fired) return;
    if (self::$mode === 'finish' && $b === 'check.lock') {   // the check writes its last state, then lets go of the lock
      file_put_contents(self::$R . '/state.json', json_encode(['running' => false, 'step' => '', 'error' => '']));
      flock(self::$held, LOCK_UN); fclose(self::$held); self::$fired = true;
    }
    if (self::$mode === 'start' && $b === 'state.json') {     // a new check takes the lock and says Starting
      self::$held = fopen(self::$R . '/check.lock', 'c'); flock(self::$held, LOCK_EX);
      file_put_contents(self::$R . '/state.json', json_encode(['running' => true, 'step' => 'Starting']));
      self::$fired = true;
    }
  }
  function stream_open($u, $m, $o, &$op) { $r = self::real($u); self::hook($r); $this->h = @fopen($r, $m); return (bool)$this->h; }
  function stream_read($n) { return fread($this->h, $n); }
  function stream_write($d) { return fwrite($this->h, $d); }
  function stream_eof() { return feof($this->h); }
  function stream_stat() { return fstat($this->h); }
  function stream_lock($op) { return flock($this->h, $op); }
  function stream_close() { fclose($this->h); }
  function stream_set_option($o, $a, $b) { return false; }
  function url_stat($u, $f) { $r = self::real($u); clearstatcache(true, $r); return ($f & STREAM_URL_STAT_QUIET) ? @stat($r) : stat($r); }
}
Race::$mode = $mode; Race::$R = $R;
stream_wrapper_register('race', 'Race');
if ($mode === 'finish') { Race::$held = fopen("$R/check.lock", 'c'); flock(Race::$held, LOCK_EX); }
function csrf_terminate() {}
$_SERVER['REQUEST_METHOD'] = 'POST';
if ($mode === 'flip') { $_POST = ['action' => 'plan', 'answers' => '[]']; include "$P/include/action.php"; }
else include "$P/include/status.php";
PHP);
$race = function (string $mode, array $env) use ($runner, $P): array {
  $e = ''; foreach ($env as $k => $v) $e .= "$k=" . escapeshellarg($v) . ' ';
  $out = (string)shell_exec("$e php " . escapeshellarg($runner) . " $mode " . escapeshellarg($P) . ' ' . escapeshellarg($env['CS_REAL']) . ' 2>&1');
  $j = json_decode($out, true);
  return is_array($j) ? $j : ['raw' => substr($out, 0, 300)];
};
/* 9, follow-up: plan and Open read report.json once. A check that ends between two reads must not pair the findings
 * of the first read with the field data of the second. */
$RC = "$W/flip"; @mkdir($RC, 0777, true); @mkdir("$W/flipcfg", 0777, true);
$flipEnv = ['CS_CACHE' => "race://$RC", 'CS_CONFIG' => "$W/flipcfg", 'CS_RUN' => "$W/run", 'CS_REAL' => $RC];
file_put_contents("$RC/templates.json", json_encode(['generation' => 'g2', 'apps' => []]));
file_put_contents("$RC/report.json", json_encode(['generation' => 'g2', 'apps' => []]));
$r = $race('flip', $flipEnv);
t(($r['ok'] ?? null) === true, 'control: report and field data of one run: the plan is made (' . json_encode($r) . ')');
file_put_contents("$RC/report.json", json_encode(['generation' => 'g1', 'apps' => []]));
$r = $race('flip', $flipEnv);
t(($r['ok'] ?? null) === false && strpos($r['error'] ?? '', 'Press Check now') !== false, 'a check ends between two reads of the report: refused, not mixed (' . json_encode($r) . ')');
/* 7, follow-up: status.php asks the lock first, then reads the state. A check that ends between the two must not be told
 * as "stopped without finishing"; a check that starts between them is running. */
$RR = "$W/srun"; @mkdir($RR, 0777, true);
$stEnv = ['CS_RUN' => "race://$RR", 'CS_CACHE' => "$W/cache", 'CS_CONFIG' => "$W/flipcfg", 'CS_REAL' => $RR];
$show = fn($r) => json_encode(['running' => $r['running'] ?? null, 'error' => $r['error'] ?? null, 'raw' => $r['raw'] ?? null]);
file_put_contents("$RR/state.json", json_encode(['running' => true, 'step' => 'Comparing']));
$r = $race('finish', $stEnv);
t(($r['running'] ?? null) === false && ($r['error'] ?? null) === '', 'the check ends while the page asks: idle, no "stopped" error (' . $show($r) . ')');
file_put_contents("$RR/state.json", json_encode(['running' => false, 'step' => '', 'error' => '']));
@unlink("$RR/check.lock");
$r = $race('start', $stEnv);
t(($r['running'] ?? null) === true && ($r['error'] ?? null) === '', 'a check starts while the page asks: running (' . $show($r) . ')');
file_put_contents("$RR/state.json", json_encode(['running' => true, 'step' => 'Comparing']));
@unlink("$RR/check.lock");
$r = $race('none', $stEnv);
t(($r['error'] ?? '') === 'The last check stopped without finishing.', 'control: running in the state file, nothing holds the lock: stopped (' . $show($r) . ')');
/* 6, follow-up: the budget also bounds the requests of the last image asked; an answer cut by the budget is not stored */
@unlink("$W/cache/registry-state.json");
$hang = function (string $url, array $h, float $timeout = 5.0) { usleep((int)(min($timeout, 2.0) * 1e6)); return [0, [], '']; };
$t0 = microtime(true); $out = cs_image_states(['ghcr.io/own/hang:1', 'ghcr.io/own/next:1'], $hang, 1000, 0.6); $dt = microtime(true) - $t0;
t($dt < 1.0, sprintf('a registry that does not answer, budget 0.6 s: done in %.1f s (each request gets only the time left)', $dt));
t(($out['ghcr.io/own/hang:1'] ?? '') === 'unknown' && cs_read_json("$W/cache/registry-state.json") === [], 'the answer cut by the budget is unknown and not stored, so the next check asks again');

/* 13: the tooling ships README.md to the test machine */
t(strpos((string)file_get_contents("$H/tests/conflicts/run-t540p.sh"), 'src README.md') !== false, 'run-t540p.sh archives README.md, which conflicts-test.sh reads');
echo "$n tests, " . ($fail ? 'FAILED' : 'all passed') . "\n";
exit($fail);
