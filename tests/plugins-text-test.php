<?php
/* plugins-text-test.php - two promises of the Plugins tab (2026.12.12), offline, on example data only.
 *
 * 1. Text names other parts of the page only by what the page shows. A user read "see the runtime findings" and could
 *    not find them: "runtime" is the class key, the page shows that class as the tag "Shared command". Checked on the
 *    knowledge base texts a finding shows (why, example, what to do, undo; entries and classes) and on what a scan of
 *    an example server writes (titles, facts, notes):
 *    - no class key used as a name ("runtime findings", "the sysdir finding"), no finding or entry id as a reference
 *    - "see ..." that points at the page, and any "... finding(s)", names an on-screen label: a tag (CC_CLASS), a
 *      heading of a finding or of the page, or a check of "What is checked"
 *    - no position ("shown above", "findings below"): findings are sorted by importance, so another finding is not
 *      reliably above or below; a part of the same finding is named by its heading ("under What was found")
 *    - every class has a tag, every detector a note can name has a check label of "What is checked"
 *    Each rule first runs on a control text that must fail it.
 * 2. Every short name in a listing carries its full path: a scan of an example server (perl modules of a plugin's
 *    package, package records, /boot/extra, modprobe.d, .cron and .cfg files) rendered as the page draws it; every
 *    shortened path and package name is a focusable name whose title and tooltip are the full absolute path.
 *    And the requirement of a deprecated plugin says what it brings, whether this server has it and from where, and
 *    links to the Shared command finding about it.
 * Run: php tests/plugins-text-test.php (writes only under tests/.work/plugins-text). */
$HERE = dirname(__DIR__);
$P = "$HERE/src/usr/local/emhttp/plugins/unraid-chronostasis";
require "$P/include/plugins.php";
require_once "$P/include/conflicts.php";
$fail = 0;
$ok = function (string $m) { echo "ok   $m\n"; };
$bad = function (string $m) use (&$fail) { echo "FAIL $m\n"; $fail = 1; };
$t = fn(bool $c, string $m) => $c ? $ok($m) : $bad($m);

/* ---------- 1. references by on-screen label ---------- */

$labels = array_merge(array_values(CC_CLASS), array_column(CC_CHECKS, 0), ['What was found', 'Why it matters', 'What to do',
  'To undo', 'Sources', 'Related findings', 'Notes from the check', 'What is checked', 'Also found by Fix Common Problems', 'Finding id']);
$hasLabel = function (string $s) use ($labels): bool { foreach ($labels as $l) if (stripos($s, $l) !== false) return true; return false; };
$kb = json_decode((string)file_get_contents("$P/include/conflicts-kb.json"), true);
$ids = array_column($kb['entries'], 'id');
/* The problems of one text, as short strings; [] = fine. */
$problems = function (string $s) use ($hasLabel, $ids): array {
  $out = [];
  foreach (array_keys(CC_CLASS) as $k)
    if (preg_match('/\b' . $k . 's?\s+(findings?|class|check|tag)\b|[\'"]' . $k . '[\'"]/i', $s, $m)) $out[] = "class key as a name: \"$m[0]\"";
  // keys that are no English word in this text at all
  if (preg_match('/\b(runtime|sysdir)s?\b/i', $s, $m)) $out[] = "class key \"$m[0]\"";
  if (preg_match('/\b(?:finding|entry|see)\s+(' . implode('|', array_map(fn($i) => preg_quote($i, '/'), $ids)) . ')\b/', $s, $m)) $out[] = "id as a reference: \"$m[0]\"";
  foreach (preg_split('/(?<=[.;!?])\s+/', $s) as $sent) {
    if (preg_match_all('/\bsee\s+([^.;:()]+)/i', $sent, $mm))
      foreach ($mm[1] as $obj) if (preg_match('/\b(findings?|section|tab|page|list|line|above|below|heading)\b/i', $obj) && !$hasLabel($obj)) $out[] = "\"see $obj\" names no on-screen label";
    if (preg_match_all('/\b(\w+)\s+findings?\b/i', $sent, $mm))
      foreach ($mm[1] as $w) if (!in_array(strtolower($w), ['the', 'a', 'this', 'that', 'each', 'no', 'any', 'one', 'other', 'related', 'its', 'new'], true) && !$hasLabel($sent)) $out[] = "\"$w finding\" in \"$sent\" names no on-screen label";
    if (preg_match('/\b(?:shown|named|listed|note|comment|line|order|finding|findings)\s+(?:above|below)\b|\((?:above|below)\)/i', $sent, $m)) $out[] = "position without a label: \"$m[0]\"";
  }
  return $out;
};
// controls: each rule must catch its own defect, and a labelled reference must pass
foreach (['Any provider works; see the runtime findings.' => 'see the runtime findings', 'Check the sysdir finding first.' => 'sysdir',
          'Note which plugin provides it (shown above).' => 'shown above', 'See finding python3-missing.' => 'id',
          'While the folders are root-only (no folder finding on this page), nothing to do.' => 'folder finding',
          'The \'feed\' class lists it.' => 'quoted key'] as $c => $what)
  $t((bool)$problems($c), "control: the rules catch a $what reference");
