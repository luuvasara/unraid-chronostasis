<?php
/* Regenerates the "stock" lists in conflicts-kb.json from an unraid/webgui checkout (release gate, DESIGN.md
 * section 4): every file Unraid ships under /usr/local/emhttp/plugins/<its own folders>, /usr/local/sbin and
 * /etc/rc.d. Exact files, not whole folders: plugins put their own hook files into Unraid's folders
 * (dynamix.plugin.manager/post-hooks/CA_postHook), and those are not Unraid's.
 * Usage: php gen-stock.php WEBGUI_DIR KB_JSON TAG   (TAG = the webgui tag of the newest stable Unraid release, e.g.
 * 7.4.1; rewrites KB_JSON in place) */
[$_, $wg, $kbFile, $tag] = $argv + [null, null, null, null];
if (!$wg || !$kbFile || !preg_match('/^\d+\.\d+\.\d+$/', (string)$tag)) { fwrite(STDERR, "usage: php gen-stock.php WEBGUI_DIR KB_JSON TAG\n"); exit(2); }
$ref = escapeshellarg("refs/tags/$tag");
$head = trim((string)shell_exec('git -C ' . escapeshellarg($wg) . " log -1 --format=%H_%cs $ref^{commit}"));
$ls = shell_exec('git -C ' . escapeshellarg($wg) . " ls-tree -r --name-only $ref^{commit} emhttp/plugins sbin etc/rc.d");
if (!$head || !$ls) { fwrite(STDERR, "not a webgui git checkout: $wg\n"); exit(1); }
[$rev, $date] = explode('_', $head);
$dirs = []; $emhttp = []; $files = [];
foreach (explode("\n", trim($ls)) as $p) {
  if (preg_match('#^emhttp/plugins/([^/]+)/(.+)$#', $p, $m)) { $dirs[$m[1]] = true; $emhttp[] = "$m[1]/$m[2]"; }
  elseif (preg_match('#^sbin/(.+)$#', $p, $m)) $files[] = "/usr/local/sbin/$m[1]";
  elseif (preg_match('#^etc/rc\.d/(.+)$#', $p, $m)) $files[] = "/etc/rc.d/$m[1]";
}
$kb = json_decode((string)file_get_contents($kbFile), true);
if (!is_array($kb)) { fwrite(STDERR, "cannot read $kbFile\n"); exit(1); }
$kb['stock']['about'] = "Unraid's own files of Unraid $tag, from unraid/webgui tag $tag, commit $rev ($date), https://github.com/unraid/webgui/tree/$rev: emhttp_files = every file under emhttp/plugins/<emhttp_dirs> (installed as /usr/local/emhttp/plugins/), files = sbin/* (installed as /usr/local/sbin) and etc/rc.d/* (installed as /etc/rc.d). Regenerate per Unraid release with tests/conflicts/gen-stock.php. flash_dirs: Unraid's own settings folders on the flash drive (webgui etc/rc.d/rc.local:59-60).";
$d = array_keys($dirs); sort($d, SORT_STRING); $kb['stock']['emhttp_dirs'] = $d;
sort($emhttp); sort($files);
$kb['stock']['files'] = $files;
$kb['stock']['emhttp_files'] = $emhttp;
$out = json_encode($kb, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
// the knowledge base is kept with one space per level
$out = preg_replace_callback('/^((?:    )+)/m', fn($m) => str_repeat(' ', strlen($m[1]) / 4), $out);
file_put_contents($kbFile, $out . "\n");
echo "stock: " . count($dirs) . " folders, " . count($emhttp) . " web files, " . count($files) . " sbin/rc.d files from tag $tag ($rev)\n";
