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
      /* the default the saved copy was written with, shown next to the template's on a Default differs card */
      'shownDefault' => $mask ? '' : cs_text((string)($a['Default'] ?? ''), 1024),
    ];
  }
  return [
    'name' => cs_text((string)$x->Name, 255), 'file' => basename($file), 'stamp' => $stamp, 'repository' => cs_text(trim((string)$x->Repository), 255), 'url' => cs_text(trim((string)$x->TemplateURL), 2048),
    'support' => cs_http_url((string)$x->Support), 'project' => cs_http_url((string)$x->Project),
    'containerNet' => cs_is_container_net((string)$x->Network, (string)$x->ExtraParams),
    /* new lines stay, so the comparison sees them and refuses (cs_split_args): the shell would end the command there */
    'extra' => cs_text(trim((string)$x->ExtraParams), 4096, true), 'post' => cs_text(trim((string)$x->PostArgs), 4096, true),
    'privileged' => strtolower(trim((string)$x->Privileged)) === 'true', 'network' => cs_text(strtolower(trim((string)$x->Network)), 64),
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
  $url = (string)($app['TemplateURL'] ?? $app['caTemplateURL'] ?? '');
  $f = []; $quoted = [];
  foreach (cs_feed_configs($app) as $r) {
    $k = cs_field_key($r['Type'], $r['Target'], $r['Name'], $r['Mode']);
    $r['Description'] = str_replace('"', "'", $r['Description']);
    foreach ($r as $v) if (strpos($v, '"') !== false) { $quoted[$k] = cs_field_label($r['Type'], $r['Target'], $r['Name'], $r['Mode']); continue 2; }
    $f[$k] = $r;
  }
  return ['webui' => cs_text($app['WebUI'] ?? '', 512), 'url' => $url, 'icon' => (string)($app['Icon'] ?? ''), 'fields' => $f, 'quoted' => $quoted];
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
  foreach (['TemplateURL', 'caTemplateURL', 'Registry', 'Icon'] as $k) if (($u = cs_http_url($a[$k] ?? '')) !== '') $out[$k] = $u;
  foreach (['ExtraParams', 'PostArgs'] as $k) if (is_string($a[$k] ?? null) && trim($a[$k]) !== '') $out[$k] = cs_text(trim($a[$k]), 4096, true);
  /* the feed says only whether the template has a <Changes> block; the check reads it from the template file (param reasons) */
  if (!empty($a['ChangeLogPresent']) && $a['ChangeLogPresent'] !== 'false') $out['ChangeLog'] = true;
  /* the template's own description, plain text, for the tooltip on its name */
  foreach (['Overview', 'Description'] as $k) {
    if (!is_string($a[$k] ?? null)) continue;
    /* a line break or block tag becomes a space before the tags go, also when it comes back from an entity (&lt;br&gt;) */
    $plain = fn(string $x) => strip_tags(preg_replace(['~<br\s*/?>|</?(p|div|li|ul|ol|h[1-6])\b[^>]*>~i', '/\[\/?[a-z]+[^\]]*\]/i'], ' ', $x));
    $t = cs_text(trim(preg_replace('/\s+/', ' ', $plain(html_entity_decode($plain($a[$k]), ENT_QUOTES | ENT_HTML5, 'UTF-8')))), 600);
    if ($t !== '') { $out['Overview'] = $t; break; }
  }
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
  if ($http === CS_HTTP_LOCAL) return 'local';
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
 * default, cs_required_gap) and the renamed variable; image and moderation findings always. The template address is
 * an other difference: Unraid keeps it with the settings but runs nothing from it (webgui DockerClient.php
 * updateUserTemplate() returns at once, and the form keeps the field hidden), so the app is not affected. */
function cs_to_check(array $f): bool {
  return !in_array($f['kind'], ['new', 'yours', 'required', 'default', 'address', 'param'], true) || !empty($f['warn']);
}
/* The registry part of an image name, '' for Docker Hub. */
function cs_repo_registry(string $r): string {
  $r = strtolower(trim($r));
  $first = explode('/', $r)[0];
  if (strpos($r, '/') === false || (strpos($first, '.') === false && strpos($first, ':') === false && $first !== 'localhost')) return '';
  return in_array($first, ['docker.io', 'index.docker.io', 'registry.hub.docker.com', 'registry-1.docker.io'], true) ? '' : $first;
}
/* Is the template at the current address the same author's, moved? The same image name (registry left out) and the same
 * GitHub account in both raw addresses, or the same support link. Returns the evidence and the differences in words. */