$t(!$problems('Check what depends on it (the findings tagged Shared command) before removing it; see Related findings.'), 'control: a reference by tag and heading passes');
$t(!$problems('Read the note; act only if it describes something you see. Check Settings, Scheduler, Mover to see which one runs.'), 'control: "see" as a plain verb passes');

$texts = [];
foreach ($kb['classes'] as $c => $x) foreach (['why', 'example', 'undo'] as $f) if (!empty($x[$f])) $texts["class $c $f"] = $x[$f];
foreach ($kb['classes'] as $c => $x) foreach ($x['resolution'] ?? [] as $i => $r) $texts["class $c resolution $i"] = $r;
foreach ($kb['entries'] as $e) {
  foreach (['title', 'why', 'example', 'undo'] as $f) if (!empty($e[$f])) $texts["{$e['id']} $f"] = $e[$f];
  foreach ($e['resolution'] ?? [] as $i => $r) $texts["{$e['id']} resolution $i"] = $r;
}
$found = [];
foreach ($texts as $where => $s) foreach ($problems((string)$s) as $p) $found[] = "$where: $p";
$t(!$found, 'knowledge base: no class key, id or unlabelled position in ' . count($texts) . ' texts a finding shows' . ($found ? ":\n     " . implode("\n     ", $found) : ''));
$t(!$problems(implode(' ', array_map(fn($c) => $c[1] . ' ' . $c[2], CC_CHECKS))), 'What is checked: no class key or unlabelled reference');
$classes = array_unique(array_merge(array_column($kb['entries'], 'class'), array_keys($kb['classes'])));
preg_match_all("/->add\\('([a-z]+)'/", (string)file_get_contents("$P/include/conflicts.php"), $m);
$miss = array_diff(array_unique(array_merge($classes, $m[1])), array_keys(CC_CLASS));
$t(!$miss, 'every class of the knowledge base and the scanner has a tag on the page' . ($miss ? ': ' . implode(', ', $miss) : ''));
$miss = array_diff(CcScan::CHECK_LABEL, array_column(CC_CHECKS, 0));
$t(!$miss, 'a stopped detector is named by a check of "What is checked"' . ($miss ? ': ' . implode(', ', $miss) : ''));

/* ---------- 2. an example server: full paths, and a requirement made concrete ---------- */

