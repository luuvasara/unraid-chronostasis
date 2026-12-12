<?php
/* unraid-chronostasis: the Plugins tab. The report comes from scripts/conflicts.php (read-only scan, started by
 * Check now); this file draws it server-side, every value escaped, and builds the text for Copy report.
 * Nothing here changes the server. */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/share.php';

const CC_SEV = [
  'error' => ['Act now', 'can lose data or break the server'],
  'warning' => ['Check', 'something does not work as you expect'],
  'notice' => ['Good to know', 'works now, but a change such as a removal or an update can break it'],
  'info' => ['For reference', 'nothing to do unless you want to'],
];
const CC_CLASS = ['runtime' => 'Shared command', 'feed' => 'Apps status', 'retired' => 'Retired', 'overlap' => 'Overlap',
  'smart' => 'Disk polling', 'fuse' => 'Share layer', 'patch' => 'Changes Unraid files', 'files' => 'Same file',
  'modprobe' => 'Drivers', 'tweak' => 'Same setting', 'cron' => 'Schedule', 'flash' => 'Flash writes',
  'leftover' => 'Leftover', 'port' => 'Port', 'sysdir' => 'System folders'];
/* What the check looks at, each with the reason and an example: shown on the page, so "nothing found" says what was looked at. */
const CC_CHECKS = [
  ['Shared commands', 'which plugin brings python3, perl or node, and which plugins use it, and whether pip belongs to the python3 that runs. Removing the one that brings it breaks the others.', 'python3 comes with a cache plugin, and a disk plugin uses it.'],
  ['Apps status', 'what Community Applications says about each installed plugin: deprecated, blacklisted, not for this Unraid version, a missing requirement, a moderator note.', 'a deprecated plugin, with other maintainers\' versions listed as facts.'],
  ['Known pairs', 'plugins whose own authors or code say they should not run together (the knowledge base shipped with Chronostasis).', 'a plugin whose post says to turn Folder Caching off.'],
  ['Disk polling', 'how many plugins can ask drives for SMART data or the power state, besides Unraid.', 'two dashboards that both read SMART data.'],
  ['Share layers', 'file systems mounted over the user shares by a plugin.', 'a FUSE layer on /mnt/user.'],
  ['Unraid files changed by plugins', 'which plugins write to files Unraid ships, and whether a file is changed now.', 'a plugin that patches a Docker page file and keeps a .orig copy.'],
  ['Same file', 'two installed packages that own the same file.', 'two editions of one plugin.'],
  ['Unraid files in plugin packages', 'files Unraid ships that a plugin\'s package replaces, and such a file missing after the package was removed. Unraid lists no owner for most of its files, so a removal deletes them until a reboot.', 'a GPU plugin carrying its own amdgpu.ids.'],
  ['Shared packages', 'a package that two plugins bring, where removing the plugin of the copy in use takes it from the other one.', 'net-snmp from an SNMP plugin, used by a UPS plugin.'],
  ['Perl modules', 'compiled perl modules in a plugin\'s package that were built for another perl than this server\'s, so perl refuses to load them.', 'modules built for perl 5.40 on perl 5.44.'],
  ['System folders', 'owner and mode of /, /usr and other system folders, and plugin packages known to change them. sshd refuses key logins when they are not root-only.', 'a package that makes / owned by uid 1000.'],
  ['Drivers', 'driver settings in /boot/config/modprobe.d that two plugins share or set twice.', 'two Realtek driver plugins and one blacklist file.'],
  ['Same setting', 'two plugins that set the same system setting, with the values they set.', 'CPU governor set by two tweak plugins.'],
  ['Schedules', 'jobs of plugins that start at the same minute (through Timetable when it is installed).', 'two backups at 03:00.'],
  ['Flash writes', 'plugins that wrote to the flash drive in the hour before the check.', 'a plugin keeping a database on /boot.'],
  ['Leftovers', 'packages in /boot/extra, packages of plugins no longer installed, plugins Unraid did not install at boot.', 'a .plg in plugins-error.'],
  ['Ports', 'two plugins set to the same port in their settings.', 'two plugins on port 8080.'],
];

function cc_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/* The anchor of a finding, for links between findings ("Related findings"). */
function cc_anchor(string $key): string { return 'cc-f-' . substr(md5($key), 0, 12); }

