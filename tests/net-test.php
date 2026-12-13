<?php
/* Tests of include/net.php: a template address (a saved template's TemplateURL, the address Community Applications
 * lists) may only make the server ask a public address. Two local stand-ins (tests/fixtures/net/router.php): a public
 * template host, reached through CS_URLCHECK_BASE as raw.githubusercontent.com, whose files redirect, and a server "in
 * your network" that writes down every request it gets. CS_TEST_DNS answers for host names, so nothing here needs DNS.
 * Control: the same requests through the code before this check (git 895740d http_status, b215dfa template_files)
 * reach the inside server, so the hit counter can fail. CS_NET_LIVE=1 also asks the real raw.githubusercontent.com. */
$H = dirname(__DIR__); $P = "$H/src/usr/local/emhttp/plugins/unraid-chronostasis";
$W = "$H/tests/.work/net"; exec('rm -rf ' . escapeshellarg($W)); mkdir($W, 0777, true);
require "$P/include/lib.php"; require "$P/include/net.php";
$fail = 0; $n = 0;
function t(bool $c, string $m): void { global $fail, $n; $n++; if ($c) echo "ok   $m\n"; else { echo "FAIL $m\n"; $fail = 1; } }

/* the address table: public unicast only */
foreach (['127.0.0.1', '127.8.9.10', '10.1.2.3', '172.16.0.1', '172.31.255.255', '192.168.1.1', '100.64.0.1', '100.127.255.254', '169.254.169.254',
          '0.0.0.0', '224.0.0.1', '239.255.255.250', '255.255.255.255', '192.0.0.8', '198.18.0.1', '::1', '::', 'fc00::1', 'fd12:3456::1', 'fe80::1',
          'ff02::1', '::ffff:127.0.0.1', '::ffff:192.168.1.1', '64:ff9b::7f00:1', '2002:7f00:1::1', '2001:0:4136:e378::1', '::127.0.0.1', 'not-an-ip', ''] as $ip)
  t(!cs_ip_public($ip), "not public: '$ip'");
foreach (['140.82.113.33', '185.199.108.133', '8.8.8.8', '100.63.255.255', '100.128.0.1', '172.15.255.255', '172.32.0.1', '192.167.1.1', '11.0.0.1',
          '2606:4700:4700::1111', '2a01:4f8::1', '::ffff:8.8.8.8'] as $ip)
  t(cs_ip_public($ip), "public: $ip");
t(cs_public_ips('evil.example', fn($h) => ['140.82.113.33', '10.20.30.40']) === [], 'a name with any address inside is refused as a whole');
t(cs_public_ips('ok.example', fn($h) => ['140.82.113.33']) === ['140.82.113.33'], 'a name with public addresses keeps them');
putenv('CS_TEST_OWN_IPS=203.0.114.7,2a01:4f8::7');
t(cs_public_ips('203.0.114.7') === [] && cs_public_ips('[2a01:4f8::7]') === [] && cs_public_ips('::ffff:203.0.114.7') === [] && cs_public_ips('me.example', fn($h) => ['203.0.114.7']) === [], 'a public address of this server itself (its interfaces) is refused');
t(cs_public_ips('203.0.114.8') === ['203.0.114.8'], 'control: the next public address is not');
putenv('CS_TEST_OWN_IPS');
t(cs_ip_own('127.0.0.1'), 'the real interfaces are read (127.0.0.1 is one of them)');

/* the two stand-ins */
$pub = 18861; $in = 18862; $hits = "$W/hits.txt"; touch($hits); $pids = [];
foreach ([[$pub, 'public'], [$in, 'inside']] as [$port, $role]) {
  $pids[] = proc_open(['env', "NET_ROLE=$role", "NET_INSIDE=$in", "NET_HITS=$hits", 'php', '-S', "127.0.0.1:$port", "$H/tests/fixtures/net/router.php"],
                      [1 => ['file', "$W/$role.log", 'a'], 2 => ['file', "$W/$role.log", 'a']], $pipes);
}
register_shutdown_function(function () use ($pids) { foreach ($pids as $p) { proc_terminate($p); proc_close($p); } });
for ($i = 0; $i < 50 && (@file_get_contents("http://127.0.0.1:$pub/ok.xml") === false || @file_get_contents("http://127.0.0.1:$in/up") === false); $i++) usleep(100000);
t(strpos((string)@file_get_contents("http://127.0.0.1:$pub/ok.xml"), 'OK-BODY') !== false && trim((string)file_get_contents($hits)) === 'GET /up', 'control: both stand-ins answer, the inside one counts its requests');
file_put_contents($hits, '');
$R = 'https://raw.githubusercontent.com';
putenv("CS_URLCHECK_BASE=$R/=http://127.0.0.1:$pub/");
putenv('CS_TEST_DNS=raw.githubusercontent.com=185.199.108.133,inside.example=127.0.0.1,lan.example=192.168.1.20,mixed.example=185.199.108.133,mixed.example=10.0.0.7');
$inside = fn() => trim((string)file_get_contents($hits));

