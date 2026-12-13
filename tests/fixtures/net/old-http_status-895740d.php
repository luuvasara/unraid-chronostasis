<?php
/* http_status() as it was at git 895740d (scripts/check.php), kept for the control in tests/net-test.php. Not loaded by the plugin. */
function http_status(array $urls): array {
  if (getenv('CS_NO_URLCHECK')) return [];
  $mh = curl_multi_init(); $res = []; $queue = array_values($urls); $active = [];
  /* tests only: CS_URLCHECK_BASE=from=to asks a local stand-in for addresses that start with "from" */
  $map = explode('=', (string)getenv('CS_URLCHECK_BASE'), 2);
  $add = function ($u) use ($mh, &$active, $map) {
    $h = curl_init(count($map) === 2 && $map[0] !== '' && strpos($u, $map[0]) === 0 ? $map[1] . substr($u, strlen($map[0])) : $u);
    curl_setopt_array($h, [CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 10,
      CURLOPT_USERAGENT => 'unraid-chronostasis', CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS]);
    curl_multi_add_handle($mh, $h); $active[(int)spl_object_id($h)] = [$h, $u];
  };
  do {
    while (count($active) < 6 && $queue) $add(array_shift($queue));
    curl_multi_exec($mh, $running);
    while (($i = curl_multi_info_read($mh)) !== false) {
      $h = $i['handle']; $id = (int)spl_object_id($h);
      $code = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
      if ($code > 0) $res[$active[$id][1]] = $code;
      curl_multi_remove_handle($mh, $h); curl_close($h); unset($active[$id]);
    }
    if ($running) curl_multi_select($mh, 0.5);
  } while ($active || $queue);
  curl_multi_close($mh);
  return $res;
}