function cs_move_evidence(array $t, array $app): array {
  $ev = []; $diff = [];
  $mine = cs_repo_base($t['repository']); $theirs = cs_repo_base((string)$app['Repository']);
  if ($mine === $theirs) $ev[] = 'same image name, ' . $theirs; else $diff[] = 'another image: ' . $theirs . ' (yours: ' . $mine . ')';
  $o = [cs_url_owner($t['url']), cs_url_owner((string)($app['TemplateURL'] ?? $app['caTemplateURL'] ?? ''))];
  if ($o[0] !== '' && $o[0] === $o[1]) $ev[] = 'same GitHub account, ' . $o[1];
  elseif ($o[0] !== '' && $o[1] !== '') $diff[] = 'another GitHub account: ' . $o[1] . ' (yours: ' . $o[0] . ')';
  $sup = [rtrim(strtolower($t['support']), '/'), rtrim(strtolower((string)($app['Support'] ?? '')), '/')];
  if ($sup[0] !== '' && $sup[0] === $sup[1]) $ev[] = 'same support link';
  $same = $mine === $theirs && count($ev) > 1;
  return ['author' => $same ? 'same' : ($diff ? 'other' : ''), 'owner' => $same ? $o[1] : '', 'evidence' => $ev, 'differs' => $diff];
}
/* A moderator comment that names a setting is checked against old settings, ex. "This template is set up to run as
 * Privileged": does this container run Privileged? Only settings a comment can be mapped to with certainty: Privileged
 * (the Privileged field, or --privileged in Extra Parameters) and the host network (Network host, or --net=host / --network=host).
 * 'why' quotes the template description's own sentence on that setting; nothing is judged. */
function cs_moderation_setting(string $txt, array $t, array $app): array {
  $words = cs_param_list((string)($t['extra'] ?? '')) ?? [];
  $has = fn(string $k, ?string $v = null) => (bool)array_filter($words, fn($o) => $o['key'] === $k && ($v === null || $o['value'] === $v));
  if (preg_match('/\bprivileged\b/i', $txt)) { $set = 'Privileged'; $on = !empty($t['privileged']) || (bool)array_filter($words, fn($o) => $o['key'] === '--privileged' && !in_array(strtolower((string)$o['value']), ['false', '0'], true)); $re = '/privileg/i'; }
  elseif (preg_match('/\bhost network|network(ing)? (mode )?(of )?(the )?host\b|--net(work)?=host/i', $txt)) { $set = 'Host network'; $on = ($t['network'] ?? '') === 'host' || $has('--network', 'host'); $re = '/\bhost network|network.{0,20}\bhost\b/i'; }
  else return [];
  $why = '';
  foreach (preg_split('/(?<=[.!?])\s+/', (string)($app['Overview'] ?? '')) as $sentence) if (preg_match($re, $sentence)) { $why = cs_text($sentence, 300); break; }
  return ['setting' => $set, 'yours' => $on, 'tplWhy' => $why];
}
/* Extra Parameters and Post Arguments: one finding per option the template sets that old settings lack or set otherwise,
 * ex. --tmpfs=/run. Options are compared by name and value, in any order and spelling: --tmpfs=/run and --tmpfs /run are
 * the same option, -e and --env the same name. The template's words are in the finding; yours are not (the page asks for
 * them, include/value.php), as they can hold values such as -e PASSWORD=... An option only in old settings stays, with
 * no finding (cs_param_only lists their names). $where: extra (ExtraParams) or post (PostArgs).
 * Each finding says what an upgrade can do with it: action add (the words go at the end of yours), replace (the
 * template's words take the place of yours for that option) or '' with 'refused' saying why nothing is offered:
 * shell (your words use the shell for more than words, cs_split_args) or command (Post Arguments whose words that are
 * not options, the command the container runs, differ from the template's: options added to another command could
 * change what runs). Parameters of the template that use the shell are not compared at all (13 of 1971 templates with
 * parameters in the feed of 2026-12-13). */