/* addresses that are local themselves: refused before any connection */
$local = ["http://127.0.0.1:$in/secret", "http://192.168.1.1/", "http://[::1]:$in/secret", "http://10.0.0.5/", "http://169.254.169.254/latest/meta-data/",
          "http://100.64.1.1/", "http://[fd00::1]/", "http://[::ffff:127.0.0.1]:$in/", "http://inside.example:$in/secret", "http://lan.example/", "http://mixed.example/"];
$st = cs_http_status($local);
foreach ($local as $u) t(($st[$u] ?? null) === CS_HTTP_LOCAL, "status: $u is local, not asked");
$fl = cs_http_files($local, 4096);
t(!$fl['files'] && count($fl['local']) === count($local), 'file: every local address is refused, no body');
t($inside() === '', 'the inside server got no request');

/* a public address that redirects inside: refused at the hop */
foreach (['to-loopback', 'to-loopback6', 'to-name'] as $p) {
  $st = cs_http_status(["$R/$p"]); $fl = cs_http_files(["$R/$p"], 4096);
  t(($st["$R/$p"] ?? null) === CS_HTTP_LOCAL && !empty($fl['local']["$R/$p"]) && !$fl['files'], "$p: a redirect to a local address is refused");
}
t($inside() === '', 'the inside server got no request through a redirect');

/* what may go through: public, a relative redirect, a redirect to another public address, two hops */
foreach (['ok.xml', 'to-relative', 'to-public', 'two'] as $p) {
  $st = cs_http_status(["$R/$p"]); $fl = cs_http_files(["$R/$p"], 4096);
  t(($st["$R/$p"] ?? null) === 200 && strpos($fl['files']["$R/$p"] ?? '', 'OK-BODY') !== false, "$p: public, answers 200 with the file");
}
/* one time limit for an address and all its redirects: a chain of 3 slow hops (0.8 s each) answers with 5 s for it all,
 * and gives no answer with 2 s (before, each hop had its own 10 s, so one address could take 40 s) */
putenv('CS_TEST_HTTP_TIME=5');
$st = cs_http_status(["$R/slow1"]); $fl = cs_http_files(["$R/slow1"], 4096);
t(($st["$R/slow1"] ?? null) === 200 && strpos($fl['files']["$R/slow1"] ?? '', 'OK-BODY') !== false, 'control: the slow chain answers within 5 s for it all');
putenv('CS_TEST_HTTP_TIME=2'); $t0 = microtime(true);
$st = cs_http_status(["$R/slow1", "$R/ok.xml"]); $fl = cs_http_files(["$R/slow1"], 4096); $took = microtime(true) - $t0;
t(!isset($st["$R/slow1"]) && !$fl['files'] && !$fl['local'] && ($st["$R/ok.xml"] ?? null) === 200 && $took < 6, sprintf('2 s for an address and its redirects: the slow chain gives no answer, a quick address still does (%.1f s)', $took));
putenv('CS_TEST_HTTP_TIME');
t(!cs_ip_public('3fff::1') && !cs_ip_public('5f00::1') && cs_ip_public('2606:4700::1111'), 'IPv6 documentation 3fff::/20 and SRv6 5f00::/16 are not public; a global address is');
/* a proxy from the environment would resolve the name itself, past the pin: no proxy is used. The inside stand-in plays
 * the proxy; the control runs the net.php before this fix (dfa412d) in a child process with the same proxy */
