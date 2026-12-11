<?php
/* unraid-chronostasis: can an image still be pulled? Asked only for the two images of an image difference (old settings
 * and template), anonymously, the way `docker pull` asks a registry, and kept for 6 hours.
 *   ok           the registry serves the image (HTTP 200).
 *   unavailable  the registry refuses it: no such tag (404 MANIFEST_UNKNOWN), or access denied to an anonymous client
 *                (401 on Docker Hub, 403 on ghcr.io and lscr.io) while this server has no login stored for that registry.
 *                Registries answer a removed image and a private one the same way, so this never says "deleted".
 *   unknown      anything else: no answer, a timeout, 429, a server error, a redirect, a host that is not public,
 *                a token service on another host than the registry's own, or a stored login (a private image is
 *                then expected to be refused to an anonymous client). */
require_once __DIR__ . '/lib.php';

const CS_REG_TTL = 21600;       // seconds a stored answer is used
const CS_REG_TIMEOUT = 5;       // seconds per request
const CS_REG_BUDGET = 60;       // seconds for all the images of one check
const CS_REG_ACCEPT = 'Accept: application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.docker.distribution.manifest.v2+json, application/vnd.oci.image.manifest.v1+json';

/* Docker's own reading of an image reference: the first part is a registry when it has a dot or a colon or is
 * "localhost"; otherwise Docker Hub, with library/ for a one-word name. No tag means latest; a @sha256 digest wins.
 * Returns [host for display, API host, path, reference] or null for something that is no image reference. */
function cs_image_ref(string $image): ?array {
  $image = trim($image);
  if ($image === '' || strlen($image) > 512 || preg_match('/[^A-Za-z0-9._\-\/:@]/', $image)) return null;
  $ref = 'latest';
  if (($at = strpos($image, '@')) !== false) {
    $ref = substr($image, $at + 1); $image = substr($image, 0, $at);
    if (!preg_match('/^sha256:[a-f0-9]{64}$/', $ref)) return null;  /* a digest is lower case */
  }
  $parts = explode('/', $image);  /* names are lower case for Docker; the tag keeps its case */
  $host = 'docker.io';
  if (count($parts) > 1 && (strpbrk($parts[0], '.:') !== false || $parts[0] === 'localhost')) $host = array_shift($parts);
  $last = array_pop($parts);
  if (($c = strrpos($last, ':')) !== false) {
    if ($ref === 'latest') $ref = substr($last, $c + 1);
    $last = substr($last, 0, $c);
  }
  $parts[] = $last;
  $host = strtolower($host); $parts = array_map('strtolower', $parts);
  if (in_array($host, ['docker.io', 'index.docker.io', 'registry-1.docker.io', 'registry.hub.docker.com'], true)) {
    $host = 'docker.io';
    if (count($parts) === 1) array_unshift($parts, 'library');
  }
  $path = implode('/', $parts);
  if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.\-]{0,127}$/', $ref) && strpos($ref, 'sha256:') !== 0) return null;
  if (!preg_match('~^[a-z0-9]+(?:(?:[._]|__|-+|/)[a-z0-9]+)*$~', $path)) return null;
  return [$host, $host === 'docker.io' ? 'registry-1.docker.io' : $host, $path, $ref];
}

/* The registries this server has a login for, as display hosts. A credential store or helper for all registries
 * counts as a login everywhere: Chronostasis cannot see which ones it holds. */
function cs_registry_logins(): array {
  $cfg = cs_read_json(getenv('CS_DOCKERCFG') ?: '/root/.docker/config.json');
  if (is_string($cfg['credsStore'] ?? null) && $cfg['credsStore'] !== '') return ['*'];
  $out = [];
  foreach (array_merge(array_keys((array)($cfg['auths'] ?? [])), array_keys((array)($cfg['credHelpers'] ?? []))) as $k) {
    $h = strtolower(preg_replace('~^https?://~i', '', (string)$k));
    $h = explode('/', $h)[0];
    if (in_array($h, ['index.docker.io', 'registry-1.docker.io', 'registry.hub.docker.com'], true)) $h = 'docker.io';
    if ($h !== '') $out[] = $h;
  }
  return $out;
}