const CS_PARAM_WHERE = ['extra' => ['param:', 'Extra Parameters', 'ExtraParams'], 'post' => ['post:', 'Post Arguments', 'PostArgs']];
/* Docker's own words on some options the templates set, with the page they come from. Shown with a finding for that option. */
const CS_PARAM_NOTES = [
  '--tmpfs' => ['Docker mounts an empty folder in memory at this path. It is removed when the container stops, so the folder is empty at every start; what is written there counts against the container\'s memory limit.', 'https://docs.docker.com/engine/storage/tmpfs/'],
  '--restart' => ['The restart policy: whether, and when, Docker starts the container again after it exits.', 'https://docs.docker.com/reference/cli/docker/container/run/'],
  '--init' => ['Runs an init process as the first process in the container, which forwards signals and reaps zombie processes.', 'https://docs.docker.com/reference/cli/docker/container/run/'],
  '--shm-size' => ['The size of /dev/shm, the shared memory folder of the container.', 'https://docs.docker.com/reference/cli/docker/container/run/'],
];
/* options whose value may go on with ":" and the mount's own options (Docker run reference: --tmpfs, --volume, --device) */
const CS_PARAM_OWN_OPTS = ['--tmpfs', '--volume', '--device'];
function cs_param_name(string $key): string { return explode(' ', $key, 2)[0]; }
/* the value an option is compared by: a flag written as --init=true is the flag */
function cs_param_value(array $o) { return $o['value'] === 'true' && in_array(cs_param_name($o['key']), CS_PARAM_FLAGS, true) ? null : $o['value']; }
function cs_param_findings(string $saved, string $tpl, string $where = 'extra'): array {
  [$pre, $label] = CS_PARAM_WHERE[$where] ?? CS_PARAM_WHERE['extra'];
  $theirs = cs_param_list($tpl);
  if ($theirs === null) return [];
  $opts = array_values(array_filter($theirs, fn($o) => $o['key'] !== ''));
  if (!$opts) return [];
  $mine = cs_param_list($saved);
  if ($mine === null) {
    /* the template's words, each secret-like value as (hidden), as on every other card */
    $text = implode(' ', array_map(fn($o) => (function ($t) use ($o) { return cs_param_secret($o) ? cs_param_shown($t) : $t; })(implode(' ', array_map('cs_shell_word', $o['words']))), $opts));
    return [cs_finding('param', $pre . '*', $label, "$where|shell|$text", ['where' => $where, 'template' => $text, 'had' => false, 'action' => '', 'refused' => 'shell'])];
  }
  $have = [];
  foreach ($mine as $o) if ($o['key'] !== '' && !array_key_exists($o['key'], $have)) $have[$o['key']] = cs_param_value($o);
  $cmd = fn(array $l) => array_merge(...array_map(fn($o) => $o['words'], array_values(array_filter($l, fn($o) => $o['key'] === ''))) ?: [[]]);
  $sameCommand = $where !== 'post' || $cmd($mine) === $cmd($theirs);
  /* Post Arguments: after a bare -- every word is a plain word to the program, so an option put at the end would not be
     read as one; and the word after an option may be its value or the program's next word (server --verbose run), so
     an option written with its value as a separate word, on either side, is neither added nor replaced */
  /* Docker's own mount options after a ":" on the same path are yours to keep: the template's --tmpfs=/run is set by
     --tmpfs=/run:rw,noexec,size=16m, and -v /a:/b by -v /a:/b:ro. Only for the options where ":" adds options to the same
     mount (not --publish, where 8080 and 8080:80 are other ports) */
  $extends = fn(string $k, $tv) => $where === 'extra' && in_array(cs_param_name($k), CS_PARAM_OWN_OPTS, true) && is_string($tv) && $tv !== ''
    && is_string($have[$k] ?? null) && strncmp($have[$k], "$tv:", strlen($tv) + 1) === 0;
  $endMark = $where === 'post' && in_array(['--'], array_map(fn($o) => $o['words'], array_merge($mine, $theirs)), true);
  $twoWords = fn(string $k) => $where === 'post' && (bool)array_filter(array_merge($mine, $theirs), fn($o) => $o['key'] === $k && count($o['words']) > 1);
  $out = []; $seen = [];
  foreach ($opts as $o) {
    $k = $o['key'];
    if (isset($seen[$k]) || (array_key_exists($k, $have) && ($have[$k] === cs_param_value($o) || $extends($k, cs_param_value($o))))) continue;
    $seen[$k] = true;
    $had = array_key_exists($k, $have);
    $text = implode(' ', array_map('cs_shell_word', $o['words']));
    /* a secret-like value is never shown, not even the template's example */
    if (cs_param_secret($o)) $text = cs_param_shown($text);
    /* Docker's notes are about Docker's options: in Post Arguments the program reads --restart, not Docker */
    $note = $where === 'extra' ? (CS_PARAM_NOTES[cs_param_name($k)] ?? null) : null;
    $refused = !$sameCommand ? 'command' : ($endMark || $twoWords($k) ? 'words' : '');
    $out[] = cs_finding('param', $pre . $k, $k, ($where === 'extra' ? '' : "$where|") . $text, ['where' => $where, 'template' => $text, 'words' => $o['words'], 'had' => $had,
      'action' => $refused === '' ? ($had ? 'replace' : 'add') : '', 'refused' => $refused, 'secret' => cs_param_secret($o)]
      + ($note ? ['note' => $note[0], 'noteSource' => $note[1]] : []));
  }
  return $out;
}
/* Names of the options only old settings set, ex. ["--memory", "--tmpfs"]: names, never values. [] when either side uses the shell. */
function cs_param_only(string $saved, string $tpl): array {
  $mine = cs_param_list($saved); $theirs = cs_param_list($tpl);
  if ($mine === null || $theirs === null) return [];
  $t = array_flip(array_map(fn($o) => $o['key'], $theirs));
  $out = [];
  foreach ($mine as $o) if ($o['key'] !== '' && !isset($t[$o['key']])) $out[cs_param_name($o['key'])] = true;
  return array_keys($out);
}
/* The template's own words on one option, for its finding, as ['reason' => text, 'reasonFrom' => changes or description],
 * or [] when it says nothing about it: the first line of the template's <Changes> that names the
 * option, else the first sentence of its description that does. $xml: the template file as fetched by the check
 * (scripts/check.php), third-party text: no DOCTYPE or entity, tags and control characters out, 400 characters at most. */
