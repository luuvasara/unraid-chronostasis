<?php
/* unraid-chronostasis: requests to addresses that come from templates (a saved template's TemplateURL, the address
 * Community Applications lists). A template author chooses those addresses, so a request may only reach a public
 * address: never this server (127.0.0.1, ::1), the local network (10/8, 172.16/12, 192.168/16, fc00::/7), link-local
 * (169.254/16, fe80::/10, ex. a cloud metadata service), carrier-grade NAT (100.64/10), multicast or an unspecified or
 * reserved address. The host is resolved first, every address it has must be public, and curl connects to the address
 * that was checked (CURLOPT_RESOLVE), so a second DNS answer cannot point it elsewhere. Redirects are followed here, one
 * hop at a time, each hop checked the same way. */
require_once __DIR__ . '/lib.php';

/* CS_HTTP_LOCAL (lib.php): what a request to a local address gives back instead of an HTTP status */
const CS_HTTP_HOPS = 3;
/* Seconds one address may take in all, its redirects included (CS_TEST_HTTP_TIME in the tests). */
function cs_http_time(): float { return (float)(getenv('CS_TEST_HTTP_TIME') ?: 10); }
/* The time options of one request that has to end by $end (microtime), or null when that time is up. */
function cs_http_left(float $end): ?array {
  $ms = (int)(($end - microtime(true)) * 1000);
  return $ms < 1 ? null : [CURLOPT_CONNECTTIMEOUT_MS => min(6000, $ms), CURLOPT_TIMEOUT_MS => $ms];
}

/* Is $ip an address a request may go to: public unicast only. IPv4 inside IPv6 (::ffff:a.b.c.d) is judged as IPv4;
 * NAT64, 6to4, Teredo and the old IPv4-compatible form, which can carry any IPv4 address, are refused, as are the IPv6
 * documentation (2001:db8::/32, 3fff::/20) and SRv6 (5f00::/16) ranges that IANA lists as not globally reachable. */
function cs_ip_public(string $ip): bool {
  $b = @inet_pton(trim($ip, '[]'));
  if ($b === false) return false;
  if (strlen($b) === 16 && substr($b, 0, 12) === str_repeat("\0", 10) . "\xff\xff") $b = substr($b, 12);
  $nets = strlen($b) === 4
    ? ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
       '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4']
    : ['::/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/32', '2001:db8::/32', '2002::/16', '3fff::/20', '5f00::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8'];
  foreach ($nets as $n) {
    [$net, $len] = explode('/', $n); $nb = inet_pton($net); $len = (int)$len;
    $bytes = intdiv($len, 8); $bits = $len % 8;
    if (strncmp($b, $nb, $bytes) !== 0) continue;
    if ($bits === 0 || ((ord($b[$bytes]) ^ ord($nb[$bytes])) & (0xff << (8 - $bits)) & 0xff) === 0) return false;
  }
  return true;
}
/* Is $ip an address of this server itself, ex. a public address on one of its interfaces, where the webGUI answers too.
 * The interfaces are read again on every call, so an address a server gets during a check counts at once.
 * CS_TEST_OWN_IPS="ip,ip" stands in for the interfaces in the tests. */