/* The token service a registry may send a client to: the registry itself, or its known auth host. Any other host in
 * a WWW-Authenticate realm is not followed, so a registry answer cannot make this server fetch another address. */
const CS_REG_REALMS = ['registry-1.docker.io' => ['auth.docker.io'], 'lscr.io' => ['ghcr.io'], 'ghcr.io' => ['ghcr.io'], 'quay.io' => ['quay.io']];
function cs_realm_ok(string $api, string $realm): bool {
  $p = parse_url($realm);
  if (!is_array($p) || strtolower($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass'])) return false;
  $host = strtolower(($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : ''));
  return $host !== '' && ($host === strtolower($api) || in_array($host, CS_REG_REALMS[strtolower($api)] ?? [], true));
}
/* Public addresses of a host, or [] when it has none or any address is private, loopback, link-local or reserved:
 * a registry check never reaches into the local network. $resolve exists for the tests. */
function cs_public_ips(string $host, ?callable $resolve = null): array {
  $host = trim($host, '[]');
  $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (($resolve ?? fn($h) => @gethostbynamel($h) ?: [])($host));
  if (!$ips) return [];
  foreach ($ips as $ip) {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return [];
  }
  return array_values($ips);
}

/* One HTTPS GET to a public address: [status, headers (lower-case names), body]; status 0 when there was no answer or
 * the host is not public. Redirects are not followed (a 3xx counts as no clear answer), and curl connects to the
 * address that was checked, so a second DNS answer cannot point it elsewhere. $timeout is in seconds, at most
 * CS_REG_TIMEOUT: the check's budget hands the last request only the time that is left. */
function cs_registry_get(string $url, array $headers = [], float $timeout = CS_REG_TIMEOUT): array {
  $ms = max(1, (int)(min($timeout, CS_REG_TIMEOUT) * 1000));
  $u = parse_url($url);
  if (!is_array($u) || strtolower($u['scheme'] ?? '') !== 'https' || ($u['host'] ?? '') === '') return [0, [], ''];
  $ips = cs_public_ips($u['host']);
  if (!$ips) return [0, [], ''];
  $port = (int)($u['port'] ?? 443);
  $h = curl_init($url); $head = []; $body = '';
  curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_RESOLVE => [trim($u['host'], '[]') . ":$port:" . $ips[0]],
    CURLOPT_CONNECTTIMEOUT_MS => $ms, CURLOPT_TIMEOUT_MS => $ms, CURLOPT_NOSIGNAL => true, CURLOPT_USERAGENT => 'unraid-chronostasis',
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => $headers,
    CURLOPT_MAXFILESIZE => 1 << 20, CURLOPT_NOPROGRESS => false,
    CURLOPT_XFERINFOFUNCTION => fn($c, $total, $now) => ($total > (1 << 20) || $now > (1 << 20)) ? 1 : 0,
    CURLOPT_HEADERFUNCTION => function ($c, string $l) use (&$head): int {
      if (($p = strpos($l, ':')) !== false) $head[strtolower(trim(substr($l, 0, $p)))] = trim(substr($l, $p + 1));
      return strlen($l);
    }]);
  $r = curl_exec($h); $code = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
  if (PHP_VERSION_ID < 80000) curl_close($h);
  return [$r === false ? 0 : $code, $head, is_string($r) ? $r : ''];
}

/* The state of one image, asked through $get (cs_registry_get, or a stub in the tests). With $deadline (microtime) each
 * request gets only the time left until then. */