function cs_param_reason(string $xml, string $overview, array $f): array {
  $name = cs_param_name((string)($f['label'] ?? ''));
  $words = array_map('strval', (array)($f['words'] ?? []));
  // a secret-like option is never shown, so neither is a line that could quote its value
  if ($name === '' || $name === '--' || !empty($f['refused']) || !empty($f['secret'])) return [];
  $hit = function (string $line) use ($name, $words, $f): bool {
    /* a line that names a secret-like option or variable (ex. --token=..., API_KEY=...) could quote a value: not shown */
    foreach (preg_split('/[^A-Za-z0-9_.-]+/', $line) as $tok) if ($tok !== '' && cs_secret_name(ltrim($tok, '-'))) return false;
    if (stripos($line, (string)($f['template'] ?? "\0")) !== false) return true;
    if ($words && stripos($line, implode(' ', $words)) !== false) return true;
    return preg_match('/(^|[\s"\'`(])' . preg_quote($name, '/') . '([\s=:"\'`),.]|$)/', $line) === 1;
  };
  if ($xml !== '' && strlen($xml) <= CS_MAX_TEMPLATE && stripos($xml, '<!DOCTYPE') === false && stripos($xml, '<!ENTITY') === false) {
    $prev = libxml_use_internal_errors(true);
    $x = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    if ($x && isset($x->Changes)) {
      foreach (preg_split('/\r\n|\r|\n/', strip_tags((string)$x->Changes)) as $line) {
        $line = trim(preg_replace('/^\s*[-*]\s*/', '', $line));
        if ($line !== '' && $hit($line)) return ['reason' => cs_text($line, 400), 'reasonFrom' => 'changes'];
      }
    }
  }
  foreach (preg_split('/(?<=[.!?])\s+/', $overview) as $sentence) if (trim($sentence) !== '' && $hit($sentence)) return ['reason' => cs_text(trim($sentence), 400), 'reasonFrom' => 'description'];
  return [];
}
/* The GitHub account a raw template address lives in, '' when it is not on raw.githubusercontent.com. */
function cs_url_owner(string $u): string {
  return preg_match('~^https?://raw\.githubusercontent\.com/([^/]+)/~i', trim($u), $m) ? strtolower($m[1]) : '';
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
        'overview' => $app ? (string)($app['Overview'] ?? '') : '', 'feedRegistry' => $app ? (string)($app['Registry'] ?? '') : '',
        'savedUrl' => $t['url'], 'feedUrl' => $app ? (string)($app['TemplateURL'] ?? $app['caTemplateURL'] ?? '') : ''];
  if ($app) {
    if ($r['support'] === '') $r['support'] = is_string($app['Support'] ?? null) ? $app['Support'] : '';
    if ($r['project'] === '') $r['project'] = is_string($app['Project'] ?? null) ? $app['Project'] : '';
  }
  $state = cs_url_state($t, $app, $http);
  $r['address'] = $state;
  $feedUrl = $app ? (string)($app['TemplateURL'] ?? $app['caTemplateURL'] ?? '') : '';
  if (in_array($state, ['dead', 'other', 'missing', 'local'], true) && ($app || $state === 'dead')) {
    $r['findings'][] = cs_finding('address', $state, $state, $state . $feedUrl, ['saved' => $t['url'], 'feed' => $feedUrl, 'answers' => $http !== null && $http >= 200 && $http < 400, 'http' => $http] + ($app ? cs_move_evidence($t, $app) : []));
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
      $r['findings'][] = cs_finding('moderation', strtolower($f), 'Moderator comment', $txt, ['text' => $txt] + cs_moderation_setting($txt, $t, $app));
    }
  }
  if ($app === null) return $r;
  $r['paramOnly'] = [];
  foreach (CS_PARAM_WHERE as $w => [, , $k]) {
    foreach (cs_param_findings((string)($t[$w] ?? ''), (string)($app[$k] ?? ''), $w) as $f) $r['findings'][] = $f;
    /* how many, not which: the report holds no word of old settings (the page shows the names only in Unraid's form) */
    if ($only = cs_param_only((string)($t[$w] ?? ''), (string)($app[$k] ?? ''))) $r['paramOnly'][$w] = count($only);
  }
  $r['changeLog'] = !empty($app['ChangeLog']);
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
        + ($otherDefault ? ['default' => $f['shownDefault'], 'savedDefault' => $l['shownDefault'] ?? '', 'defaultChanged' => true] : []));
    } elseif ($otherDefault) {
      $r['findings'][] = cs_finding('default', $k, $f['label'], $f['default'], ['type' => $f['type'], 'default' => $f['shownDefault'], 'savedDefault' => $l['shownDefault'] ?? '', 'mask' => false]);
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
      $reg = fn($i) => cs_repo_registry($i) === '' ? 'Docker Hub' : cs_repo_registry($i);
      if (cs_repo_base((string)$f['saved']) === cs_repo_base((string)$f['label']))
        return 'Old settings and the template name the same image, ' . cs_repo_base((string)$f['label']) . ', on two registries: ' . $reg((string)$f['saved']) . ' in old settings, ' . $reg((string)$f['label']) . ' in the template.';
      return 'Old settings and the template name different images: ' . $f['saved'] . ' and ' . $f['label'] . '; check the Project link before you switch.';
    case 'address':
      $code = (int)($f['http'] ?? 0) ?: 404;
      $runs = ' Unraid keeps this address with the settings but runs nothing from it, so the app is not affected.';
      $owners = [cs_url_owner((string)($f['saved'] ?? '')), cs_url_owner((string)($f['feed'] ?? ''))];
      $account = $owners[0] !== '' && $owners[1] !== '' && $owners[0] !== $owners[1] ? ' The current address is in another GitHub account: ' . $owners[1] . ', before ' . $owners[0] . '.' : '';
      $moved = ($f['author'] ?? '') === 'same' ? ' ' . (($f['owner'] ?? '') !== '' ? $f['owner'] : 'The author') . ' moved this template to the address Community Applications lists: ' . implode(', ', $f['evidence']) . '.' : '';
      if ($f['key'] === 'dead') return (($f['feed'] ?? '') !== '' ? 'The file at the address in old settings is gone (' . $code . ').' . ($moved ?: ' Community Applications lists this template at another address now.' . $account)
                                                             : 'The address in old settings answers ' . $code . ', and Community Applications lists no template for this image.') . $runs;
      if ($f['key'] === 'other') return ($moved ? 'The address in old settings ' . (!empty($f['answers']) ? 'still answers, but it ' : '') . 'is not the one Community Applications lists.' . $moved : 'Community Applications lists this template at another address.' . $account) . $runs;
      if ($f['key'] === 'local') return 'Chronostasis asks a template address only when it is public: a template sets its own address, so this keeps a template from making your server open pages in your own network, ex. a router or this server\'s webGUI.'
        . (($f['feed'] ?? '') !== '' && cs_url_key((string)$f['feed']) !== cs_url_key((string)($f['saved'] ?? '')) ? ' Community Applications lists this template at another address.' : '') . $runs;
      return 'Old settings have no template address, so it can only be matched by its image.' . $runs;
    case 'param':
      $where = CS_PARAM_WHERE[$f['where'] ?? 'extra'][1] ?? 'Extra Parameters';
      if (($f['refused'] ?? '') === 'shell')
        return 'Your ' . $where . ' use the shell for more than plain words (ex. $( ), a pipe, a ; or a # comment), so Chronostasis does not compare them option by option and offers no change to them. The template sets: '
          . $f['template'] . '. Compare the two in Unraid\'s form (Docker tab, Edit) if you want the template\'s.';
      $t = 'The template sets ' . $f['template'] . ' in ' . $where . ', and old settings ' . (!empty($f['had']) ? 'set ' . $f['label'] . ' otherwise.' : 'do not set ' . $f['label'] . '.');
      $t .= ($f['where'] ?? '') === 'post' ? ' Post Arguments go after the image: the container\'s own program reads them.' : ' Docker reads these when the container is created.';
      if (($f['reason'] ?? '') !== '') $t .= ' The template\'s ' . (($f['reasonFrom'] ?? '') === 'changes' ? 'change log' : 'description') . ' says: "' . $f['reason'] . '"';
      /* Docker's note (f.note) is shown once, under the comparison, with its link (chronostasis.js) */
      if (!empty($f['reasonLocal'])) $t .= ' The template\'s address is a local address, so Chronostasis did not read its change log.';
      if (empty($f['had'])) $t .= ' Chronostasis can\'t tell whether the template added this after you installed the app or you took it out: the template history index records fields, not ' . $where . '. The Template history link shows when the template changed.';
      if (($f['refused'] ?? '') === 'command')
        return $t . ' Your Post Arguments start with other words than the template\'s (the command the container runs), so adding an option could change what runs: Chronostasis offers no change here. Compare the two in Unraid\'s form if you want the template\'s.';
      if (($f['refused'] ?? '') === 'words')
        return $t . ' In Post Arguments Chronostasis can\'t tell an option\'s value from the program\'s own words here (a -- that ends the options, or a word after the option that may be its value or the next command, ex. server --verbose run), so it offers no change. Compare the two in Unraid\'s form if you want the template\'s.';
      if (($f['action'] ?? '') === 'add') return $t . ' Add to ' . $where . ' puts only these words at the end of yours; your own words stay as they are. Nothing changes until you press Apply in Unraid\'s form, which recreates the container with them.';
      return $t . ' Upgrade keeps yours unless you answer that it should take the template\'s.';
    case 'moderation':
      $what = in_array($f['key'], ['deprecated', 'blacklisted'], true) ? 'This is how Community Applications marks the app in its feed.'
        : 'Community Applications moderators attach this note to the app; the Apps tab shows it under "Attention:" in the app\'s info window.';
      if (($f['setting'] ?? '') === '') return $what . ' It is shown here because it concerns the app you run.';
      return $what . ' ' . (!empty($f['yours']) ? 'Your settings run this container with ' . $f['setting'] . ', so the note applies to it.'
        . (($f['tplWhy'] ?? '') !== '' ? ' The template\'s description says: "' . $f['tplWhy'] . '"' : ' The template\'s description does not say why.')
        : 'Your settings do not use ' . $f['setting'] . ', so the note does not apply to your container.');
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
