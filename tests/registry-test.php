<?php
/* Offline tests of include/registry.php and of the image states in the report. The registry is a stub: no network. */
$P = dirname(__DIR__) . '/src/usr/local/emhttp/plugins/unraid-chronostasis';
$W = __DIR__ . '/.work/registry'; @mkdir($W, 0755, true); array_map('unlink', glob("$W/*") ?: []);
putenv("CS_CACHE=$W"); putenv("CS_DOCKERCFG=$W/none.json");
require "$P/include/detect.php"; require "$P/include/registry.php";
$fail = 0; $n = 0;
function t(bool $c, string $m): void { global $fail, $n; $n++; if ($c) echo "ok   $m\n"; else { echo "FAIL $m\n"; $fail = 1; } }

/* reference parsing, as docker reads it */
t(cs_image_ref('vdsm/virtual-dsm') === ['docker.io', 'registry-1.docker.io', 'vdsm/virtual-dsm', 'latest'], 'ref: owner/name is Docker Hub, tag latest');
t(cs_image_ref('nginx:1.27') === ['docker.io', 'registry-1.docker.io', 'library/nginx', '1.27'], 'ref: one word gets library/');
t(cs_image_ref('docker.io/library/nginx') === ['docker.io', 'registry-1.docker.io', 'library/nginx', 'latest'], 'ref: docker.io spelled out');
t(cs_image_ref('ghcr.io/vdsm/virtual-dsm:latest') === ['ghcr.io', 'ghcr.io', 'vdsm/virtual-dsm', 'latest'], 'ref: a host with a dot');
t(cs_image_ref('registry.example:5000/team/app:stable') === ['registry.example:5000', 'registry.example:5000', 'team/app', 'stable'], 'ref: a host with a port, the tag after it');
t(cs_image_ref('localhost/app') === ['localhost', 'localhost', 'app', 'latest'], 'ref: localhost is a host');
t(cs_image_ref('lscr.io/linuxserver/sonarr:4.0.0-ls1') [3] === '4.0.0-ls1', 'ref: a tag with dots');
t(cs_image_ref('Ghcr.io/Owner/App:V1')[2] === 'owner/app' && cs_image_ref('Ghcr.io/Owner/App:V1')[3] === 'V1', 'ref: the name is lower case, the tag keeps its case');
$d = str_repeat('a', 64);
t(cs_image_ref("a/b:1@sha256:$d")[3] === "sha256:$d", 'ref: a digest wins over the tag');
t(cs_image_ref('a b/c') === null && cs_image_ref('') === null && cs_image_ref('x/y@md5:1') === null, 'ref: no image reference: null');

/* a stub registry: answers by URL; $log records the calls */
function stub(array $map, array &$log): callable {
  return function (string $url, array $h) use ($map, &$log) {
    $log[] = [$url, $h];
    foreach ($map as $prefix => $ans) if (strpos($url, $prefix) === 0) {
      if (isset($ans['authed']) && preg_grep('/^Authorization: Bearer /', $h)) return $ans['authed'];
      return $ans['plain'] ?? $ans;
    }
    return [0, [], ''];
  };
}
$chal = fn($host) => [401, ['www-authenticate' => 'Bearer realm="https://' . ($host === 'registry.docker.io' ? 'auth.docker.io' : $host) . '/token",service="' . $host . '"'], ''];
$tok = [200, [], '{"token":"abc"}'];
$unauth = [401, [], '{"errors":[{"code":"UNAUTHORIZED","message":"authentication required"}]}'];
$log = [];
$hub = stub(['https://registry-1.docker.io/v2/vdsm/' => ['plain' => $chal('registry.docker.io'), 'authed' => $unauth],
             'https://auth.docker.io/token' => $tok, 'https://ghcr.io/token' => $tok,
             'https://registry-1.docker.io/v2/library/nginx/manifests/latest' => ['plain' => $chal('registry.docker.io'), 'authed' => [200, [], '{}']],
             'https://registry-1.docker.io/v2/library/nginx/manifests/gone' => ['plain' => $chal('registry.docker.io'), 'authed' => [404, [], '{"errors":[{"code":"MANIFEST_UNKNOWN"}]}']],
             'https://ghcr.io/v2/vdsm/no-such/' => $chal('ghcr.io'),
             'https://ghcr.io/v2/vdsm/virtual-dsm/' => ['plain' => $chal('ghcr.io'), 'authed' => [200, [], '{}']],
             'https://ghcr.io/v2/busy/' => [429, [], ''],
             'https://ghcr.io/v2/down/' => [503, [], '']], $log);
