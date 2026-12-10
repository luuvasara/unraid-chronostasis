<?php
/* unraid-chronostasis: compares saved Docker templates with the Community Applications feed. Pure functions, no I/O
 * except reading one template file. Values are shown only on your own server; they are never in reports or in anything you copy or paste.
 * This file takes only attributes from a <Config>, and a saved Default only as a hash, never for a Mask="true" field;
 * include/value.php gives the page one field's value on request.
 * Feed entries and template files are third-party data: cs_feed_app() and cs_read_template() check every value they
 * keep (lib.php: cs_text, cs_http_url, cs_template_text) and leave out what fails. */
require_once __DIR__ . '/lib.php';

function cs_url_norm(string $u): string {
  $u = trim($u);
  $u = preg_replace('~^http://~i', 'https://', $u);
  $u = preg_replace('~^https://raw\.github\.com/~i', 'https://raw.githubusercontent.com/', $u);
  $u = preg_replace('~^https://github\.com/([^/]+)/([^/]+)/(?:raw|blob)/~i', 'https://raw.githubusercontent.com/$1/$2/', $u);
  return str_replace('/refs/heads/', '/', $u);
}
/* owner/repo/path of a raw GitHub address, without the branch: master and main serve the same file after a rename */
function cs_url_key(string $u): string {
  $u = cs_url_norm($u);
  if (preg_match('~^https://raw\.githubusercontent\.com/([^/]+)/([^/]+)/[^/]+/(.+)$~i', $u, $m)) {
    return strtolower("$m[1]/$m[2]/$m[3]");
  }
  return strtolower($u);
}
function cs_repo_full(string $r): string {
  $r = strtolower(trim($r));
  $r = preg_replace('~@.*$~', '', $r);
  $r = preg_replace('~:[^/]+$~', '', $r);
  $r = preg_replace('~^(docker\.io|index\.docker\.io|registry\.hub\.docker\.com|registry-1\.docker\.io)/~', '', $r);
  return preg_replace('~^library/~', '', $r);
}
/* the image without its registry, to notice a move between registries */
function cs_repo_base(string $r): string {
  return preg_replace('~^(ghcr\.io|lscr\.io|quay\.io|gcr\.io|public\.ecr\.aws)/~', '', cs_repo_full($r));
}
/* Docker Template Fields turns a field off by saving Type="Disabled:Port". Unraid skips such a field when it builds
 * the docker command. It is the same field, kept on purpose, so it keys as its real type. A template can also say so
 * in the Name ("Disabled: X"). */
function cs_is_disabled(string $type, string $name = ''): bool {
  return stripos(trim($type), 'disabled:') === 0 || stripos(trim($name), 'disabled:') === 0;
}
function cs_real_type(string $type): string { return cs_is_disabled($type) ? substr(trim($type), 9) : $type; }
function cs_field_key(string $type, string $target, string $name, string $mode): string {
  $t = strtolower(cs_real_type($type));
  $tg = trim($target);
  if ($t === 'path') $tg = strlen($tg) > 1 ? rtrim($tg, '/') : $tg;
  if ($t === 'port') return 'port:' . $tg . '/' . (strtolower(trim($mode)) ?: 'tcp');
  if ($tg === '') return "$t:name:" . trim($name);
  return "$t:$tg";
}
function cs_field_label(string $type, string $target, string $name, string $mode): string {
  $tg = trim($target) !== '' ? trim($target) : trim($name);
  return strtolower(cs_real_type($type)) === 'port' ? $tg . '/' . (strtolower(trim($mode)) ?: 'tcp') : $tg;
}
function cs_is_container_net(string $network, string $extraParams): bool {
  return stripos($network, 'container:') === 0
      || preg_match('/--(?:net|network)(?:=|\s+)[\'"]?container:/', $extraParams) === 1;
}

/* A file's size and time, to notice a change. Not a hash: a report never holds anything derived from a value. */
function cs_stamp(string $file): string { clearstatcache(true, $file); return is_file($file) ? filemtime($file) . '-' . filesize($file) : ''; }
/* The tag or digest of an image, '' when none. */
function cs_image_tag(string $r): string {
  $r = trim($r);
  if (preg_match('/@(sha256:[0-9a-f]+)$/i', $r, $m)) return $m[1];
  return preg_match('~:([^/:]+)$~', $r, $m) ? $m[1] : '';
}
/* The saved image stays on a version of its own when it has a tag the template does not ask for. The comparison is then
 * with the current template, which may describe a newer version: the feed has no templates of earlier versions. */
