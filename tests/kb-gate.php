<?php
/* kb-gate.php KB.json [TODAY] - release gate for the knowledge base of the Plugins check. Exit 1 with one line per
 * problem. build.sh refuses to build when it fails; tests/unit.sh runs it with controls that must fail.
 *  - every source is public: each ref holds an https address; no local note cited by path
 *  - no entry is past its recheck date (TODAY, default today): the sources of a due entry are read again first
 *  - every entry has why, resolution, sources (ref + date), added and recheck
 *  - the list of Unraid's own files says which Unraid release it comes from */
[$_, $file, $today] = $argv + [null, null, date('Y-m-d')];
$raw = (string)@file_get_contents((string)$file);
$kb = json_decode($raw, true);
if (!is_array($kb)) { echo "kb-gate: cannot read $file\n"; exit(1); }
$bad = [];
// every string of the file, decoded (a JSON writer may escape the slashes of research\/...)
$raw = '';
$text = $kb; unset($text['stock']);   // Unraid's own file list is names of files, not citations
array_walk_recursive($text, function ($v) use (&$raw) { if (is_string($v)) $raw .= $v . "\n"; });
// a local note cited by path and line (notes/x.md:12) or a numbered local copy of a plugin ("plg 0230", 0230.plg)
// is no source a reader can open; addresses (https://...) are allowed
$local = '#(?<![\w/.:-])(?!https?:)[\w.-]+(?:/[\w.-]+)*\.(?:md|tsv|claims|txt|log)(?::\d+|\b)|\bplg [0-9]{4}\b|\b0[0-9]{3}\.plg\b#';
if (preg_match_all($local, $raw, $m))
  $bad[] = 'private reference(s) in the text: ' . implode(', ', array_slice(array_unique($m[0]), 0, 5));
$srcs = [];
foreach ($kb['classes'] ?? [] as $c => $x) foreach ($x['sources'] ?? [] as $s) $srcs[] = ["class $c", $s];
foreach ($kb['entries'] ?? [] as $e) {
  $id = $e['id'] ?? '?';
  foreach (['why', 'resolution', 'sources', 'added', 'recheck'] as $k) if (empty($e[$k])) $bad[] = "$id: no $k";
  if (!empty($e['recheck']) && $e['recheck'] < $today) $bad[] = "$id: past its recheck date {$e['recheck']} (today $today)";
  foreach ($e['sources'] ?? [] as $s) $srcs[] = [$id, $s];
}
foreach ($srcs as [$who, $s]) {
  if (!is_array($s) || !preg_match('#https://[^\s)]+#', (string)($s['ref'] ?? ''))) $bad[] = "$who: source without an https address: " . json_encode($s['ref'] ?? null);
  // a read date may be one day ahead of TODAY: the build clock can be in UTC while the date was written in local time
  if (!preg_match('/^\d{4}-\d\d-\d\d$/', (string)($s['date'] ?? '')) || ($s['date'] ?? '') > date('Y-m-d', strtotime("$today +1 day"))) $bad[] = "$who: source date " . json_encode($s['date'] ?? null);
}
if (!preg_match('/Unraid [0-9]+\.[0-9]+\.[0-9]+/', (string)($kb['stock']['about'] ?? ''))) $bad[] = 'stock.about does not name the Unraid release of the list';
foreach ($bad as $b) echo "kb-gate: $b\n";
exit($bad ? 1 : 0);