t(cs_image_state('vdsm/virtual-dsm:latest', [], $hub) === 'unavailable', 'Docker Hub refuses an anonymous client (401): unavailable');
t(strpos($log[1][0], 'https://auth.docker.io/token?service=registry.docker.io&scope=repository%3Avdsm%2Fvirtual-dsm%3Apull') === 0, 'the token is asked for pull of that repository only');
t(cs_image_state('vdsm/virtual-dsm:latest', ['docker.io'], $hub) === 'unknown', 'with a stored Docker Hub login: unknown, it may be private');
t(cs_image_state('vdsm/virtual-dsm:latest', ['*'], $hub) === 'unknown', 'with a credential store: unknown');
t(cs_image_state('nginx', [], $hub) === 'ok', 'an image the registry serves: ok');
t(cs_image_state('nginx:gone', [], $hub) === 'unavailable', 'a tag the registry does not have (404 MANIFEST_UNKNOWN): unavailable');
t(cs_image_state('ghcr.io/vdsm/virtual-dsm:latest', [], $hub) === 'ok', 'ghcr.io serves it: ok');
$ghcrDenied = stub(['https://ghcr.io/v2/vdsm/no-such/' => $chal('ghcr.io'), 'https://ghcr.io/token' => [403, [], '{"errors":[{"code":"DENIED"}]}']], $log);
t(cs_image_state('ghcr.io/vdsm/no-such:latest', [], $ghcrDenied) === 'unavailable', 'ghcr.io denies the token (403): unavailable');
t(cs_image_state('ghcr.io/busy/x', [], $hub) === 'unknown' && cs_image_state('ghcr.io/down/x', [], $hub) === 'unknown', '429 and 5xx: unknown');
t(cs_image_state('ghcr.io/nowhere/x', [], $hub) === 'unknown', 'no answer: unknown');
$badRealm = stub(['https://ghcr.io/' => [401, ['www-authenticate' => 'Bearer realm="http://plain.example/token"'], '']], $log);
t(cs_image_state('ghcr.io/a/b', [], $badRealm) === 'unknown', 'a token address that is not https is not followed');
/* the token address must be the registry itself or its known auth host; nothing else is fetched */
$log = [];
$foreign = stub(['https://ghcr.io/v2/' => [401, ['www-authenticate' => 'Bearer realm="https://evil.example/token",service="ghcr.io"'], '']], $log);
t(cs_image_state('ghcr.io/a/b', [], $foreign) === 'unknown' && count($log) === 1, 'a token address on a foreign host: unknown, never fetched');
$log = [];
$hubOther = stub(['https://registry-1.docker.io/' => [401, ['www-authenticate' => 'Bearer realm="https://ghcr.io/token"'], '']], $log);
t(cs_image_state('a/b', [], $hubOther) === 'unknown' && count($log) === 1, 'Docker Hub may only send a client to auth.docker.io');
$log = [];
$lan = stub(['https://ghcr.io/v2/' => [401, ['www-authenticate' => 'Bearer realm="https://10.0.0.1/token"'], '']], $log);
t(cs_image_state('ghcr.io/a/b', [], $lan) === 'unknown' && count($log) === 1, 'a token address on a private IP: unknown, never fetched');
t(cs_realm_ok('lscr.io', 'https://ghcr.io/token') && cs_realm_ok('reg.example:5000', 'https://reg.example:5000/auth') && !cs_realm_ok('reg.example:5000', 'https://reg.example/auth'), 'realm: lscr.io to ghcr.io, a self-hosted registry to itself only');
/* private, loopback and link-local hosts are refused before any connection */
t(cs_public_ips('10.0.0.5') === [] && cs_public_ips('127.0.0.1') === [] && cs_public_ips('169.254.169.254') === [] && cs_public_ips('[::1]') === [], 'private, loopback and link-local addresses are refused');
t(cs_public_ips('ghcr.io', fn($h) => ['140.82.113.33']) === ['140.82.113.33'], 'a public address is kept');
t(cs_public_ips('evil.example', fn($h) => ['140.82.113.33', '10.20.30.40']) === [], 'a name with any private address is refused (DNS pointing inside)');
t(cs_public_ips('nowhere.example', fn($h) => []) === [], 'a name that does not resolve is refused');
t(cs_registry_get('https://127.0.0.1/v2/') === [0, [], ''] && cs_registry_get('https://169.254.169.254/latest/meta-data/') === [0, [], ''], 'the real GET refuses a local address without connecting');
t(cs_registry_get('http://ghcr.io/v2/') === [0, [], ''], 'the real GET refuses plain http');
/* redirects are not followed: a 3xx is no clear answer */
$log = [];
$redir = stub(['https://ghcr.io/v2/' => [302, ['location' => 'https://10.0.0.1/x'], '']], $log);
t(cs_image_state('ghcr.io/a/b', [], $redir) === 'unknown' && count($log) === 1, 'a redirect from the registry: unknown, not followed');
$log = [];
$redirTok = stub(['https://ghcr.io/v2/' => $chal('ghcr.io'), 'https://ghcr.io/token' => [301, ['location' => 'https://10.0.0.1/t'], '']], $log);
t(cs_image_state('ghcr.io/a/b', [], $redirTok) === 'unknown' && count($log) === 2, 'a redirect from the token service: unknown, not followed');
$plain404 = stub(['https://ghcr.io/' => [404, [], 'not found']], $log);
t(cs_image_state('ghcr.io/a/b', [], $plain404) === 'unknown', 'a 404 without a registry error code: unknown');