function cs_pinned(string $saved, string $feed): string {
  $tag = cs_image_tag($saved);
  return $tag === '' || strtolower($tag) === 'latest' || $tag === cs_image_tag($feed) ? '' : $tag;
}
/* One saved template, identity only. Returns null when the file is not a template. */
function cs_read_template(string $file): ?array {
  $stamp = cs_stamp($file);  // before the read: a change during it leaves a stamp that no longer matches, never a new one on old fields
  $raw = cs_template_text($file);
  if ($raw === null) return null;
  $prev = libxml_use_internal_errors(true);
  $x = simplexml_load_string($raw, 'SimpleXMLElement', LIBXML_NONET);
  libxml_clear_errors(); libxml_use_internal_errors($prev);
  if (!$x || !isset($x->Name) || count($x->Config) > CS_MAX_FIELDS) return null;
  $fields = [];
  foreach ($x->Config as $c) {
    $a = $c->attributes();
    $type = cs_text((string)($a['Type'] ?? ''), 64); $target = cs_text((string)($a['Target'] ?? ''), 1024); $name = cs_text((string)($a['Name'] ?? ''), 256); $mode = cs_text((string)($a['Mode'] ?? ''), 64);
    $mask = strtolower((string)($a['Mask'] ?? '')) === 'true';
    $fields[cs_field_key($type, $target, $name, $mode)] = [
      'type' => cs_real_type($type), 'label' => cs_field_label($type, $target, $name, $mode), 'name' => $name,
      'required' => strtolower((string)($a['Required'] ?? '')) === 'true', 'mask' => $mask,
      'default' => $mask ? '' : sha1((string)($a['Default'] ?? '')), 'disabled' => cs_is_disabled($type, $name),
    ];
  }
  return [
    'name' => cs_text((string)$x->Name, 255), 'file' => basename($file), 'stamp' => $stamp, 'repository' => cs_text(trim((string)$x->Repository), 255), 'url' => cs_text(trim((string)$x->TemplateURL), 2048),
    'support' => cs_http_url((string)$x->Support), 'project' => cs_http_url((string)$x->Project),
    'containerNet' => cs_is_container_net((string)$x->Network, (string)$x->ExtraParams),
    'legacy' => (string)($x->attributes()['version'] ?? '') !== '2' && !isset($x->Config), 'fields' => $fields,
  ];
}

/* Limits for a Config attribute from the feed: characters, and whether tabs and new lines may stay. A field with a value
 * over its limit is left out whole: cutting a Target or Default would change what it is. */
const CS_FEED_ATTRS = ['Name' => [256, false], 'Target' => [1024, false], 'Default' => [8192, true], 'Mode' => [64, false],
  'Description' => [8192, true], 'Type' => [64, false], 'Display' => [32, false], 'Required' => [16, false], 'Mask' => [16, false]];
/* The checked attributes of each Config of a feed entry, or [] when it has none or too many. */
function cs_feed_configs(array $app): array {
  $c = $app['Config'] ?? [];
  if (!is_array($c)) return [];
  if (isset($c['@attributes'])) $c = [$c];
  if (count($c) > CS_MAX_FIELDS) return [];
  $out = [];
  foreach ($c as $i) {
    $a = is_array($i) ? ($i['@attributes'] ?? null) : null;
    if (!is_array($a)) continue;
    $r = [];
    foreach (CS_FEED_ATTRS as $k => [$max, $multi]) {
      $v = $a[$k] ?? '';
      if (!is_scalar($v) || is_bool($v)) $v = '';
      $v = (string)$v;
      if (strlen($v) > 4 * $max) continue 2;
      $t = cs_text($v, $max + 1, $multi);
      if ((function_exists('mb_strlen') ? mb_strlen($t, 'UTF-8') : strlen($t)) > $max) continue 2;
      $r[$k] = $t;
    }
    $out[] = $r;
  }
  return $out;
}
function cs_feed_fields(array $app): array {
  $out = [];
  foreach (cs_feed_configs($app) as $a) {
    $type = $a['Type']; $target = $a['Target']; $name = $a['Name']; $mode = $a['Mode'];
    $mask = strtolower((string)($a['Mask'] ?? '')) === 'true';
    $out[cs_field_key($type, $target, $name, $mode)] = [
      'type' => $type, 'label' => cs_field_label($type, $target, $name, $mode), 'name' => $name,
      'required' => strtolower((string)($a['Required'] ?? '')) === 'true', 'mask' => $mask,
      'default' => $mask ? '' : sha1($a['Default']), 'shownDefault' => $mask ? '' : $a['Default'],
      'noDefault' => trim($a['Default']) === '', 'disabled' => cs_is_disabled($type, $name),
    ];
  }
  return $out;
}