function cs_ip_own(string $ip): bool {
  static $own = null, $from = null;
  $t = getenv('CS_TEST_OWN_IPS');
  if ($own === null || $from !== $t || $t === false) {
    $own = []; $from = $t;
    if ($t !== false) $list = array_filter(explode(',', $t));
    else { $list = []; foreach ((function_exists('net_get_interfaces') ? @net_get_interfaces() : []) ?: [] as $if) foreach ($if['unicast'] ?? [] as $u) if (!empty($u['address'])) $list[] = $u['address']; }
    foreach ($list as $a) if (($b = @inet_pton(explode('%', $a)[0])) !== false) $own[$b] = true;
  }
  $b = @inet_pton(trim($ip, '[]'));
  if ($b !== false && strlen($b) === 16 && substr($b, 0, 12) === str_repeat("\0", 10) . "\xff\xff") $b = substr($b, 12);
  return $b !== false && isset($own[$b]);
}
/* Addresses of a host name, IPv4 and IPv6. CS_TEST_DNS="name=ip,name=ip" answers for the tests, without DNS. */
function cs_resolve(string $host): array {
  if (($t = getenv('CS_TEST_DNS')) !== false && $t !== '') {
    $ips = [];
    foreach (explode(',', $t) as $p) { [$n, $ip] = array_pad(explode('=', $p, 2), 2, ''); if (strcasecmp($n, $host) === 0) $ips[] = $ip; }
    return $ips;
  }
  $ips = @gethostbynamel($host) ?: [];
  foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
  return $ips;
}
/* Public addresses of a host, or [] when it has none or any of its addresses is not public (cs_ip_public): a name
 * that points one address inside is refused as a whole. $resolve exists for the tests. */
function cs_public_ips(string $host, ?callable $resolve = null): array {
  $ips = cs_host_ips($host, $resolve);
  foreach ($ips as $ip) if (!cs_ip_public((string)$ip) || cs_ip_own((string)$ip)) return [];
  return $ips;
}
/* The addresses of a host: itself when it is an address, else what DNS answers */
function cs_host_ips(string $host, ?callable $resolve = null): array {
  $host = trim($host, '[]');
  return array_values(filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (($resolve ?? 'cs_resolve')($host) ?: []));
}
/* A curl handle for one request to $url (http or https, no user name) that connects only to a checked public address
 * of its host and follows no redirect itself; else why not: 'local' when the host is, or has, an address that is not
 * public, 'none' when it has no address or the address is not an http(s) one.
 * Tests only: CS_URLCHECK_BASE=from=to sends addresses that start with "from" to a local stand-in "to"; the host of the
 * address as written is still checked (CS_TEST_DNS answers for it). */
function cs_http_handle(string $url, array $opts) {
  $u = preg_match('~[\x00-\x20\x7f\\\\]~', $url) ? false : parse_url($url);
  /* a host is an address in its usual form or a name whose last part starts with a letter: 2130706433, 0x7f.1 or
     127.1 are addresses to curl and the resolver alike, and a trailing dot would slip past CURLOPT_RESOLVE */
  if (!is_array($u) || !in_array(strtolower($u['scheme'] ?? ''), ['http', 'https'], true) || isset($u['user']) || isset($u['pass'])
      || !(filter_var($u['host'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || preg_match('~^\[[0-9A-Fa-f:.]+\]$~', $u['host'] ?? '')
           || preg_match('~^([A-Za-z0-9-]+\.)*[A-Za-z][A-Za-z0-9-]*$~', $u['host'] ?? ''))) return 'none';
  /* curl gets the address put together from the parts checked here, so it cannot read another host out of it */
  $url = strtolower($u['scheme']) . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '') . ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : '');
  $all = cs_host_ips($u['host']);
  if (!$all) return 'none';
  $ips = cs_public_ips($u['host'], fn() => $all);
  if (!$ips) return 'local';
  $map = explode('=', (string)getenv('CS_URLCHECK_BASE'), 2);
  /* no proxy from the environment (http_proxy, https_proxy, all_proxy): a proxy resolves the name itself, past the pin */
  $base = [CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'unraid-chronostasis', CURLOPT_NOSIGNAL => true, CURLOPT_PROXY => '',
    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS];
  if (count($map) === 2 && $map[0] !== '' && strpos($url, $map[0]) === 0) {
    $h = curl_init($map[1] . substr($url, strlen($map[0])));
  } else {
    $port = (int)($u['port'] ?? (strtolower($u['scheme']) === 'https' ? 443 : 80));
    $h = curl_init($url);
    /* a name connects to the addresses checked here, not to a second DNS answer; an address is itself */
    if (!filter_var(trim($u['host'], '[]'), FILTER_VALIDATE_IP))
      $base[CURLOPT_RESOLVE] = [$u['host'] . ":$port:" . implode(',', array_map(fn($ip) => strpos($ip, ':') !== false ? "[$ip]" : $ip, $ips))];
  }
  curl_setopt_array($h, $opts + $base);
  return $h;
}
/* Where a 3xx answer points, as an absolute address, or '' (curl works it out from Location, relative ones too).
 * Tests only: an address on the CS_URLCHECK_BASE stand-in is the address it stands in for again. */
