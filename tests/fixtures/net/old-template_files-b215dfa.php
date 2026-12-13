<?php
/* template_files() as it was at git b215dfa (scripts/check.php), kept for the control in tests/net-test.php. Not loaded by the plugin. */
function template_files(array $urls): array {
  if (getenv('CS_NO_URLCHECK') || !$urls) return [];
  $map = explode('=', (string)getenv('CS_URLCHECK_BASE'), 2);
  $out = [];
  foreach (array_slice(array_values(array_unique($urls)), 0, CS_REASON_MAX) as $u) {
    $h = curl_init(count($map) === 2 && $map[0] !== '' && strpos($u, $map[0]) === 0 ? $map[1] . substr($u, strlen($map[0])) : $u);
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 10,
      CURLOPT_USERAGENT => 'unraid-chronostasis', CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
      CURLOPT_MAXFILESIZE => 512 << 10, CURLOPT_NOPROGRESS => false,
      CURLOPT_XFERINFOFUNCTION => fn($c, $total, $now) => ($total > 512 << 10 || $now > 512 << 10) ? 1 : 0]);
    $body = curl_exec($h); $code = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
    if (PHP_VERSION_ID < 80000) curl_close($h);
    if (is_string($body) && $code === 200 && strlen($body) <= 512 << 10) $out[$u] = $body;
  }
  return $out;
}