/* One app's template in the feed as the upgraded settings need it, field by field: public data, no value of yours. */
/* Unraid's Add Container form (7.4.0 checked) writes a field's default into an HTML attribute without escaping a double
 * quote, so a template default such as x" autofocus onfocus="... runs script when the form opens. The upgraded settings
 * open in that form, so a template field with a double quote in its default, name, target or flags never goes into them:
 * it is listed in 'quoted' and the Finish step says so. A double quote in a description becomes a single one. */
/* The field data of the last check (templates.json) for $report, or null when the two files are not from the same run:
 * the check writes templates.json first and report.json last, each with the run's generation, so a request between the
 * writes, or after a failed second write, never pairs new findings with the defaults and names of an earlier run. */
function cs_read_templates(array $report): ?array {
  $t = cs_read_json(cs_path('cache') . '/templates.json');
  $g = $report['generation'] ?? null;
  return is_string($g) && $g !== '' && ($t['generation'] ?? null) === $g && is_array($t['apps'] ?? null) ? $t['apps'] : null;
}
function cs_template_data(array $app): array {
  $f = []; $quoted = [];
  foreach (cs_feed_configs($app) as $r) {
    $k = cs_field_key($r['Type'], $r['Target'], $r['Name'], $r['Mode']);
    $r['Description'] = str_replace('"', "'", $r['Description']);
    foreach ($r as $v) if (strpos($v, '"') !== false) { $quoted[$k] = cs_field_label($r['Type'], $r['Target'], $r['Name'], $r['Mode']); continue 2; }
    $f[$k] = $r;
  }
  return ['webui' => cs_text($app['WebUI'] ?? '', 512), 'fields' => $f, 'quoted' => $quoted];
}

/* One container entry of the feed with only the keys this plugin reads, each checked; null when it has no valid image.
 * Links that are not http(s) are emptied; the moderator comment becomes plain text. */