function cs_http_next($h, int $code): string {
  $n = $code >= 300 && $code < 400 ? (string)curl_getinfo($h, CURLINFO_REDIRECT_URL) : '';
  $map = explode('=', (string)getenv('CS_URLCHECK_BASE'), 2);
  return count($map) === 2 && $map[0] !== '' && $map[1] !== '' && strpos($n, $map[1]) === 0 ? $map[0] . substr($n, strlen($map[1])) : $n;
}
/* The HTTP status of each address, at most 6 at a time, HEAD only, at most CS_HTTP_HOPS redirects: [address => status],
 * CS_HTTP_LOCAL for one that is, or redirects to, a local address; no entry when there was no answer. */
function cs_http_status(array $urls): array {
  $mh = curl_multi_init(); $res = []; $active = [];
  $queue = array_map(fn($u) => [$u, $u, 0, null], array_values($urls));
  $add = function (array $q) use ($mh, &$active, &$res) {
    [$u, $orig, $hops, $end] = $q;
    $end = $end ?? microtime(true) + cs_http_time();
    if (($time = cs_http_left($end)) === null) return;
    $h = cs_http_handle($u, [CURLOPT_NOBODY => true] + $time);
    if (is_string($h)) { if ($h === 'local') $res[$orig] = CS_HTTP_LOCAL; return; }
    curl_multi_add_handle($mh, $h); $active[spl_object_id($h)] = [$h, $orig, $hops, $end];
  };
  do {
    while (count($active) < 6 && $queue) $add(array_shift($queue));
    curl_multi_exec($mh, $running);
    while (($i = curl_multi_info_read($mh)) !== false) {
      [$h, $orig, $hops, $end] = $active[spl_object_id($i['handle'])];
      $code = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE); $next = cs_http_next($h, $code);
      /* the next hop goes first in line: its time already runs */
      if ($next !== '' && $hops < CS_HTTP_HOPS) array_unshift($queue, [$next, $orig, $hops + 1, $end]);
      elseif ($code > 0) $res[$orig] = $code;
      curl_multi_remove_handle($mh, $h); unset($active[spl_object_id($h)]);
      if (PHP_VERSION_ID < 80000) curl_close($h);
    }
    if ($running) curl_multi_select($mh, 0.5);
  } while ($active || $queue);
  curl_multi_close($mh);
  return $res;
}
/* The body of each address (GET, at most $max bytes, status 200 only): ['files' => [address => body], 'local' =>
 * [address => true]] for one that is, or redirects to, a local address. */
function cs_http_files(array $urls, int $max): array {
  $out = ['files' => [], 'local' => []];
  foreach ($urls as $u) {
    for ($at = $u, $hops = 0, $end = microtime(true) + cs_http_time(); ; $hops++) {
      if (($time = cs_http_left($end)) === null) break;
      $h = cs_http_handle($at, $time + [CURLOPT_RETURNTRANSFER => true, CURLOPT_MAXFILESIZE => $max,
        CURLOPT_NOPROGRESS => false, CURLOPT_XFERINFOFUNCTION => fn($c, $total, $now) => ($total > $max || $now > $max) ? 1 : 0]);
      if (is_string($h)) { if ($h === 'local') $out['local'][$u] = true; break; }
      $body = curl_exec($h); $code = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE); $next = cs_http_next($h, $code);
      if (PHP_VERSION_ID < 80000) curl_close($h);
      if ($next !== '' && $hops < CS_HTTP_HOPS) { $at = $next; continue; }
      if (is_string($body) && $code === 200 && strlen($body) <= $max) $out['files'][$u] = $body;
      break;
    }
  }
  return $out;
}