$W = "$HERE/tests/.work/plugins-text";
exec('rm -rf ' . escapeshellarg($W));
$mk = function (string $root, string $path, string $body = '') { @mkdir(dirname("$root$path"), 0777, true); file_put_contents("$root$path", $body); };
$plg = fn(string $n, string $url = '') => "<?xml version='1.0'?>\n<PLUGIN name=\"$n\" author=\"example\" version=\"2026.12.01\" pluginURL=\"$url\">\n</PLUGIN>\n";
$rec = fn(string $loc, array $files) => "PACKAGE NAME: x\nPACKAGE LOCATION: $loc\nFILE LIST:\n./\n" . implode("\n", array_map(fn($f) => ltrim($f, '/'), $files)) . "\n";
$DT = 'https://raw.githubusercontent.com/example/disk-talkers/main/disk.talkers.plg';
$feed = ['applist' => [
  ['Plugin' => true, 'Name' => 'Disk Talkers', 'Author' => 'example', 'PluginURL' => $DT, 'Requires' => 'Python 3 for UNRAID (6.11+)'],
  ['Plugin' => true, 'Name' => 'Python 3 for UNRAID', 'Author' => 'example', 'PluginURL' => 'https://raw.githubusercontent.com/example/python/main/plugin/dwpython.plg', 'Deprecated' => true],
  ['Plugin' => true, 'Name' => 'Python Toolkit', 'Author' => 'example', 'PluginURL' => 'https://raw.githubusercontent.com/example/toolkit/main/python.toolkit.plg'],
]];
/* An example server: Disk Talkers (asks for Python 3 for UNRAID), an SNMP plugin whose package carries perl modules
 * built for perl 5.40 on perl 5.44, a /boot/extra package, two modprobe.d files with options for one module, two
 * plugins on one port and one start minute; with $py, a cache plugin whose package brings python3. */
$server = function (string $root, bool $py) use ($mk, $plg, $rec, $DT, $feed) {
  $mk($root, '/etc/unraid-version', "version=\"7.4.1\"\n");
  $mk($root, '/tmp/fix.common.problems/templates.json', json_encode($feed));
  $mk($root, '/var/log/plugins/disk.talkers.plg', $plg('disk.talkers', $DT));
  $mk($root, '/var/log/plugins/example.snmp.plg', $plg('example.snmp'));
  $mk($root, '/var/log/plugins/example.alpha.plg', $plg('example.alpha'));
  $mk($root, '/var/log/plugins/example.beta.plg', $plg('example.beta'));
  $mk($root, '/var/lib/pkgtools/packages/perl-5.44.0-x86_64-1', $rec('', ['/usr/bin/perl']));
  $so = ['/usr/lib64/perl5/vendor_perl/auto/NetSNMP/ASN/ASN.so', '/usr/lib64/perl5/vendor_perl/auto/SNMP/SNMP.so'];
  foreach ($so as $f) $mk($root, $f, "\x7fELF example\x00v5.40.0\x00end");
  $mk($root, '/var/lib/pkgtools/packages/net-snmp-5.9.4-x86_64-1', $rec('/boot/config/plugins/example.snmp/net-snmp-5.9.4-x86_64-1.txz', array_merge(['/usr/sbin/snmpd'], $so)));
  $mk($root, '/boot/extra/example-tool-1.0-x86_64-1.txz', 'x');
  $mk($root, '/boot/config/modprobe.d/example-a.conf', "options example_nic aspm=0\n");
  $mk($root, '/boot/config/modprobe.d/example-b.conf', "options example_nic aspm=1\n");
  $mk($root, '/boot/config/plugins/example.alpha/example.alpha.cfg', "WEB_PORT=\"8080\"\n");
  $mk($root, '/boot/config/plugins/example.beta/example.beta.cfg', "PORT=8080\n");
  $mk($root, '/boot/config/plugins/example.alpha/alpha.cron', "0 3 * * * /usr/local/bin/example-alpha\n");
  $mk($root, '/boot/config/plugins/example.beta/beta.cron', "0 3 * * * /usr/local/bin/example-beta\n");
  if ($py) {
    $mk($root, '/var/log/plugins/cache-mover.plg', $plg('cache-mover'));
    $mk($root, '/usr/bin/python3', "#!example\n");
    $mk($root, '/var/lib/pkgtools/packages/python3-3.12.8-x86_64-1', $rec('/boot/config/plugins/cache-mover/python3-3.12.8-x86_64-1.txz', ['/usr/bin/python3']));
  }
  // file times: the flash check counts recent writes; these are example files, not writes of a running plugin
  exec('find ' . escapeshellarg("$root/boot") . ' -type f -exec touch -d "3 days ago" {} +');
};
$now = time();
$byKey = fn(array $r) => array_column($r['findings'], null, 'key');