function cs_feed_app($a): ?array {
  if (!is_array($a) || !empty($a['Plugin']) || !is_string($a['Repository'] ?? null)) return null;
  $img = trim($a['Repository']);
  if ($img === '' || strlen($img) > 255 || !preg_match('~^[A-Za-z0-9][A-Za-z0-9._/:@\-]*$~', $img)) return null;
  $out = ['Repository' => $img, 'Name' => cs_text($a['Name'] ?? '', 200), 'Repo' => cs_text($a['Repo'] ?? '', 200),
    'Support' => cs_http_url($a['Support'] ?? ''), 'Project' => cs_http_url($a['Project'] ?? ''), 'WebUI' => cs_text($a['WebUI'] ?? '', 512),
    'Deprecated' => !empty($a['Deprecated']) && $a['Deprecated'] !== 'false', 'Blacklist' => !empty($a['Blacklist']) && $a['Blacklist'] !== 'false',
    'Config' => array_map(fn($r) => ['@attributes' => $r], cs_feed_configs($a))];
  foreach (['TemplateURL', 'caTemplateURL'] as $k) if (($u = cs_http_url($a[$k] ?? '')) !== '') $out[$k] = $u;
  foreach (['ModeratorComment', 'CAComment'] as $k) {
    if (!is_string($a[$k] ?? null)) continue;
    /* tags out, entities decoded, and tags out again: &lt;script&gt; must not come back as markup */
    $t = cs_text(trim(strip_tags(html_entity_decode(strip_tags($a[$k]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 2000, true);
    if ($t !== '') $out[$k] = $t;
  }
  return $out;
}
function cs_index(array $feed): array {
  $idx = ['apps' => [], 'url' => [], 'full' => [], 'base' => []];
  foreach ((is_array($feed['applist'] ?? null) ? $feed['applist'] : []) as $a) {
    if (($a = cs_feed_app($a)) === null) continue;
    $i = count($idx['apps']);
    $idx['apps'][] = $a;
    foreach (['TemplateURL', 'caTemplateURL'] as $k) {
      if (is_string($a[$k] ?? null) && $a[$k] !== '') $idx['url'][cs_url_key($a[$k])][] = $i;
    }
    $idx['full'][cs_repo_full($a['Repository'])][] = $i;
    $idx['base'][cs_repo_base($a['Repository'])][] = $i;
  }
  foreach (['deprecated', 'blacklisted'] as $k) {
    $idx[$k] = [];
    foreach ((is_array($feed[$k] ?? null) ? $feed[$k] : []) as $img => $v) $idx[$k][(string)$img] = is_string($v) ? cs_text(strip_tags($v), 2000, true) : $v;
  }
  return $idx;
}

function cs_prefer(array $cands, array $idx, array $t): array {
  if (count($cands) < 2) return $cands;
  $s = array_values(array_filter($cands, function ($i) use ($idx, $t) {
    $a = $idx['apps'][$i];
    return ($t['support'] !== '' && ($a['Support'] ?? '') === $t['support']) || ($t['project'] !== '' && ($a['Project'] ?? '') === $t['project']);
  }));
  return $s ?: $cands;
}

/* Match order: template address, then the image, then the image under another registry. Several templates for one
 * image and nothing to tell them apart: no match, never the first one. */
function cs_match(array $t, array $idx): array {
  $url = strtolower($t['url']) === 'false' ? '' : $t['url'];
  if ($url !== '') {
    $c = $idx['url'][cs_url_key($url)] ?? [];
    if ($c) {
      $same = array_values(array_filter($c, fn($i) => cs_repo_base($idx['apps'][$i]['Repository']) === cs_repo_base($t['repository'])));
      return ['entry' => $idx['apps'][($same ?: $c)[0]], 'how' => 'address', 'confidence' => 'high', 'candidates' => count($c)];
    }
  }
  foreach ([['full', 'image', 'medium'], ['base', 'image on another registry', 'low']] as [$tbl, $how, $conf]) {
    $key = $tbl === 'full' ? cs_repo_full($t['repository']) : cs_repo_base($t['repository']);
    $c = cs_prefer($idx[$tbl][$key] ?? [], $idx, $t);
    if (count($c) === 1) return ['entry' => $idx['apps'][$c[0]], 'how' => $how, 'confidence' => $conf, 'candidates' => 1];
    if (count($c) > 1) return ['entry' => null, 'how' => 'several templates', 'confidence' => 'none', 'candidates' => count($c)];
  }
  return ['entry' => null, 'how' => 'not found', 'confidence' => 'none', 'candidates' => 0];
}

function cs_state_word($s): string { return in_array($s, ['ok', 'unavailable'], true) ? $s : 'unknown'; }

function cs_finding(string $kind, string $key, string $label, string $fp, array $extra = []): array {
  return ['kind' => $kind, 'key' => $key, 'label' => $label, 'fp' => substr(sha1($fp), 0, 12)] + $extra;
}

function cs_url_state(array $t, ?array $app, ?int $http): string {
  $u = strtolower($t['url']);
  if ($u === 'false') return 'false';
  if ($u === '') return 'missing';
  if ($http === 404 || $http === 410) return 'dead';
  if ($app !== null) {
    $k = cs_url_key($t['url']);
    foreach (['TemplateURL', 'caTemplateURL'] as $f) {
      if (is_string($app[$f] ?? null) && cs_url_key($app[$f]) === $k) return 'same';
    }
    return 'other';
  }
  return 'unknown';
}

/* The template field keeps its Name and Type but sits at another Target: template key => saved key. Each saved field
 * pairs once, first come first served. */
function cs_moved_fields(array $R, array $L): array {
  $out = [];
  foreach ($R as $k => $f) {
    if (isset($L[$k]) || !empty($f['disabled']) || trim($f['name']) === '') continue;
    foreach ($L as $lk => $l) {
      if (isset($R[$lk]) || !empty($l['disabled']) || in_array($lk, $out, true)) continue;
      if (strtolower($l['type']) === strtolower($f['type']) && strtolower(trim($l['name'])) === strtolower(trim($f['name']))) { $out[$k] = $lk; break; }
    }
  }
  return $out;
}
const CS_GUESS_MIN = 60;
function cs_name_part(string $s): string { return preg_replace('/[^A-Z0-9]/', '', strtoupper(preg_replace('~/(tcp|udp)$~i', '', $s))); }
/* How much a saved field looks like a template field of the same Type, 0 to 100. Spelling of the target first; the same
 * display Name or the same non-empty default count as evidence. similar_text is not symmetric, so the better way round. */
function cs_pair_score(array $new, array $saved): float {
  $a = cs_name_part($new['label']); $b = cs_name_part($saved['label']);
  similar_text($a, $b, $x); similar_text($b, $a, $y);
  $score = max($x, $y);
  if (trim($new['name']) !== '' && strtolower(trim($new['name'])) === strtolower(trim($saved['name']))) $score += 25;
  if (($new['default'] ?? '') !== '' && $new['default'] !== sha1('') && $new['default'] === ($saved['default'] ?? '')) $score += 15;
  return min(100.0, $score);
}
/* Why a pair was suggested, in one line. */
function cs_pair_reason(array $new, array $saved, ?array $same): string {
  if ($same !== null) return $saved['label'] . ' was in this template until ' . $same['date'] . ' and was replaced by ' . $new['label'] . ' in the same change.';
  $why = [];
  if (cs_pair_score(['label' => $new['label'], 'name' => '', 'default' => ''], ['label' => $saved['label'], 'name' => '', 'default' => '']) >= CS_GUESS_MIN) $why[] = 'similar name';
  if (trim($new['name']) !== '' && strtolower(trim($new['name'])) === strtolower(trim($saved['name']))) $why[] = 'same display name';
  if (($new['default'] ?? '') !== '' && $new['default'] !== sha1('') && $new['default'] === ($saved['default'] ?? '')) $why[] = 'same default';
  return 'Suggested because: ' . implode(', ', $why ?: ['the same type']) . '.';
}
/* Fills in, on the new and only-yours findings: cands, the other side's fields of the same Type, best first; guess, the
 * one suggested, or '' under CS_GUESS_MIN; reason, why. A field is suggested for one partner only, the best pairs first.
 * History, when there is any for this template, outranks everything: $hist = ['keys' => [field key => last seen],
 * 'pairs' => [['from' => field key, 'to' => field key, 'date' => when]]]. A pair replaced in one change is a rename; a
 * saved key the template once had is no longer the user's own (past). These are guesses: the user decides. */
function cs_pair_guesses(array $findings, array $R, array $L, array $moved, array $hist = []): array {
  $news = $yours = $pairs = [];
  foreach ($findings as $i => $f) {
    if ($f['kind'] === 'new') $news[$f['key']] = $i;
    if ($f['kind'] === 'yours') $yours[$f['key']] = $i;
  }
  $same = [];
  foreach (($hist['pairs'] ?? []) as $p) if (is_array($p)) $same[(string)($p['to'] ?? '') . '|' . (string)($p['from'] ?? '')] = ['date' => (string)($p['date'] ?? '')];
  $past = is_array($hist['keys'] ?? null) ? $hist['keys'] : [];
  foreach ($news as $nk => $i) foreach ($yours as $yk => $j) {
    if (strtolower($R[$nk]['type']) !== strtolower($L[$yk]['type'])) continue;
    $sure = ($moved[$nk] ?? null) === $yk;
    $base = cs_pair_score($R[$nk], $L[$yk]);
    $s = $same["$nk|$yk"] ?? null;
    $rank = ($s !== null ? 300 : 0) + (isset($past[$yk]) ? 200 : 0) + ($sure ? 101 : $base);
    $pairs[] = [$rank, $nk, $yk, $s !== null || $sure || $base >= CS_GUESS_MIN, $s];
  }
  usort($pairs, fn($p, $q) => $q[0] <=> $p[0]);
  foreach (array_merge($news, $yours) as $i) { $findings[$i]['cands'] = []; $findings[$i]['guess'] = ''; $findings[$i]['reason'] = ''; }
  foreach ($yours as $yk => $j) $findings[$j]['past'] = isset($past[$yk]) ? $findings[$j]['label'] . ' was in this template until ' . $past[$yk] . '.' : '';
  foreach ($pairs as [$rank, $nk, $yk, $ok, $s]) {
    $n = $news[$nk]; $y = $yours[$yk];
    if (($moved[$nk] ?? null) === $yk) { $findings[$n]['moved'] = $findings[$y]['label']; $findings[$y]['moved'] = $findings[$n]['label']; }
    $findings[$n]['cands'][] = $findings[$y]['label'];
    $findings[$y]['cands'][] = $findings[$n]['label'];
    if ($ok && $findings[$n]['guess'] === '' && $findings[$y]['guess'] === '') {
      $findings[$n]['guess'] = $findings[$y]['label'];
      $findings[$y]['guess'] = $findings[$n]['label'];
      $findings[$n]['reason'] = $findings[$y]['reason'] = cs_pair_reason($R[$nk], $L[$yk], $s);
    }
  }
  return $findings;
}
/* A field the template requires and fills in nothing for. Called for a field the saved copy does not have. */
function cs_required_gap(array $f): bool {
  return empty($f['disabled']) && $f['required'] && $f['noDefault'] && in_array(strtolower($f['type']), ['path', 'port', 'variable'], true);
}
/* What the summary and the walkthrough count. Field differences only with the warn mark (a required field with no
 * default, cs_required_gap) and the renamed variable; image, address and moderation findings always. */
function cs_to_check(array $f): bool {
  return !in_array($f['kind'], ['new', 'yours', 'required', 'default'], true) || !empty($f['warn']);
}

/* The two images of an image difference, old settings first, or [] when the images agree or there is no template.
 * scripts/check.php asks the registries about these only (include/registry.php). */
function cs_image_pair(array $t, array $idx): array {
  $app = cs_match($t, $idx)['entry'];
  if ($app === null || cs_repo_full((string)$app['Repository']) === cs_repo_full($t['repository'])) return [];
  return [$t['repository'], (string)$app['Repository']];
}

/* One application: everything that differs from its current template. $http: status of the saved address, or null.
 * $history: what is known about earlier versions, by template address key; see cs_pair_guesses. Optional.
 * $images: image => ok, unavailable or unknown, from include/registry.php. Optional; missing means unknown. */
function cs_app(array $t, array $idx, ?int $http, array $history = [], array $images = []): array {
  $m = cs_match($t, $idx);
  $app = $m['entry'];
  $r = ['name' => $t['name'], 'file' => $t['file'] ?? '', 'stamp' => $t['stamp'] ?? '', 'pinned' => $app ? cs_pinned($t['repository'], (string)$app['Repository']) : '', 'repository' => $t['repository'], 'how' => $m['how'], 'confidence' => $m['confidence'],
        'candidates' => $m['candidates'], 'support' => $t['support'], 'project' => $t['project'], 'containerNet' => $t['containerNet'],
        'source' => $app ? (string)($app['Repo'] ?? '') : '', 'findings' => [], 'disabledFields' => [], 'notApplicable' => [], 'moved' => [],
        'feedName' => $app ? (string)($app['Name'] ?? '') : '', 'feedImage' => $app ? (string)$app['Repository'] : '',
        'savedUrl' => $t['url'], 'feedUrl' => $app ? (string)($app['TemplateURL'] ?? $app['caTemplateURL'] ?? '') : ''];
  if ($app) {
    if ($r['support'] === '') $r['support'] = is_string($app['Support'] ?? null) ? $app['Support'] : '';
    if ($r['project'] === '') $r['project'] = is_string($app['Project'] ?? null) ? $app['Project'] : '';
  }
  $state = cs_url_state($t, $app, $http);
  $r['address'] = $state;
  $feedUrl = $app ? (string)($app['TemplateURL'] ?? $app['caTemplateURL'] ?? '') : '';
  if (in_array($state, ['dead', 'other', 'missing'], true) && ($app || $state === 'dead')) {
    $r['findings'][] = cs_finding('address', $state, $state, $state . $feedUrl, ['saved' => $t['url'], 'feed' => $feedUrl]);
  }
  $dep = $idx['deprecated'][$t['repository']] ?? $idx['deprecated'][cs_repo_full($t['repository'])] ?? null;
  $blk = $idx['blacklisted'][$t['repository']] ?? $idx['blacklisted'][cs_repo_full($t['repository'])] ?? null;
  if ($dep !== null || !empty($app['Deprecated'])) {
    $r['findings'][] = cs_finding('moderation', 'deprecated', 'Deprecated', 'deprecated', ['text' => is_string($dep) ? $dep : 'Marked deprecated in Community Applications']);
  }
  if ($blk !== null || !empty($app['Blacklist'])) {
    $r['findings'][] = cs_finding('moderation', 'blacklisted', 'Blacklisted', 'blacklisted', ['text' => is_string($blk) ? $blk : 'Blacklisted in Community Applications']);
  }
  foreach (['ModeratorComment', 'CAComment'] as $f) {
    if (is_string($app[$f] ?? null) && trim($app[$f]) !== '') {
      $txt = $app[$f];  /* plain text already: cs_feed_app() */
      $r['findings'][] = cs_finding('moderation', strtolower($f), 'Moderator comment', $txt, ['text' => $txt]);
    }
  }
  if ($app === null) return $r;
  if (cs_repo_full((string)$app['Repository']) !== cs_repo_full($t['repository'])) {
    $r['findings'][] = cs_finding('image', 'repository', (string)$app['Repository'], (string)$app['Repository'], ['saved' => $t['repository'],
      'savedState' => cs_state_word($images[$t['repository']] ?? ''), 'templateState' => cs_state_word($images[(string)$app['Repository']] ?? '')]);
  }
  $R = cs_feed_fields($app);
  if (!$R) { $r['how'] .= ', the feed has no field list'; return $r; }
  if ($t['legacy']) { $r['how'] .= ', old template format'; return $r; }
  $L = $t['fields'];
  $na = fn($f) => $t['containerNet'] && strtolower($f['type']) === 'port';
  /* Same Name and Type at another Target. A Path, Port or Device: the template author moved it, and the Target is a
     location the user may have chosen, so it is no finding and nothing changes it; the app lists it once, for reference.
     A Variable: the Target is the setting name the app reads, so it is a rename, one finding, and the value can move. */
  $moved = cs_moved_fields($R, $L);
  $r['moved'] = [];
  $renamedVar = [];
  foreach ($moved as $rk => $lk) {
    if (strtolower($R[$rk]['type']) === 'variable') { $renamedVar[$rk] = $lk; continue; }
    /* a Device with no Target in the template is one the user fills in: nothing moved, so no line either */
    if (strpos($rk, 'device:name:') !== 0 && $R[$rk]['label'] !== $L[$lk]['label'])
      $r['moved'][] = ['name' => $R[$rk]['name'], 'type' => $R[$rk]['type'], 'saved' => $L[$lk]['label'], 'template' => $R[$rk]['label']];
  }
  /* a dismissed field returns when the template's field list changes */
  $state = array_keys($R); sort($state);
  $renamed = array_values($moved);
  foreach ($R as $k => $f) {
    if (isset($L[$k])) continue;
    if (isset($renamedVar[$k])) {
      $lk = $renamedVar[$k]; $from = $L[$lk]['label'];
      $r['findings'][] = cs_finding('renamed', $k, $f['label'], "$from>" . $f['label'], ['type' => $f['type'], 'name' => $f['name'], 'from' => $from, 'fromKey' => $lk, 'mask' => $f['mask'] || $L[$lk]['mask']]);
      continue;
    }
    if (isset($moved[$k])) continue;
    if ($na($f)) { $r['notApplicable'][] = $f['label']; continue; }
    $r['findings'][] = cs_finding('new', $k, $f['label'], $f['default'] . (int)$f['required'],
      ['type' => $f['type'], 'name' => $f['name'], 'required' => $f['required'], 'default' => $f['shownDefault'],
       'warn' => cs_required_gap($f), 'mask' => $f['mask']]);
  }
  foreach ($L as $k => $f) {
    if (!empty($f['disabled'])) { $r['disabledFields'][] = $f['label']; continue; }
    if (isset($R[$k]) || in_array($k, $renamed, true)) continue;
    if ($na($f)) { $r['notApplicable'][] = $f['label']; continue; }
    $r['findings'][] = cs_finding('yours', $k, $f['label'], 'yours|' . implode(',', $state), ['type' => $f['type'], 'name' => $f['name'], 'mask' => $f['mask']]);
  }
  $h = $feedUrl !== '' ? ($history[cs_url_key($feedUrl)] ?? []) : [];
  $r['findings'] = cs_pair_guesses($r['findings'], $R, $L, [], is_array($h) ? $h : []);
  foreach ($R as $k => $f) {
    if (!isset($L[$k]) || $na($f)) continue;
    $l = $L[$k];
    if (!empty($l['disabled'])) continue;
    /* Paths are left out: Unraid rewrites their default to the local appdata location.
       A saved copy with no default says nothing about what it was based on, so it is not compared. */
    $otherDefault = strtolower($f['type']) !== 'path' && !$f['mask'] && !$l['mask'] && $l['default'] !== sha1('') && $f['default'] !== $l['default'];
    /* one field is one row: a default that changed along with the required flag goes in the same finding */
    if ($f['required'] !== $l['required']) {
      $r['findings'][] = cs_finding('required', $k, $f['label'], (int)$f['required'] . ($otherDefault ? $f['default'] : ''), ['type' => $f['type'], 'required' => $f['required'], 'mask' => $f['mask'] || $l['mask']]
        + ($otherDefault ? ['default' => $f['shownDefault'], 'defaultChanged' => true] : []));
    } elseif ($otherDefault) {
      $r['findings'][] = cs_finding('default', $k, $f['label'], $f['default'], ['type' => $f['type'], 'default' => $f['shownDefault'], 'mask' => false]);
    }
  }
  return $r;
}

/* The settings of CA Auto Update Applications, when it is installed. It recreates a container from its saved template,
 * so the image moves on while the template stays. No schedule set means nothing runs, whatever the rest says. */
function cs_auto_updated(array $s, string $name): bool {
  $freq = (string)($s['cron']['dockerCronFrequency'] ?? 'disabled');
  if ($freq === '' || $freq === 'disabled') return false;
  return ($s['global']['dockerUpdateAll'] ?? '') === 'yes' || !empty($s['containers'][$name]['name']);
}

/* The commit history of a template on GitHub: when and how it changed, for correlation. */
function cs_history_url(string $u): string {
  $u = cs_url_norm($u);
  if (preg_match('~^https://raw\.githubusercontent\.com/([^/]+)/([^/]+)/([^/]+)/(.+)$~i', $u, $m)) {
    return "https://github.com/$m[1]/$m[2]/commits/$m[3]/$m[4]";
  }
  return '';
}

/* Why one finding is shown. Says what differs and what could explain it; never that the user's copy is wrong. */
function cs_diagnosis(array $a, array $f): string {
  $count = function (string $k) use ($a) { return count(array_filter($a['findings'], fn($x) => $x['kind'] === $k)); };
  switch ($f['kind']) {
    case 'new':
      $t = 'The template has this field and old settings do not. It may be a new option, or a new name for a field you already have.';
      if ($count('yours')) $t .= ' This app also has ' . $count('yours') . ' field(s) only in old settings: compare them.';
      if (!empty($f['warn'])) $t .= ' The template marks it as required and gives no default, so it may be waiting for a path or value from you. You may also have set this up another way.';
      elseif (!empty($f['required'])) $t .= ' The template marks it as required.';
      return $t;
    case 'renamed':
      return 'The template has this variable under the same name, with a new target. For a variable the target is the setting name the app reads, so an app that now reads ' . $f['label'] . ' no longer sees your value under ' . $f['from'] . '. Old settings can be the newer side: the template history shows when it changed.';
    case 'yours':
      return 'Old settings have this field and the template does not. You may have added it, the template may have renamed or dropped it, or old settings may be newer than the template.';
    case 'required':
      return 'The field exists on both sides, but the template now treats it differently. Unraid only uses this flag in the edit form.';
    case 'default':
      return "The template default differs from the default in old settings. Your value is not affected.";
    case 'image':
      if (($f['savedState'] ?? '') === 'unavailable' && ($f['templateState'] ?? '') === 'ok') return 'The image in old settings can\'t be pulled any more and the template\'s image can: the template names where this app is published now.';
      if (($f['templateState'] ?? '') === 'unavailable' && ($f['savedState'] ?? '') === 'ok') return 'The template still names an image that can\'t be pulled any more, and the image in old settings can: old settings are the current side here.';
      return 'Old settings and the template name different images. It can be the same app on another registry, or another build: check the Project link before changing anything.';
    case 'address':
      if ($f['key'] === 'dead') return 'The address in old settings answers 404. Unraid does not use this address at run time, so nothing breaks, but it no longer shows where the template lives.';
      if ($f['key'] === 'other') return 'Community Applications lists another address for this app. The template may have moved, or this may be a different author\'s template for the same image.';
      return 'Old settings have no template address, so it can only be matched by its image.';
    case 'moderation':
      return 'This comes from the Community Applications moderators.';
  }
  return '';
}

/* Hide what the user dismissed, until the template changes that item (the fingerprint no longer matches). */
function cs_apply_dismissed(array $report, array $dismissed): array {
  $counts = ['apps' => 0, 'differ' => 0, 'unmatched' => 0, 'dismissed' => 0, 'issues' => 0, 'issueApps' => 0, 'others' => 0, 'otherApps' => 0];
  foreach (($report['apps'] ?? []) as $i => $a) {
    $keep = []; $hid = [];
    foreach ($a['findings'] as $f) {
      // a renamed finding is a pair: the saved key belongs to its identity, so an answer given for one pair is never applied to another
      $id = substr(sha1($a['name'] . '|' . $f['kind'] . '|' . $f['key'] . ($f['kind'] === 'renamed' ? '|' . ($f['fromKey'] ?? '') : '')), 0, 16);
      $f['id'] = $id;
      $f['why'] = cs_diagnosis($a, $f);
      $f['check'] = cs_to_check($f);
      if (($dismissed[$id]['fp'] ?? null) === $f['fp']) $hid[] = $f; else $keep[] = $f;
    }
    $report['apps'][$i]['findings'] = $keep;
    $report['apps'][$i]['dismissed'] = $hid;
    $report['apps'][$i]['history'] = cs_history_url((string)($a['feedUrl'] ?: $a['savedUrl'] ?? ''));
    $counts['apps']++;
    $counts['dismissed'] += count($hid);
    if ($keep) $counts['differ']++;
    $issues = count(array_filter($keep, fn($f) => $f['check']));
    $counts['issues'] += $issues;
    $counts['others'] += count($keep) - $issues;
    if ($issues) $counts['issueApps']++;
    if (count($keep) > $issues) $counts['otherApps']++;
    if ($a['confidence'] === 'none') $counts['unmatched']++;
  }
  /* What is to check first, and in there what could change with nobody watching; the sort keeps the name order inside
     each group. Apps with only other differences come after them. */
  $apps = $report['apps'] ?? [];
  $top = fn($a) => array_filter($a['findings'], fn($f) => $f['check']) || $a['confidence'] === 'none';
  $auto = fn($a) => !empty($a['autoUpdated']) && $top($a);
  $counts['autoDiffer'] = count(array_filter($apps, $auto));
  $rank = fn($a) => ((int)$top($a)) + (int)$auto($a);
  usort($apps, fn($a, $b) => $rank($b) <=> $rank($a));
  $report['apps'] = $apps;
  $report['counts'] = $counts;
  return $report;
}