putenv('no_proxy'); putenv('NO_PROXY'); /* a no_proxy from the caller would make the control below pass by itself */
putenv("http_proxy=http://127.0.0.1:$in"); putenv("https_proxy=http://127.0.0.1:$in"); putenv("all_proxy=http://127.0.0.1:$in");
$st = cs_http_status(["$R/ok.xml"]); $fl = cs_http_files(["$R/ok.xml"], 4096);
t(($st["$R/ok.xml"] ?? null) === 200 && strpos($fl['files']["$R/ok.xml"] ?? '', 'OK-BODY') !== false && $inside() === '', 'a proxy set in the environment is not used: the checked address answers, the proxy gets nothing');
$oldNet = (string)@file_get_contents("$H/tests/fixtures/net/old-net-dfa412d.php");
file_put_contents("$W/old-net.php", str_replace("require_once __DIR__ . '/lib.php';", 'require_once ' . var_export("$P/include/lib.php", true) . ';', $oldNet));
exec('php -r ' . escapeshellarg('require ' . var_export("$W/old-net.php", true) . '; echo json_encode(cs_http_status([' . var_export("$R/ok.xml", true) . ']));') . ' 2>&1', $o, $rc);
t(strpos($oldNet, 'CURLOPT_PROXY') === false && $inside() !== '', 'control: the net.php before (dfa412d) sends the request to the proxy: ' . $inside() . ' rc=' . $rc);
file_put_contents($hits, ''); putenv('http_proxy'); putenv('https_proxy'); putenv('all_proxy');
$st = cs_http_status(["$R/missing.xml"]); t(($st["$R/missing.xml"] ?? null) === 404, 'a missing file still answers 404 (gone)');
/* redirects that stop: a loop ends after CS_HTTP_HOPS, other schemes and user names are not followed */
$st = cs_http_status(["$R/loop", "$R/to-file", "$R/to-userinfo"]); $fl = cs_http_files(["$R/loop", "$R/to-file", "$R/to-userinfo"], 4096);
t(($st["$R/loop"] ?? null) === 302 && !$fl['files'], 'a redirect loop stops after ' . CS_HTTP_HOPS . ' hops');
t(!isset($st["$R/to-file"]) && !isset($st["$R/to-userinfo"]) && !$fl['local'], 'file:// and user-name redirects are not followed, and are not called local');
/* addresses that are not http(s) or do not parse the same everywhere */
/* host forms that curl reads as an address (2130706433 is 127.0.0.1) or that slip past the pin (a trailing dot): refused
   even when the resolver gives a public answer for them */
putenv('CS_TEST_DNS=' . getenv('CS_TEST_DNS') . ',2130706433=185.199.108.133,0x7f.1=185.199.108.133,127.1=185.199.108.133,017700000001=185.199.108.133,raw.githubusercontent.com.=185.199.108.133');
foreach (['file:///etc/passwd', 'ftp://raw.githubusercontent.com/x', 'gopher://127.0.0.1:6379/', "https://x:y@$R/ok.xml", 'https://raw.githubusercontent.com\\@127.0.0.1/',
          'http://2130706433/', 'http://0x7f.1/', 'http://127.1/', 'http://017700000001/', 'https://raw.githubusercontent.com./ok.xml',
          "https://raw.githubusercontent.com /ok.xml", "https://raw.githubusercontent.com\t@127.0.0.1/", 'http://nowhere.example/', 'https:///ok.xml'] as $u)
  t(cs_http_handle($u, []) === 'none', 'not asked: ' . addcslashes($u, "\t"));
t($inside() === '', 'the inside server got no request at all');

/* control: the code before this check reaches the inside server (so the counter above can fail). The old functions are
 * kept as they were in git (tests/fixtures/net/old-*.php) and loaded under another name: test code, never shipped. */
$old = function (string $rev, string $fn) use ($H) {
  $src = (string)@file_get_contents("$H/tests/fixtures/net/old-$fn-$rev.php");
  $name = "old_{$fn}_$rev";
  if (strpos($src, "\nfunction $fn(array \$urls): array {") === false) return null;
  file_put_contents($tmp = $GLOBALS['W'] . "/$name.php", str_replace("\nfunction $fn(", "\nfunction $name(", $src));
  require $tmp;
  return $name;
};
$f1 = $old('895740d', 'http_status'); $f2 = $old('b215dfa', 'template_files');
if ($f1 && $f2) {
  if (!defined('CS_REASON_MAX')) define('CS_REASON_MAX', 25);
  $s1 = $f1(["$R/to-loopback"]); $after1 = $inside(); file_put_contents($hits, '');
  $b2 = $f2(["$R/to-loopback"]);
  t(($s1["$R/to-loopback"] ?? null) === 200 && $after1 === 'HEAD /secret', 'control: the old http_status (895740d) followed the redirect into the network: ' . $after1);
  t(strpos($b2["$R/to-loopback"] ?? '', 'INSIDE-SECRET-4711') !== false, 'control: the old template_files (b215dfa) read the inside answer');
} else t(false, 'control: the old functions were found in git');