/* A fact as HTML: every short name the check gave a full path for (a perl module under auto/, a package name and its
 * record, a file name in a listing) gets that path as its tooltip: the title for the mouse, and for the keyboard and
 * touch a focusable name whose tooltip (role=tooltip, WAI-ARIA APG tooltip pattern) shows while it has focus and is
 * its description for screen readers. Escape hides it (plugins.js). Everything else is escaped text. */
function cc_fact_html(string $text, array $paths, int &$n): string {
  $paths = array_filter($paths, fn($v, $k) => is_string($v) && $v !== '' && $v[0] === '/' && (string)$k !== '', ARRAY_FILTER_USE_BOTH);
  if (!$paths) return cc_h($text);
  $keys = array_map('strval', array_keys($paths));
  usort($keys, fn($a, $b) => strlen($b) <=> strlen($a));
  // a whole name only: not a piece of a longer path or name (ASN.so is not the end of /x/ASN.so or of ASN.so.1)
  $rx = '~(?<![\w./-])(' . implode('|', array_map(fn($k) => preg_quote($k, '~'), $keys)) . ')(?![\w/-]|\.\w)~u';
  $parts = preg_split($rx, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
  if ($parts === false) return cc_h($text);
  $out = '';
  foreach ($parts as $i => $p) {
    if ($i % 2 === 0) { $out .= cc_h($p); continue; }
    $full = (string)$paths[$p];
    $id = 'cc-p-' . (++$n);
    $out .= '<span class="cc-pathref" tabindex="0" title="' . cc_h($full) . '" aria-describedby="' . $id . '">' . cc_h($p) . '</span>'
      . '<span class="cc-pathtip" id="' . $id . '" role="tooltip">' . cc_h($full) . '</span>';
  }
  return $out;
}

/* The last report, or null. */
function cc_report(): ?array {
  $r = cs_read_json(cs_path('cache') . '/plugins.json');
  return isset($r['findings']) && is_array($r['findings']) ? $r : null;
}
/* Is a check running (its helper holds plugins.lock), and how did the last one end. */
function cc_state(): array {
  $run = cs_path('run');
  $running = cs_lock_held("$run/plugins.lock");
  $last = cs_read_json("$run/plugins-last.json");
  $err = '';
  if (!$running && isset($last['rc']) && (int)$last['rc'] !== 0)
    $err = 'The last check stopped (exit code ' . (int)$last['rc'] . '): ' . cs_text(trim((string)@file_get_contents("$run/plugins.err", false, null, 0, 2000)), 300);
  return ['running' => $running, 'error' => $err];
}
function cc_kb_updated(): string {
  $k = json_decode((string)@file_get_contents(__DIR__ . '/conflicts-kb.json'), true);
  return is_array($k) ? (string)($k['updated'] ?? '') : '';
}

/* A source line: a leading https address becomes a link, the rest is text. */
function cc_source(array $s): string {
  $ref = (string)($s['ref'] ?? '');
  $out = cc_h($ref);
  if (preg_match('#^(https://[^\s()<>"\']+)(.*)$#s', $ref, $m) && cs_http_url($m[1]) !== '')
    $out = '<a href="' . cc_h($m[1]) . '" target="_blank" rel="noopener noreferrer">' . cc_h($m[1]) . '</a>' . cc_h($m[2]);
  $out .= ' <span class="cs-muted">(read ' . cc_h($s['date'] ?? '') . ')</span>';
  if (!empty($s['quote'])) $out .= '<br><q>' . cc_h($s['quote']) . '</q>';
  return $out;
}

function cc_render(?array $r, array $state, string $kbNow, ?int $now = null): string {
  $now ??= (int)(getenv('CS_NOW') ?: time());   // times in the report are written out as of now (cs_fact), not as of the check; CS_NOW for the tests
  $age = $r ? cs_age((string)($r['time'] ?? ''), $now) : '';
  $old = $r && ($t = strtotime((string)($r['time'] ?? ''))) !== false && $now - $t > 86400;
  ob_start();
  $count = $r ? array_count_values(array_map(fn($f) => (string)($f['severity'] ?? ''), $r['findings'])) : [];
  $due = $r ? array_flip(array_map('strval', $r['kbDue'] ?? [])) : [];
  $byKey = [];
  if ($r) foreach ($r['findings'] as $f) if (is_array($f) && isset($f['key'])) $byKey[(string)$f['key']] = $f;
  $pathN = 0;
  ?>
<div class="cs cc" id="cc-root" data-base="/plugins/unraid-chronostasis">
  <p>Looks for plugins that get in each other's way, or in Unraid's: a command one plugin brings and others use, two
  plugins on one setting, changes to Unraid's own files, what Community Applications says about each plugin. Each
  finding says why it matters, what you can do, and where that comes from. The check is read-only: it changes nothing
  and wakes no disk. It runs only when you press Check now.</p>
  <div class="cs-bar">
    <div class="cs-status" id="cc-status" role="status">
<?php if ($state['running']): ?>
      <span class="cs-headline">Checking plugins...</span> <span class="cs-muted">This page updates when the check is done.</span>
<?php elseif ($r): ?>
      <span class="cs-headline"><?=count($r['findings']) ? count($r['findings']) . ' finding' . (count($r['findings']) === 1 ? '' : 's') : 'Nothing found'?></span>
      <span class="cs-muted">Checked <?=cc_h(date('Y-m-d H:i', strtotime((string)($r['time'] ?? '')) ?: 0))?><?=$age !== '' ? ' (' . cc_h($age) . ' ago)' : ''?> · <?=(int)($r['plugins'] ?? 0)?> plugins · Unraid <?=cc_h($r['unraid'] ?? '?')?> · knowledge base of <?=cc_h($r['kbUpdated'] ?? '?')?></span>
<?php else: ?>
      <span class="cs-headline">Not checked yet</span> <span class="cs-muted">Press Check now. It reads plugin files and the Community Applications list already on this server.</span>
<?php endif; ?>
    </div>
    <button type="button" id="cc-check" title="Reads the plugin files on this server and compares them. Changes nothing, wakes no disk."<?=$state['running'] ? ' disabled' : ''?>>Check now</button>
    <button type="button" id="cc-copy" title="Shows a text with plugin names, versions and finding ids, to paste in a support thread. Nothing is sent."<?=$r ? '' : ' disabled'?>>Copy report</button>
  </div>
<?php if ($state['error']): ?>
  <p class="cs-err" role="alert"><?=cc_h($state['error'])?></p>
<?php endif; ?>
  <div class="cc-share" id="cc-share" hidden>
    <p>Paste this wherever you ask for help, for example a plugin's support thread. It holds the names and versions of
    plugins listed in Community Applications, the Unraid and Chronostasis versions and the finding ids; no paths,
    settings or names of private plugins. The plugin sends nothing.</p>
    <textarea class="cs-share" id="cc-share-text" rows="12" readonly aria-label="Plugin check report to copy"></textarea>
    <p><button type="button" id="cc-share-copy" title="Copies the text above to the clipboard.">Copy</button> <span id="cc-share-msg" role="status"></span></p>
  </div>
<?php if ($r): ?>
<?php if ($old): ?>
  <p class="cc-note">This report is <?=cc_h($age)?> old. Schedules, files written to the flash drive and installed plugins may have changed since; press Check now to see them as they are.</p>
<?php endif; ?>
<?php if ((int)($r['schema'] ?? 1) < 2): ?>
  <p class="cc-note">This report was made by an earlier version of Chronostasis, which wrote times as they were at the check (ex. "54 min ago", "next Thu"). Press Check now for times that stay right.</p>
<?php endif; ?>
<?php if ($kbNow !== '' && ($r['kbUpdated'] ?? '') !== $kbNow): ?>
  <p class="cc-note">This report was made with the knowledge base of <?=cc_h($r['kbUpdated'] ?? '?')?>; this version of Chronostasis has the one of <?=cc_h($kbNow)?>. Press Check now for the current text.</p>
<?php endif; ?>
<?php if ($due): ?>
  <p class="cc-note">Knowledge base entries past the date by which they must be read again from their sources: <?=cc_h(implode(', ', array_keys($due)))?>. What they say may no longer hold; findings from them are marked.</p>
<?php endif; ?>
  <ul class="cc-sum" aria-label="Findings by importance">
<?php foreach (CC_SEV as $s => [$w, $why]): ?>
    <li class="cc-chip cc-sev-<?=$s?>"><b><?=(int)($count[$s] ?? 0)?></b> <?=cc_h($w)?> <span class="cs-muted">(<?=cc_h($why)?>)</span></li>
<?php endforeach; ?>
  </ul>
<?php if (!empty($r['fcpPointers'])): ?>
  <div class="cc-fcp" role="note">
    <h3>Also found by Fix Common Problems</h3>
    <p class="cs-muted">Fix Common Problems checks these itself, so they are not repeated here. Its results are under Tools, Fix Common Problems.</p>
    <ul><?php foreach ($r['fcpPointers'] as $x): if (!is_array($x)) continue; ?><li>Fix Common Problems checks this: <code><?=cc_h($x['check'] ?? '')?></code>, see its results<?=!empty($x['titles']) ? ' (here: ' . cc_h(implode('; ', array_map('strval', (array)$x['titles']))) . ')' : ''?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>
<?php if ($r['findings']): ?>
  <p class="cs-muted">Open a finding for what was found, why it matters, what to do and how to undo it. Nothing is changed for you: each step names the page or file where you make the change yourself.</p>
<?php else: ?>
  <p>Nothing found in the checks listed below.</p>
<?php endif; ?>
<?php foreach ($r['findings'] as $i => $f):
  $s = isset(CC_SEV[$f['severity'] ?? '']) ? $f['severity'] : 'info'; ?>
  <details class="cc-item cc-sev-<?=$s?>" id="<?=cc_anchor((string)($f['key'] ?? ''))?>"<?=$i === 0 ? ' open' : ''?>>
    <summary>
      <span class="cc-sev"><?=cc_h(CC_SEV[$s][0])?></span>
      <span class="cc-title"><?=cc_h($f['title'] ?? '')?></span>
      <span class="cs-tag"><?=cc_h(CC_CLASS[$f['class'] ?? ''] ?? 'Other')?></span>
<?php if (($f['fcp'] ?? '') === 'flags' && empty($f['fcpMissing'])): ?>
      <span class="cs-tag" title="Fix Common Problems reports this too; here you get why, what to do and what depends on it">also in Fix Common Problems</span>
<?php endif; ?>
<?php if (!empty($f['unverified'])): ?>
      <span class="cs-tag" title="This was seen in an older version of the plugin; the installed version has not been checked yet, so it may be fixed there">not yet checked in this version</span>
<?php endif; ?>
<?php if (!empty($f['kb']) && isset($due[$f['kb']])): ?>
      <span class="cs-tag cs-strong" title="The knowledge base entry behind this finding is past its recheck date">past recheck date</span>
<?php endif; ?>
    </summary>
    <div class="cc-in">
      <h3>What was found</h3>
      <ul><?php foreach (array_values($f['facts'] ?? []) as $j => $x): ?><li><?=cc_fact_html(cs_fact($x, $now), (array)($f['paths'][$j] ?? []), $pathN)?></li><?php endforeach; ?></ul>
<?php $rel = array_values(array_filter(array_map('strval', (array)($f['related'] ?? [])), fn($k) => isset($byKey[$k]) && $k !== ($f['key'] ?? ''))); ?>
<?php if ($rel): ?>
      <h3>Related findings</h3>
      <ul class="cc-rel"><?php foreach ($rel as $k): $g = $byKey[$k]; ?><li><a class="cc-jump" href="#<?=cc_anchor($k)?>"><?=cc_h($g['title'] ?? $k)?></a> <span class="cs-muted">(<?=cc_h(CC_CLASS[$g['class'] ?? ''] ?? 'Other')?>, <?=cc_h(CC_SEV[$g['severity'] ?? ''][0] ?? 'For reference')?>)</span></li><?php endforeach; ?></ul>
<?php endif; ?>
<?php if (!empty($f['why'])): ?>
      <h3>Why it matters</h3>
      <p><?=cc_h($f['why'])?></p>
<?php endif; ?>
<?php if (!empty($f['example'])): ?>
      <p class="cs-muted"><b>For example:</b> <?=cc_h($f['example'])?></p>
<?php endif; ?>
<?php if (!empty($f['resolution'])): ?>
      <h3>What to do</h3>
      <ol><?php foreach ($f['resolution'] as $x): ?><li><?=cc_h($x)?></li><?php endforeach; ?></ol>
<?php endif; ?>
<?php if (!empty($f['undo'])): ?>
      <p><b>To undo:</b> <?=cc_h($f['undo'])?></p>
<?php endif; ?>
<?php if (!empty($f['sources'])): ?>
      <h3>Sources</h3>
      <ul class="cc-src"><?php foreach ($f['sources'] as $x): if (is_array($x)): ?><li><?=cc_source($x)?></li><?php endif; endforeach; ?></ul>
<?php endif; ?>
      <p class="cs-muted cc-id">Finding id <?=cc_h($f['key'] ?? '')?><?=!empty($f['kb']) ? ' · knowledge base entry ' . cc_h($f['kb']) : ' · found by a general check, not a known pair'?></p>
    </div>
  </details>
<?php endforeach; ?>
<?php if (!empty($r['notes'])): ?>
  <details class="cc-notes"><summary>Notes from the check (<?=count($r['notes'])?>)</summary>
    <p class="cs-muted">What the check skipped or did not count, and why. None of these is a finding.</p>
    <ul><?php foreach ($r['notes'] as $n): ?><li><?=cc_h($n)?></li><?php endforeach; ?></ul>
  </details>
<?php endif; ?>
<?php endif; ?>
  <details class="cc-notes"<?=$r && !$r['findings'] ? ' open' : ''?>><summary>What is checked</summary>
    <p class="cs-muted">Every check reads files only: plugin files, package records, settings under /boot/config, /proc and /sys. Nothing under /mnt or /dev is opened and no program is run, so no disk spins up.</p>
    <ul><?php foreach (CC_CHECKS as [$t, $what, $ex]): ?><li><b><?=cc_h($t)?>:</b> <?=cc_h($what)?> <span class="cs-muted">For example: <?=cc_h($ex)?></span></li><?php endforeach; ?></ul>
  </details>
</div>
<?php
  return (string)ob_get_clean();
}

/* Copy report. Allow list: plugin names that are public (in the Community Applications feed or Lime Technology's),
 * their versions, the Chronostasis and Unraid versions, the knowledge base date and finding ids. A finding id that
 * names a private plugin, a path outside Unraid's own folders, an address or a host is replaced. */
function cc_share_text(?array $r, string $plugin, string $unraid): string {
  $ver = fn($v) => preg_match('/^[\w.+\-]{1,40}$/', (string)$v) ? (string)$v : '?';
  $L = ['Chronostasis plugin check', 'Chronostasis ' . $ver($plugin) . ', Unraid ' . $ver($unraid)];
  if (!$r || !isset($r['list'])) { $L[] = 'No check has run yet with this version: press Check now first.'; return implode("\n", $L); }
  $L[] = 'Knowledge base ' . $ver($r['kbUpdated'] ?? '') . ', checked ' . (preg_match('/^\d{4}-\d\d-\d\d/', (string)($r['time'] ?? ''), $m) ? $m[0] : '?');
  $private = []; $public = [];
  foreach (($r['list'] ?? []) as $p) {
    if (!is_array($p) || !is_string($p['name'] ?? null)) continue;
    if (!empty($p['public']) && preg_match('/^[\w.\-]{1,80}$/', $p['name'])) $public[$p['name']] = $ver($p['version'] ?? '');
    else $private[] = (string)$p['name'];
  }
  $safeKey = function (string $k) use ($private): string {
    if (!preg_match('~^[A-Za-z0-9._:/()\- ]{1,120}$~', $k) || !cs_safe_text($k)) return '(hidden)';
    if (preg_match('~/(mnt|boot|root|home)(/|$)~', $k)) return '(hidden)';
    foreach ($private as $n) if ($n !== '' && stripos($k, $n) !== false) return '(hidden)';
    return $k;
  };
  $L[] = '';
  $L[] = 'Findings: ' . count($r['findings']);
  foreach ($r['findings'] as $f) {
    $s = CC_SEV[$f['severity'] ?? ''][0] ?? 'For reference';
    $kb = preg_match('/^[a-z0-9.\-]{1,60}$/', (string)($f['kb'] ?? '')) ? (string)$f['kb'] : '';
    // a finding without an entry of its own is named by the tag the page shows (Shared command), not the class key
    $L[] = "- $s: " . $safeKey((string)($f['shareKey'] ?? '(hidden)')) . ($kb !== '' ? " (knowledge base $kb)" : ' (' . (CC_CLASS[$f['class'] ?? ''] ?? 'Other') . ')');
  }
  foreach (($r['fcpPointers'] ?? []) as $x)
    if (is_array($x) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,60}$/', (string)($x['check'] ?? ''))) $L[] = '- checked by Fix Common Problems: ' . $x['check'];
  $L[] = '';
  $L[] = 'Plugins: ' . count($public) . ($private ? ', plus ' . count($private) . ' not in Community Applications (not listed)' : '');
  foreach ($public as $n => $v) $L[] = "- $n $v";
  return implode("\n", $L);
}
