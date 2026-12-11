<?php
/* conflicts.php - the Plugins check of Chronostasis: plugin conflicts on this server, READ-ONLY.
 * usage: php conflicts.php [--json] [--out FILE] [--root DIR] [--only runtimes,feedStatus,...] [--kb FILE] [--now TIME]
 * Changes nothing on the server, runs no program, never touches /dev or /mnt: it cannot wake a disk. The one file it
 * writes is the report given with --out (the page uses /tmp/unraid-chronostasis/plugins.json, in RAM).
 * Exit 0 on a finished scan (the findings are the result); 1 when --out cannot be written; 2 on bad arguments. */
ini_set('memory_limit', '768M');   // the CA feed is about 23 MB of JSON, as in check.php
require_once dirname(__DIR__) . '/include/conflicts.php';
require_once dirname(__DIR__) . '/include/lib.php';

$o = getopt('', ['json', 'out:', 'root:', 'only:', 'kb:', 'now:']);
if ($o === false) exit(2);
$kb = isset($o['kb']) ? json_decode((string)file_get_contents($o['kb']), true) : null;
$scan = new CcScan($o['root'] ?? '', $kb, isset($o['now']) ? (int)$o['now'] : null);
$r = $scan->run(isset($o['only']) ? explode(',', $o['only']) : null);
if (isset($o['out'])) {
  $tmp = $o['out'] . '.' . getmypid();
  $ok = @file_put_contents($tmp, json_encode($r, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) !== false && @rename($tmp, $o['out']);
  if (!$ok) { @unlink($tmp); fwrite(STDERR, "could not write {$o['out']}\n"); exit(1); }
  exit(0);
}
if (isset($o['json'])) { echo json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), "\n"; exit(0); }
printf("Plugin conflicts: %d plugins, Unraid %s, knowledge base %s, %d findings\n", $r['plugins'], $r['unraid'] ?: '?', $r['kbUpdated'], count($r['findings']));
foreach ($r['findings'] as $f) {
  printf("\n%-7s [%s] %s\n", strtoupper($f['severity']), $f['class'], $f['title']);
  foreach ($f['facts'] as $x) echo "        - " . cs_fact($x, time()) . "\n";
  if ($f['kb']) echo "        knowledge base: {$f['kb']}\n";
}
foreach ($r['notes'] as $n) echo "\nnote: $n\n";
if ($r['kbDue']) echo "\nknowledge base entries past their recheck date: " . implode(', ', $r['kbDue']) . "\n";