/* logins from the docker config */
file_put_contents("$W/cfg.json", '{"auths":{"https://index.docker.io/v1/":{},"ghcr.io":{}}}'); putenv("CS_DOCKERCFG=$W/cfg.json");
t(cs_registry_logins() === ['docker.io', 'ghcr.io'], 'logins: Docker Hub under its old name, ghcr.io');
file_put_contents("$W/cfg.json", '{"credsStore":"pass"}');
t(cs_registry_logins() === ['*'], 'logins: a credential store counts for every registry');
putenv("CS_DOCKERCFG=$W/none.json");

/* the 6-hour store */
$calls = 0; $count = function (string $u, array $h) use (&$calls, $hub) { $calls++; return $hub($u, $h); };
$s = cs_image_states(['nginx', 'vdsm/virtual-dsm:latest', 'nginx'], $count, 1000000);
t($s === ['nginx' => 'ok', 'vdsm/virtual-dsm:latest' => 'unavailable'], 'states of several images, each asked once');
$before = $calls;
cs_image_states(['nginx'], $count, 1000000 + 3600);
t($calls === $before, 'an answer from an hour ago is used');
cs_image_states(['nginx'], $count, 1000000 + 21600);
t($calls > $before, 'after 6 hours it is asked again');

/* the report: the image finding carries both states */
$idx = cs_index(['applist' => [['Name' => 'virtual-dsm', 'Repository' => 'ghcr.io/vdsm/virtual-dsm:latest', 'TemplateURL' => 'https://raw.githubusercontent.com/o/t/main/v.xml', 'Config' => []]]]);
$tpl = ['name' => 'virtual-dsm', 'file' => 'my-virtual-dsm.xml', 'stamp' => '', 'repository' => 'vdsm/virtual-dsm:latest', 'url' => 'https://raw.githubusercontent.com/o/t/master/v.xml',
        'support' => '', 'project' => '', 'containerNet' => false, 'fields' => [], 'legacy' => false];
t(cs_image_pair($tpl, $idx) === ['vdsm/virtual-dsm:latest', 'ghcr.io/vdsm/virtual-dsm:latest'], 'the pair to ask about: old settings, template');
$img = fn($a) => array_values(array_filter($a['findings'], fn($f) => $f['kind'] === 'image'))[0] ?? null;
$f = $img(cs_app($tpl, $idx, 200, [], ['vdsm/virtual-dsm:latest' => 'unavailable', 'ghcr.io/vdsm/virtual-dsm:latest' => 'ok']));
t($f['savedState'] === 'unavailable' && $f['templateState'] === 'ok', 'finding: old settings unavailable, template ok');
$f = $img(cs_app($tpl, $idx, 200));
t($f['savedState'] === 'unknown' && $f['templateState'] === 'unknown', 'finding without registry answers: both unknown');
$same = $tpl; $same['repository'] = 'ghcr.io/vdsm/virtual-dsm';
t(cs_image_pair($same, $idx) === [], 'the same image (tag left out): nothing to ask');

$rep = cs_apply_dismissed(['apps' => [['name' => 'v', 'feedUrl' => '', 'savedUrl' => '', 'findings' => [
  cs_finding('image', 'repository', 'ghcr.io/a/b', 'ghcr.io/a/b', ['saved' => 'a/b', 'savedState' => 'unavailable', 'templateState' => 'ok']),
  cs_finding('image', 'repository2', 'a/b', 'a/b', ['saved' => 'ghcr.io/a/b', 'savedState' => 'ok', 'templateState' => 'unavailable']),
  cs_finding('image', 'repository3', 'a/b', 'a/b', ['saved' => 'c/d', 'savedState' => 'unknown', 'templateState' => 'ok'])]]]], []);
$why = array_column($rep['apps'][0]['findings'], 'why');
t(strpos($why[0], 'the template names where this app is published now') !== false, 'why: old settings image gone');
t(strpos($why[1], 'old settings are the current side') !== false, 'why: template image gone');
t(strpos($why[2], 'check the Project link') !== false, 'why: no clear answer keeps the careful text');

echo "$n tests, ", $fail ? 'FAILED' : 'passed', "\n";
exit($fail);