/* what the page and the shared text say about a saved address that is local (tests/fixtures/address, mirrorbox) */
require "$P/include/detect.php"; require "$P/include/share.php";
$idx = cs_index(json_decode(file_get_contents("$H/tests/fixtures/address/feed.json"), true));
$tpl = cs_read_template("$H/tests/fixtures/address/templates/my-mirrorbox.xml");
$addr = fn(?int $http) => array_values(array_filter(cs_app($tpl, $idx, $http)['findings'], fn($f) => $f['kind'] === 'address'));
$fl = $addr(CS_HTTP_LOCAL); $fo = $addr(200);
t(count($fo) === 1 && $fo[0]['key'] === 'other', 'control: a public address that answers is an address difference "other"');
t(count($fl) === 1 && $fl[0]['key'] === 'local' && empty($fl[0]['answers']), 'a local address is the finding "local", not "still answers"');
$why = $fl ? cs_diagnosis(cs_app($tpl, $idx, CS_HTTP_LOCAL), $fl[0]) : '';
t(strpos($why, 'only when it is public') !== false && strpos($why, 'open pages in your own network') !== false && strpos($why, 'another address') !== false, 'why: says it was not asked, and why: ' . $why);
$share = $fl ? cs_share_address(cs_app($tpl, $idx, CS_HTTP_LOCAL), $fl[0]) : '';
t(strpos($share, '(a local address, not asked)') !== false, 'shared text: ' . $share);
t(cs_url_state(['url' => 'https://raw.githubusercontent.com/x'] + $tpl, null, CS_HTTP_LOCAL) === 'local', 'cs_url_state: local before any feed match');

/* the real raw.githubusercontent.com, through real DNS (CS_NET_LIVE=1) */
if (getenv('CS_NET_LIVE')) {
  putenv('CS_URLCHECK_BASE'); putenv('CS_TEST_DNS');
  $u = 'https://raw.githubusercontent.com/imTHAI/unraid-templates/main/opencanary/opencanary.xml';
  $st = cs_http_status([$u]); $fl = cs_http_files([$u], 512 << 10);
  t(($st[$u] ?? null) === 200 && strpos($fl['files'][$u] ?? '', '<Container') !== false, 'live: raw.githubusercontent.com answers 200 with the template, its address pinned');
  t(cs_public_ips('raw.githubusercontent.com') !== [], 'live: raw.githubusercontent.com has public addresses only');
  /* the pin: a name no DNS knows, answered here with an address of raw.githubusercontent.com; curl reaches that server
     only through CURLOPT_RESOLVE (without it: no answer, curl error 6, could not resolve) */
  putenv('CS_TEST_DNS=pinned.invalid=' . cs_host_ips('raw.githubusercontent.com')[0]);
  $st = cs_http_status(['http://pinned.invalid/']);
  t(($st['http://pinned.invalid/'] ?? 0) > 0, 'live: curl connects to the checked address, not its own DNS answer (status ' . ($st['http://pinned.invalid/'] ?? 'none') . ')');
  putenv('CS_TEST_DNS');
  /* a registry request (https) with a proxy in the environment: the catcher writes the first line it gets (a proxy gets
     CONNECT host:443); the registry answers directly. Control: registry.php before this fix (dfa412d), in a child process */
  $cl = "$W/proxy-line.txt"; @unlink($cl); $cport = 18863;
  $catcher = proc_open(['php', '-r', '$s = stream_socket_server("tcp://127.0.0.1:' . $cport . '"); while ($c = @stream_socket_accept($s, 30)) { file_put_contents(' . var_export($cl, true) . ', fgets($c), FILE_APPEND); fclose($c); }'], [], $pipes);
  usleep(300000);
  putenv('no_proxy'); putenv('NO_PROXY');
  putenv("https_proxy=http://127.0.0.1:$cport"); putenv("all_proxy=http://127.0.0.1:$cport");
  require_once "$P/include/registry.php";
  [$code] = cs_registry_get('https://registry-1.docker.io/v2/');
  t($code === 401 && !is_file($cl), 'live: a registry request goes to the registry, not to a proxy from the environment (status ' . $code . ')');
  $oldReg = (string)@file_get_contents("$H/tests/fixtures/net/old-registry-dfa412d.php");
  file_put_contents("$W/old-registry.php", str_replace(["require_once __DIR__ . '/lib.php';", "require_once __DIR__ . '/net.php';"], ['require_once ' . var_export("$P/include/lib.php", true) . ';', 'require_once ' . var_export("$P/include/net.php", true) . ';'], $oldReg));
  exec('php -r ' . escapeshellarg('require ' . var_export("$W/old-registry.php", true) . '; echo cs_registry_get("https://registry-1.docker.io/v2/")[0];') . ' 2>&1', $o2, $rc2);
  $line = trim((string)@file_get_contents($cl));
  t(strpos($oldReg, 'CURLOPT_PROXY') === false && strpos($line, 'CONNECT registry-1.docker.io:443') === 0, 'control: registry.php before (dfa412d) went to the proxy: ' . $line);
  putenv('https_proxy'); putenv('all_proxy'); proc_terminate($catcher); proc_close($catcher);
}
echo "$n tests, " . ($fail ? 'FAILED' : 'all passed') . "\n";
exit($fail);