function cs_image_state(string $image, array $logins, ?callable $get = null, ?float $deadline = null): string {
  $ask = $get ?? 'cs_registry_get';
  $get = function (string $url, array $headers) use ($ask, $deadline): array {
    $left = $deadline === null ? (float)CS_REG_TIMEOUT : min((float)CS_REG_TIMEOUT, $deadline - microtime(true));
    return $left > 0 ? $ask($url, $headers, $left) : [0, [], ''];
  };
  $ref = cs_image_ref($image);
  if ($ref === null) return 'unknown';
  [$host, $api, $path, $tag] = $ref;
  $login = in_array('*', $logins, true) || in_array($host, $logins, true);
  $url = "https://$api/v2/$path/manifests/$tag";
  [$code, $head, $body] = $get($url, [CS_REG_ACCEPT]);
  if ($code === 401 && preg_match('/^bearer\s+(.*)$/i', $head['www-authenticate'] ?? '', $m)) {
    preg_match_all('/(\w+)="([^"]*)"/', $m[1], $kv, PREG_SET_ORDER);
    $p = []; foreach ($kv as $x) $p[strtolower($x[1])] = $x[2];
    $realm = cs_http_url($p['realm'] ?? '');
    if ($realm === '' || !cs_realm_ok($api, $realm)) return 'unknown';
    $q = http_build_query(array_filter(['service' => $p['service'] ?? '', 'scope' => "repository:$path:pull"], 'strlen'));
    [$tc, , $tb] = $get($realm . (strpos($realm, '?') === false ? '?' : '&') . $q, []);
    if ($tc === 401 || $tc === 403) return $login ? 'unknown' : 'unavailable';
    $tok = json_decode($tb, true);
    $tok = is_array($tok) ? (string)($tok['token'] ?? $tok['access_token'] ?? '') : '';
    if ($tc !== 200 || $tok === '' || preg_match('/[^\x21-\x7E]/', $tok)) return 'unknown';
    [$code, $head, $body] = $get($url, [CS_REG_ACCEPT, "Authorization: Bearer $tok"]);
  }
  if ($code === 200) return 'ok';
  if ($code === 404 && preg_match('/"code"\s*:\s*"(MANIFEST_UNKNOWN|NAME_UNKNOWN)"/', $body)) return 'unavailable';
  if ($code === 401 || $code === 403) return $login ? 'unknown' : 'unavailable';
  return 'unknown';
}

/* States of several images, from the 6-hour store where possible. One check asks for at most $budget seconds in all
 * (an image takes up to 15 s, a registry outage would otherwise keep Check now busy for as many times as there are
 * images); the last image asked gets only the time that is left. An image not reached, or cut short, gets 'unknown'
 * and is not stored, so the next check asks for it. The name lookup of a registry host is not in the budget (PHP has
 * no time limit for it). $now, $get and $budget exist for the tests. */
function cs_image_states(array $images, ?callable $get = null, ?int $now = null, float $budget = CS_REG_BUDGET): array {
  $now = $now ?? time();
  $deadline = microtime(true) + $budget;
  $file = cs_path('cache') . '/registry-state.json';
  $store = cs_read_json($file); $logins = null; $out = []; $changed = false; $skipped = [];
  foreach (array_unique(array_filter(array_map('strval', $images), 'strlen')) as $img) {
    $s = $store[$img] ?? null;
    if (is_array($s) && in_array($s['state'] ?? '', ['ok', 'unavailable', 'unknown'], true) && $now - (int)($s['at'] ?? 0) < CS_REG_TTL) { $out[$img] = $s['state']; continue; }
    if (microtime(true) >= $deadline) { $out[$img] = 'unknown'; $skipped[$img] = true; continue; }
    $logins = $logins ?? cs_registry_logins();
    $out[$img] = cs_image_state($img, $logins, $get, $deadline);
    // an unknown that the budget cut short is not an answer: not stored, asked again at the next check
    if ($out[$img] === 'unknown' && microtime(true) >= $deadline) { $skipped[$img] = true; continue; }
    $store[$img] = ['state' => $out[$img], 'at' => $now]; $changed = true;
  }
  if ($changed) {
    foreach ($store as $k => $s) if (!is_array($s) || $now - (int)($s['at'] ?? 0) >= CS_REG_TTL) unset($store[$k]);
    foreach ($out as $k => $v) if (!isset($skipped[$k])) $store[$k] = ['state' => $v, 'at' => $store[$k]['at'] ?? $now];
    cs_write_json($file, $store);
  }
  return $out;
}