foreach (['nopy' => false, 'py' => true] as $name => $py) {
  $root = "$W/$name";
  $server($root, $py);
  $r = (new CcScan($root, null, $now))->run();
  $f = $byKey($r);
  $html = cc_render($r, ['running' => false, 'error' => ''], (string)($kb['updated'] ?? ''), $now);
  file_put_contents("$W/$name.html", $html);

  // every short name the listings show carries its full path
  $px = $f['perlxs-net-snmp-5.9.4-x86_64-1'] ?? null;
  $t($px !== null, "$name: the perl module finding is there");
  if ($px) {
    $t(in_array('NetSNMP/ASN/ASN.so (built for perl 5.40)', $px['facts'], true), "$name: a perl module is shown from its folder under auto/");
    $all = array_merge(...array_values($px['paths'] ?? [[]]));
    $t(($all['NetSNMP/ASN/ASN.so'] ?? '') === '/usr/lib64/perl5/vendor_perl/auto/NetSNMP/ASN/ASN.so', "$name: its full path comes from the package record");
    $t(($all['its package record'] ?? '') === '/var/lib/pkgtools/packages/perl-5.44.0-x86_64-1', "$name: \"its package record\" names the record's path");
    $t(($all['net-snmp-5.9.4-x86_64-1'] ?? '') === '/var/lib/pkgtools/packages/net-snmp-5.9.4-x86_64-1', "$name: the package name names its record");
  }
  // in the page: each focusable name has its full path as title and as the text of the tooltip it is described by
  $d = new DOMDocument();
  @$d->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
  $x = new DOMXPath($d);
  $refs = $x->query('//span[@class="cc-pathref"]');
  $wrong = [];
  foreach ($refs as $s) {
    $title = $s->getAttribute('title');
    $tip = $d->getElementById($s->getAttribute('aria-describedby'));
    if ($title === '' || $title[0] !== '/' || $s->getAttribute('tabindex') !== '0' || !$tip || $tip->getAttribute('role') !== 'tooltip' || $tip->textContent !== $title)
      $wrong[] = $s->textContent;
  }
  $t($refs->length >= 8 && !$wrong, "$name: " . $refs->length . ' short names, each focusable, with its full path as title and tooltip' . ($wrong ? ': ' . implode(', ', $wrong) : ''));
  // and no short name is left without one: a relative path with a file ending, a package name, "its package record"
  $left = [];
  foreach ($x->query('//div[contains(@class,"cc-in")]/ul[1]/li') as $li) {
    $plain = '';
    foreach ($li->childNodes as $c) if (!($c instanceof DOMElement && in_array($c->getAttribute('class'), ['cc-pathref', 'cc-pathtip'], true))) $plain .= $c->textContent;
    if (preg_match_all('~(?<![\w./-])(?:(?:[\w.+-]+/)*[\w.+-]+\.(?:so|t[gx]z|conf|cfg|cron|plg)\b|[a-z][\w.+]*(?:-[\w.+]+)*-[0-9][\w.+]*-(?:x86_64|noarch|i[3-6]86)-\d+\w*|its package record)~', $plain, $mm))
      foreach ($mm[0] as $s) $left[] = $s;
  }
  $t(!$left, "$name: no shortened path or package name without its full path" . ($left ? ': ' . implode(', ', array_unique($left)) : ''));
  // the listings that shorten names: each gets its full paths
  foreach (['boot-extra' => '/boot/extra/example-tool-1.0-x86_64-1.txz', 'opt-example_nic' => '/boot/config/modprobe.d/example-a.conf',
            'port-8080' => '/boot/config/plugins/example.alpha/example.alpha.cfg', 'cron-03:00 * * *' => '/boot/config/plugins/example.alpha/alpha.cron'] as $k => $want) {
    $all = isset($f[$k]) ? array_merge(...array_values($f[$k]['paths'] ?? [[]])) : [];
    $t(in_array($want, $all, true), "$name: $k lists its files with their full paths");
  }
  // the scan's own texts: titles, facts and notes name the page's labels, not keys
  $p = [];
  foreach ($r['findings'] as $g) foreach (array_merge([$g['title']], $g['facts']) as $s) foreach ($problems((string)$s) as $q) $p[] = "{$g['key']}: $q";
  foreach ($r['notes'] as $s) foreach ($problems((string)$s) as $q) $p[] = "note: $q";
  $t(!$p, "$name: titles, facts and notes of the scan name no key" . ($p ? ":\n     " . implode("\n     ", $p) : ''));

  // the requirement of a deprecated plugin, made concrete
  $rq = $f['disk.talkers-requires-deprecated'] ?? null;
  $t($rq !== null, "$name: Disk Talkers' requirement of a deprecated plugin is a finding");
  if (!$rq) continue;
  $facts = implode("\n", $rq['facts']);
  $t(str_contains($facts, 'Python 3 for UNRAID is asked for its command python3'), "$name: it names what is required in plain words (python3)");
  $rel = $rq['related'] ?? [];
  if ($py) {
    $t(str_contains($facts, 'python3 3.12.8 is on this server now: /usr/bin/python3, from the plugin cache-mover (package python3-3.12.8-x86_64-1)'), 'py: python3 is here, its version and the plugin it comes from');
    $t($rel === ['python3-side-effect'] && isset($f['python3-side-effect']), 'py: it links the Shared command finding about python3 (' . implode(', ', $rel) . ')');
  } else {
    $t(str_contains($facts, 'no python3 on this server now'), 'nopy: it says this server has no python3');
    $t(str_contains($facts, 'python3 comes today with: Python Toolkit by example') && str_contains($facts, 'as listed in /tmp/fix.common.problems/templates.json'), 'nopy: it says what brings python3 today, and where that is read');
    $t(!str_contains($facts, 'Python 3 for UNRAID by'), 'nopy: the deprecated plugin is not offered as what brings it today');
    $t($rel === ['python3-missing'], 'nopy: it links the Shared command finding "python3 is missing" (' . implode(', ', $rel) . ')');
  }
  // the link in the page: by the finding's title and tag, to an anchor that is there
  $a = $x->query('//ul[@class="cc-rel"]/li/a[@class="cc-jump"]');
  $okLink = $a->length >= 1;
  foreach ($a as $l) { $tgt = $d->getElementById(substr($l->getAttribute('href'), 1)); if (!$tgt || $tgt->nodeName !== 'details') $okLink = false; }
  $t($okLink && str_contains($html, '(Shared command, '), "$name: Related findings links to the finding by its title and its tag Shared command, at an anchor on the page");
  $t(!preg_match('/runtime findings?/i', $html), "$name: the page never says \"runtime findings\"");
}
// Copy report: a finding without an entry of its own carries its tag, not its class key
$s = cc_share_text(['list' => [], 'kbUpdated' => '2026-12-12', 'time' => '2026-12-12T10:00:00+02:00', 'findings' => [['severity' => 'info', 'shareKey' => 'smart-several', 'class' => 'smart']]], '2026.12.12a', '7.4.1');
$t(str_contains($s, '- For reference: smart-several (Disk polling)'), 'Copy report: names a finding by its tag (Disk polling), not its class key');
$t(!preg_match('~/(usr|var|boot)/~', $s), 'Copy report: no path added');
exit($fail);
