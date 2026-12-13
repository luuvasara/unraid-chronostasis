<?php
/* Stand-ins for net-test.php. NET_ROLE=public: a public template host (raw.githubusercontent.com in the tests) whose
 * files redirect in various ways. NET_ROLE=inside: a server in your own network; every request it gets is written to
 * NET_HITS, and a test passes only when it stays empty. Example data only. */
$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (getenv('NET_ROLE') === 'inside') {
  file_put_contents((string)getenv('NET_HITS'), $_SERVER['REQUEST_METHOD'] . ' ' . $p . "\n", FILE_APPEND);
  echo 'INSIDE-SECRET-4711'; return true;
}
$in = (string)getenv('NET_INSIDE');
$go = ['/to-loopback' => "http://127.0.0.1:$in/secret", '/to-loopback6' => "http://[::1]:$in/secret", '/to-name' => "http://inside.example:$in/secret",
       '/to-relative' => '/ok.xml', '/to-public' => 'https://raw.githubusercontent.com/ok.xml', '/two' => '/to-relative', '/loop' => '/loop',
       '/to-file' => 'file:///etc/passwd', '/to-userinfo' => 'https://x:y@raw.githubusercontent.com/ok.xml'];
/* a slow chain: each hop waits 0.8 s, then /slow1 -> /slow2 -> /slow3 -> /ok.xml (2.4 s and more in all) */
if (preg_match('~^/slow([123])$~', $p, $m)) { usleep(800000); header('Location: ' . ($m[1] === '3' ? '/ok.xml' : '/slow' . ($m[1] + 1)), true, 302); return true; }
if (isset($go[$p])) { header('Location: ' . $go[$p], true, 302); return true; }
if ($p === '/ok.xml') { header('Content-Type: text/xml'); echo '<Container><Changes>OK-BODY</Changes></Container>'; return true; }
http_response_code(404); echo 'nothing';
return true;
