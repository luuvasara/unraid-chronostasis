<?php
/* unraid-chronostasis: the upgraded settings. Old settings plus your answers, written to one file that opens in Unraid's
 * form. Nothing here touches a container or the saved template: Unraid does that when you press Apply. The file holds
 * values, masked ones included, as the saved template does, so it stays in RAM with mode 0600 and goes when it is done
 * with. The backup holds the same and stays on the flash drive beside the plugin's settings. No value leaves this file
 * except for a field that is not masked, for the page, on request. Commands run without a shell. */

const CS_SETTLE = 25;   // seconds Unraid gets, after writing the template, before a missing container counts as a failed Apply
const CS_UP = 8;        // seconds a container must have been up before Apply counts as done

function cs_settle(string $name, int $d): int { $v = getenv($name); return $v === false ? $d : (int)$v; }
function cs_safe_name(string $n): bool { return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\-]*$/', $n) === 1 && strlen($n) <= 128; }
function cs_upgrade_file(string $app): string { return rtrim(cs_path('run'), '/') . "/upgrade/my-$app.xml"; }
/* Docker's error can repeat what was typed in the extra parameters, so it stays in RAM with the upgraded settings. */
function cs_error_file(string $app): string { return rtrim(cs_path('run'), '/') . "/upgrade/$app.error"; }
function cs_jobs_file(): string { return rtrim(cs_path('config'), '/') . '/upgrades.json'; }
function cs_saved_file(array $a): ?string {
  $f = (string)($a['file'] ?? '');
  if ($f !== basename($f) || !preg_match('/^my-[^\/\x00-\x1F]+\.xml$/', $f)) return null;
  return cs_inside(rtrim(cs_path('templates'), '/') . "/$f", cs_path('templates'));
}

/* [exit code, stdout, stderr]. rc 127 when the command cannot run. Both streams are read as they come: read one after
 * the other, a command that fills the second pipe first would wait for the timeout. Each keeps its first $cap bytes;
 * the rest is read and dropped, so the command can end. */
function cs_run(array $cmd, int $timeout = 20, int $cap = 4194304): array {
  $p = @proc_open(array_merge(['timeout', (string)$timeout], $cmd), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
  if (!is_resource($p)) return [127, '', ''];
  $buf = [1 => '', 2 => '']; $open = [1 => $pipes[1], 2 => $pipes[2]];
  foreach ($open as $s) stream_set_blocking($s, false);
  while ($open) {
    $r = array_values($open); $w = null; $x = null;
    if (@stream_select($r, $w, $x, $timeout + 5) === false) break;
    foreach ($open as $k => $s) {
      $c = fread($s, 65536);
      if (is_string($c) && $c !== '' && strlen($buf[$k]) < $cap) $buf[$k] .= substr($c, 0, $cap - strlen($buf[$k]));
      if (feof($s)) { fclose($s); unset($open[$k]); }
    }
  }
  foreach ($open as $s) fclose($s);
  return [proc_close($p), $buf[1], $buf[2]];
}
function cs_docker(): string { return getenv('CS_DOCKER') ?: 'docker'; }
/* The container, read field by field: a full inspect would hold every value. null: no such container. */
function cs_container(string $name): ?array { return cs_container_read($name)[0]; }
/* [container or null, error]. The error is '' for "no such container" and Docker's words when Docker could not be asked,
 * ex. "Cannot connect to the Docker daemon": then nobody knows whether the container is there. */
function cs_container_read(string $name): array {
  $f = '{{.Id}}|{{.State.Status}}|{{.State.StartedAt}}|{{index .Config.Labels "net.unraid.docker.managed"}}|{{index .Config.Labels "com.docker.compose.project"}}|{{.HostConfig.NetworkMode}}|{{.State.ExitCode}}|{{.State.Error}}';
  [$rc, $o, $e] = cs_run([cs_docker(), 'inspect', '--type', 'container', '--format', $f, $name]);
  if ($rc !== 0) return [null, preg_match('/no such (container|object)/i', $e) ? '' : (cs_first_line($e) ?: "docker inspect ended with code $rc")];
  $p = explode('|', trim($o), 8);
  if (count($p) < 8) return [null, 'docker inspect gave no state'];
  $p = array_map(fn($v) => $v === '<no value>' ? '' : $v, $p);
  return [['id' => $p[0], 'status' => $p[1], 'started' => $p[2], 'managed' => $p[3], 'project' => $p[4], 'network' => $p[5], 'exit' => $p[6], 'error' => $p[7]], ''];
}
function cs_first_line(string $t): string { return substr(trim(strtok(trim($t), "\n") ?: ''), 0, 300); }
/* A Docker time as a Unix time; null for Docker's "never" (0001-01-01T00:00:00Z) or anything unreadable. */
function cs_docker_time(string $t): ?int { $u = strtotime(preg_replace('/\.\d+Z$/', 'Z', trim($t))); return $u === false || $u <= 0 ? null : $u; }
/* Why a container stopped: its exit code, whether the kernel killed it for memory, and when. Numbers only: Docker's
 * error text can repeat the extra parameters, so it goes to the error file in RAM (cs_job_step), not here. */
function cs_stop_details(string $name): ?array {
  if ($name === '') return null;
  [$rc, $o] = cs_run([cs_docker(), 'inspect', '--type', 'container', '--format', '{{.State.ExitCode}}|{{.State.FinishedAt}}|{{.State.OOMKilled}}|{{.State.Error}}', $name]);
  if ($rc !== 0) return null;
  $p = explode('|', trim($o), 4);
  if (count($p) < 4) return null;
  return ['exit' => preg_match('/^-?\d+$/', $p[0]) ? (int)$p[0] : null, 'at' => cs_docker_time($p[1]), 'oom' => $p[2] === 'true', 'error' => trim($p[3])];
}
/* The last lines of a container's log, for the page only: this is never written to a file. Docker gives the app's
 * output and its errors as two streams; with --timestamps they go back into one, in time order. Colour and other
 * control codes go, and a line is cut at CS_LOG_WIDTH characters. */
const CS_LOG_LINES = 40;
const CS_LOG_WIDTH = 400;
function cs_stop_log(string $app): array {
  if (!cs_safe_name($app) || !isset(cs_read_json(cs_jobs_file())[$app])) return ['error' => 'Nothing is known about this app.'];
  [$rc, $o, $e] = cs_run([cs_docker(), 'logs', '--tail', (string)CS_LOG_LINES, '--timestamps', $app], 15);
  if ($rc !== 0) return ['error' => cs_first_line($e) ?: "docker logs ended with code $rc"];
  $lines = [];
  foreach ([$o, $e] as $stream) foreach (preg_split('/\r?\n/', $stream) as $l) {
    $l = preg_replace(['/\x1B\[[0-?]*[ -\/]*[@-~]/', '/\x1B\][^\x07\x1B]*(\x07|\x1B\\\\)?/', '/\x1B./s', '/[\x00-\x08\x0B-\x1F\x7F]/'], '', $l);
    if (trim($l) === '') continue;
    $key = preg_match('/^(\S+?)(?:\.(\d+))?Z\s/', $l, $m) ? $m[1] . str_pad($m[2] ?? '', 9, '0') : '';
    $cut = function_exists('mb_substr') ? mb_substr($l, 0, CS_LOG_WIDTH, 'UTF-8') : substr($l, 0, CS_LOG_WIDTH);
    $lines[] = [$key, count($lines), $cut . ($cut !== $l ? ' [cut]' : '')];
  }
  usort($lines, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
  return ['lines' => array_column(array_slice($lines, -CS_LOG_LINES), 2)];
}
/* Required fields of the settings Unraid holds now that are empty, or not what old settings had, ex. a password the
 * upgraded settings left blank. Names only: masked values are left out, not even compared here. */
function cs_required_changes(string $now, string $old): array {
  $a = cs_xml($now); $b = cs_xml($old);
  if ($a === null || $b === null) return [];
  $had = [];
  foreach (cs_configs($b) as $c) $had[cs_config_key($c)] = $c->textContent;
  $out = [];
  foreach (cs_configs($a) as $c) {
    if (strtolower($c->getAttribute('Required')) !== 'true') continue;
    $k = cs_config_key($c); $v = $c->textContent;
    if (trim($v) === '' && trim($had[$k] ?? '') !== '') $out[] = ['label' => cs_config_label($c), 'how' => 'empty'];
    elseif (trim($v) === '' && !isset($had[$k])) $out[] = ['label' => cs_config_label($c), 'how' => 'new'];
    elseif (isset($had[$k]) && $had[$k] !== $v) $out[] = ['label' => cs_config_label($c), 'how' => 'changed'];
  }
  return $out;
}
/* Containers that use this one's network: they lose it when Apply recreates it. */
function cs_dependents(string $name, string $id): array {
  [$rc, $o] = cs_run([cs_docker(), 'ps', '-a', '--format', '{{.ID}}']);
  $ids = $rc === 0 ? array_values(array_filter(explode("\n", trim($o)))) : [];
  if (!$ids) return [];
  [$rc, $o] = cs_run(array_merge([cs_docker(), 'inspect', '--type', 'container', '--format', '{{.Name}}|{{.HostConfig.NetworkMode}}'], $ids));
  $out = [];
  foreach (explode("\n", $rc === 0 ? trim($o) : '') as $l) {
    [$n, $m] = array_pad(explode('|', $l, 2), 2, '');
    if ($m === "container:$name" || ($id !== '' && $m === "container:$id")) $out[] = ltrim($n, '/');
  }
  return $out;
}
/* What stops the form from arriving as it should. Texts for the page. */
function cs_network_problem(string $network): string {
  if ($network === '') return '';
  if (stripos($network, 'container:') === 0) {
    $main = substr($network, 10);
    return cs_container($main) ? '' : "This container uses the network of $main, and there is no such container now. Unraid's form would save it without one.";
  }
  [$rc, $o] = cs_run([cs_docker(), 'network', 'ls', '--format', '{{.Name}}']);
  if ($rc !== 0) return '';
  return in_array($network, explode("\n", trim($o)), true) ? '' : "The network $network does not exist now. Unraid's form would set this container to no network, and its ports would go.";
}

function cs_xml(string $file): ?DOMDocument {
  $raw = cs_template_text($file);
  if ($raw === null) return null;
  $d = new DOMDocument();
  $prev = libxml_use_internal_errors(true);
  $ok = $d->loadXML($raw, LIBXML_NONET);
  libxml_clear_errors(); libxml_use_internal_errors($prev);
  return $ok && $d->documentElement ? $d : null;
}
function cs_configs(DOMDocument $d): array {
  $out = [];
  foreach (iterator_to_array($d->documentElement->childNodes) as $n) if ($n instanceof DOMElement && $n->tagName === 'Config') $out[] = $n;
  return $out;
}
function cs_config_key(DOMElement $c): string { return cs_field_key($c->getAttribute('Type'), $c->getAttribute('Target'), $c->getAttribute('Name'), $c->getAttribute('Mode')); }
function cs_config_label(DOMElement $c): string { return cs_field_label($c->getAttribute('Type'), $c->getAttribute('Target'), $c->getAttribute('Name'), $c->getAttribute('Mode')); }
/* Unraid's form (CreateDocker.php, makeConfig) shows a Variable whose default holds "|" as a list of the parts, ex. yes|no,
 * and selects the saved value when it is one of them, else the first: so the first part is what Apply saves. Any other
 * type keeps the "|" as text, ex. a Label default Host(`a`) || Host(`b`). */
function cs_list_choices(string $type, string $default): ?array { return $type === 'Variable' && strpos($default, '|') !== false ? explode('|', $default) : null; }
function cs_first_option(string $type, string $default): string { $c = cs_list_choices($type, $default); return $c === null ? $default : $c[0]; }
/* the choices in words, for after the value: "a list: yes or no; Unraid picks the first" (the page has the same words) */
function cs_list_hint(array $choices): string {
  $w = array_map(fn($v) => $v === '' ? 'empty' : $v, $choices);
  $last = array_pop($w);
  return 'a list: ' . ($w ? implode(', ', $w) . ' or ' : '') . $last . '; Unraid picks the first';
}
function cs_is_masked(DOMElement $c, array $t = []): bool { return strtolower($c->getAttribute('Mask')) === 'true' || strtolower($t['Mask'] ?? '') === 'true'; }

/* What the answers ask for: renames [saved key => template key], includes [template key], and the lists for the page.
 * $answers: [['id' => finding id, 'type' => answer, 'other' => id of the other side]]. A renamed finding counts when it is
 * in the answers as type renamed: you have been through it and did not dismiss it. */
function cs_upgrade_ops(array $a, array $answers): array {
  $by = [];
  foreach (array_merge($a['findings'] ?? [], $a['dismissed'] ?? []) as $f) $by[$f['id'] ?? ''] = $f;
  $ops = ['renames' => [], 'includes' => [], 'heads' => [], 'own' => [], 'left' => [], 'address' => false, 'addressAsked' => false, 'image' => '', 'params' => []];
  /* a template address that is not the one Community Applications lists: an upgrade takes the current one and its icon,
     unless the answer is to keep the old one. "Use the current address" is an upgrade on its own. Where the GitHub
     account or the image differ the page names that; the image stays yours unless you answer for the template's. */
  $keepAddr = false;
  foreach ($answers as $x) if (($by[$x['id'] ?? '']['kind'] ?? '') === 'address' && ($x['type'] ?? '') === 'keep') $keepAddr = true;
  foreach (array_merge($a['findings'] ?? [], $a['dismissed'] ?? []) as $f) if (($f['kind'] ?? '') === 'address' && ($f['feed'] ?? '') !== '' && !$keepAddr) $ops['address'] = true;
  foreach ($answers as $x) {
    $f = $by[$x['id'] ?? ''] ?? null;
    if ($f === null) continue;
    $type = $x['type'] ?? '';
    if ($type === 'renamed' && $f['kind'] === 'renamed') {
      $ops['renames'][$f['fromKey']] = $f['key'];
      $ops['heads'][$f['key']] = 'Variable renamed in the template, your value moved';
    } elseif ($type === 'same' && in_array($f['kind'], ['new', 'yours'], true)) {
      $p = $by[$x['other'] ?? ''] ?? null;
      if ($p === null || !in_array($p['kind'], ['new', 'yours'], true) || $p['kind'] === $f['kind']) continue;
      [$n, $y] = $f['kind'] === 'new' ? [$f, $p] : [$p, $f];
      // a Path is never the same field as a Variable: an answer for a pair of other types is not applied
      if (strtolower((string)($n['type'] ?? '')) !== strtolower((string)($y['type'] ?? ''))) continue;
      $ops['renames'][$y['key']] = $n['key'];
      $t = strtolower((string)($n['type'] ?? ''));
      $ops['heads'][$n['key']] = empty($n['moved']) ? 'You answered Yes, same field' : ($t === 'path' ? 'Path moved' : ($t === 'port' ? 'Port changed' : 'Device moved'));
    } elseif ($type === 'include' && $f['kind'] === 'new') {
      $ops['includes'][] = $f['key'];
      $ops['heads'][$f['key']] = !empty($f['warn']) ? 'New, required, no default' : 'You answered Include it';
    } elseif (in_array($type, ['own', 'report'], true) && $f['kind'] === 'yours') {
      $ops['own'][] = (string)$f['label'];
    } elseif ($type === 'leave' && $f['kind'] === 'new') {
      $ops['left'][] = (string)$f['label'];
    } elseif ($type === 'address' && $f['kind'] === 'address' && $ops['address']) {
      $ops['addressAsked'] = true;
    } elseif ($type === 'image' && $f['kind'] === 'image') {
      $ops['image'] = (string)$f['label'];
    } elseif ($type === 'param' && $f['kind'] === 'param' && is_array($f['words'] ?? null)) {
      /* only what the finding offers: an option refused there (shell, another command) is never changed here */
      $w = (string)($f['where'] ?? 'extra'); $act = (string)($f['action'] ?? (!empty($f['had']) ? 'replace' : 'add'));
      if (isset(CS_PARAM_WHERE[$w]) && in_array($act, ['add', 'replace'], true) && empty($f['refused']))
        $ops['params'][$w][substr((string)$f['key'], strlen(CS_PARAM_WHERE[$w][0]))] = ['words' => array_map('strval', $f['words']), 'action' => $act];
    }
  }
  return $ops;
}
/* Old settings with the answers in. $tpl: cs_template_data() of the app. Returns the XML and, for the page, one entry per
 * change. Every other field keeps its value and takes the template's name, description, default and flags. A required
 * field left empty goes first, so the form shows it at the top. */
function cs_upgrade_build(string $savedFile, array $tpl, array $ops): ?array {
  $d = cs_xml($savedFile);
  if ($d === null) return null;
  $R = $tpl['fields'] ?? [];
  $rows = []; $webui = null; $top = [];
  foreach ($d->documentElement->childNodes as $n) if ($n instanceof DOMElement && $n->tagName === 'WebUI') $webui = $n;
  $take = function (DOMElement $c, array $t, bool $identity) {
    foreach (['Name', 'Description', 'Required', 'Display'] as $k) if (isset($t[$k]) && $t[$k] !== '') $c->setAttribute($k, $t[$k]);
    if (strtolower($c->getAttribute('Type')) !== 'path') $c->setAttribute('Default', $t['Default'] ?? '');
    if (strtolower($t['Mask'] ?? '') === 'true') $c->setAttribute('Mask', 'true');
    if ($identity) { $c->setAttribute('Target', $t['Target']); $c->setAttribute('Mode', $t['Mode']); $c->setAttribute('Default', $t['Default'] ?? ''); }
  };
  $shown = fn(DOMElement $c, array $t) => cs_is_masked($c, $t) ? ['hidden', true] : ($c->textContent === '' ? ['empty', true] : [$c->textContent, false]);
  foreach (cs_configs($d) as $c) {
    if (cs_is_disabled($c->getAttribute('Type'), $c->getAttribute('Name'))) continue;
    $k = cs_config_key($c);
    $to = $ops['renames'][$k] ?? null;
    if ($to !== null && isset($R[$to])) {
      $t = $R[$to]; $was = cs_config_label($c); $wasTarget = $c->getAttribute('Target');
      [$v, $note] = $shown($c, $t);
      $take($c, $t, true);
      $rows[] = ['type' => $t['Type'], 'head' => $ops['heads'][$to] ?? 'You answered Yes, same field', 'old' => [$was, $v, $note], 'new' => [cs_config_label($c), $v, $note]];
      if ($webui && strtolower($t['Type']) === 'port') $webui->textContent = str_replace("[PORT:$wasTarget]", '[PORT:' . $t['Target'] . ']', $webui->textContent);
    } elseif (isset($R[$k])) {
      $take($c, $R[$k], false);
    }
  }
  $last = null;
  foreach (cs_configs($d) as $c) $last = $c;
  foreach ($ops['includes'] as $k) {
    if (!isset($R[$k])) continue;
    $t = $R[$k];
    $c = $d->createElement('Config');
    foreach (['Name', 'Target', 'Default', 'Mode', 'Description', 'Type', 'Display', 'Required', 'Mask'] as $a) $c->setAttribute($a, $t[$a]);
    $value = cs_first_option((string)$t['Type'], (string)$t['Default']);
    $c->appendChild($d->createTextNode($value));
    $empty = trim($value) === '';
    $req = strtolower($t['Required']) === 'true';
    if ($empty && $req) { $c->setAttribute('Display', 'always'); $top[] = $c; }
    if ($last) $last->parentNode->insertBefore($c, $last->nextSibling); else $d->documentElement->appendChild($c);
    $last = $c;
    $v = strtolower($t['Mask']) === 'true' ? 'hidden' : ($empty ? ($req ? "you fill this in, in Unraid's form" : 'empty') : $value);
    $choices = $v === 'hidden' ? null : cs_list_choices((string)$t['Type'], (string)$t['Default']);
    $row = ['type' => $t['Type'], 'head' => $ops['heads'][$k] ?? 'You answered Include it', 'old' => ['', 'not in old settings', true],
            'new' => [cs_config_label($c), $v, $empty || $v === 'hidden', $choices === null ? '' : cs_list_hint($choices)], 'first' => $empty && $req];
    $rows[] = $row;
  }
  /* the address Community Applications lists now, and the icon from there. Unraid's form keeps its Template URL field
     hidden (CreateDocker.php, contTemplateURL in a noshow block), so an upgrade is the way to it. "false" says on purpose
     that there is no address. */
  $cur = (string)($tpl['url'] ?? ''); $el = [];
  foreach ($d->documentElement->childNodes as $n) if ($n instanceof DOMElement) $el[$n->tagName] = $n;
  $was = isset($el['TemplateURL']) ? trim($el['TemplateURL']->textContent) : '';
  /* the image, when you answered for the template's: Apply pulls it and recreates the container with it */
  $notes = [];
  if (($ops['image'] ?? '') !== '' && isset($el['Repository']) && trim($el['Repository']->textContent) !== $ops['image']) {
    $rows[] = ['type' => '', 'head' => 'Image: you answered Use the template\'s image', 'old' => ['Repository', trim($el['Repository']->textContent), false], 'new' => ['Repository', $ops['image'], false]];
    $el['Repository']->textContent = $ops['image'];
  }
  /* Extra Parameters and Post Arguments options you answered for. Add: the template's words go at the end of yours, which
     stay exactly as written (quotes included). Use the template's: the template's words take the place of yours for that
     option, the rest stays; that writes your words out again, so it is done only when they have no quotes. Each option
     is checked against the saved file again: one you have added since the check is not added twice. Values of
     secret-like options are never shown in the rows (cs_param_shown). */
  foreach (($ops['params'] ?? []) as $w => $want) {
    [, $label, $tag] = CS_PARAM_WHERE[$w];
    $xp = isset($el[$tag]) ? trim($el[$tag]->textContent) : '';
    $list = cs_param_list($xp);
    if ($list === null) { $notes[] = "$label were left as they are, because they use the shell: change " . implode(', ', array_keys($want)) . ' in the form by hand if you want the template\'s.'; continue; }
    $add = []; $rep = []; $done = [];
    foreach ($want as $k => $o) {
      $at = array_keys(array_filter($list, fn($x) => $x['key'] === $k));
      if ($o['action'] === 'add' && !$at) { $add[] = implode(' ', array_map('cs_shell_word', $o['words'])); $done[] = $k; }
      elseif ($o['action'] === 'replace' && $at) $rep[$k] = $o['words'];
    }
    $now = $xp;
    if ($rep) {
      if (preg_match('/[\'"\\\\]/', $xp)) { $notes[] = "$label were left as they are for " . implode(', ', array_keys($rep)) . ', because yours use quotes: change ' . implode(', ', array_keys($rep)) . ' in the form by hand if you want the template\'s.'; $rep = []; }
      else {
        foreach ($rep as $k => $words) {
          $at = null;
          foreach ($list as $i => $x) if ($x['key'] === $k) { if ($at === null) $at = $i; else unset($list[$i]); }
          $list[$at]['words'] = $words; $done[] = $k;
        }
        $now = implode(' ', array_map(fn($x) => implode(' ', array_map('cs_shell_word', $x['words'])), $list));
      }
    }
    if ($add) $now = trim($now . ' ' . implode(' ', $add));
    if ($now === $xp) continue;
    if (!isset($el[$tag])) { $el[$tag] = $d->createElement($tag); $d->documentElement->appendChild($el[$tag]); }
    $el[$tag]->textContent = $now;
    $how = $add && !$rep ? "Add to $label" : ($rep && !$add ? 'Use the template\'s' : "Add to $label and Use the template's");
    $pos = $w !== 'post';
    $rows[] = ['type' => '', 'head' => "$label: you answered $how for " . implode(', ', $done), 'old' => [$label, $xp === '' ? 'none' : cs_param_shown($xp, $pos), $xp === ''], 'new' => [$label, cs_param_shown($now, $pos), false]];
  }
  if (!empty($ops['address']) && ($rows || $ops['includes'] || $ops['renames'] || !empty($ops['addressAsked'])) && cs_http_url($cur) !== '' && strtolower($was) !== 'false' && cs_http_url($was) !== cs_http_url($cur)) {
    foreach (['TemplateURL' => $cur, 'Icon' => cs_http_url($tpl['icon'] ?? '')] as $tag => $v) {
      if ($v === '') continue;
      if (!isset($el[$tag])) { $el[$tag] = $d->createElement($tag); $d->documentElement->appendChild($el[$tag]); }
      $el[$tag]->textContent = $v;
    }
    $rows[] = ['type' => '', 'head' => 'Template address: the one Community Applications lists now', 'old' => ['Template address', $was === '' ? 'none' : $was, $was === ''], 'new' => ['Template address', $cur, false]];
  }
  foreach (cs_configs($d) as $c) {
    if (!in_array($c, $top, true) && strtolower($c->getAttribute('Required')) === 'true' && trim($c->textContent) === '' && $c->getAttribute('Default') === '') { $c->setAttribute('Display', 'always'); $top[] = $c; }
  }
  $first = cs_configs($d)[0] ?? null;
  foreach (array_reverse($top) as $c) { if ($c !== $first) { $first->parentNode->insertBefore($c, $first); $first = $c; } }
  usort($rows, fn($a, $b) => (int)!empty($b['first']) <=> (int)!empty($a['first']));
  return ['xml' => $d->saveXML(), 'rows' => $rows, 'notes' => $notes];
}
/* Which of the newer elements this Unraid's form keeps. postToXML() in the form writes only the elements it knows.
 * <Memory> came with webgui PR #2673 (commit 4d18192fb) and <ExtraNetworks> with PR #2687 (commit 38e559efc), both
 * first in 7.4.0-beta.0.1; 7.3.4 and 6.12 have neither. Read from the form's own code, so a backport counts too. */
function cs_form_keeps(): array {
  $src = (string)@file_get_contents(getenv('CS_DOCKERHELPERS') ?: '/usr/local/emhttp/plugins/dynamix.docker.manager/include/Helpers.php');
  if ($src === '') return ['Memory' => true, 'ExtraNetworks' => true];
  return ['Memory' => strpos($src, '$xml->Memory') !== false, 'ExtraNetworks' => strpos($src, '$xml->ExtraNetworks') !== false];
}
/* What Apply in the form would drop from these settings, with the reason and what to do instead. */
function cs_drop_warnings(string $xml): array {
  $d = new DOMDocument();
  if (!@$d->loadXML($xml, LIBXML_NONET)) return [];
  $have = [];
  foreach ($d->documentElement->childNodes as $n) if ($n instanceof DOMElement && trim($n->textContent) !== '') $have[$n->tagName] = trim($n->textContent);
  $keeps = cs_form_keeps(); $w = [];
  $why = fn($what) => "Unraid's form saves only the fields it knows, so pressing Apply on this Unraid version removes $what from the settings.";
  if (isset($have['Memory']) && !$keeps['Memory'])
    $w[] = 'These settings have a memory limit (' . $have['Memory'] . '), and the form in this Unraid version has no field for it. ' . $why('it')
         . ' The container then runs with no limit. To keep the limit, add --memory=' . $have['Memory'] . ' to Extra Parameters in the form before you press Apply. Unraid 7.4 and newer have the field.';
  if (isset($have['ExtraNetworks']) && !$keeps['ExtraNetworks'])
    $w[] = 'These settings connect the container to more networks (' . $have['ExtraNetworks'] . '), and the form in this Unraid version has no field for them. ' . $why('them')
         . ' The container then has only its main network. After Apply you can connect it again with docker network connect, once per network; that lasts until the container is next recreated. Unraid 7.4 and newer have the field.';
  return $w;
}
/* What the form would change on its own, by field name only. */
function cs_upgrade_warnings(string $xml): array {
  $d = new DOMDocument();
  if (!@$d->loadXML($xml, LIBXML_NONET)) return [];
  $tags = []; $empty = []; $list = [];
  foreach (cs_configs($d) as $c) {
    if (cs_is_disabled($c->getAttribute('Type'), $c->getAttribute('Name'))) continue;
    $v = $c->textContent; $def = $c->getAttribute('Default'); $l = cs_config_label($c);
    if (strpbrk($v, '<>') !== false) $tags[] = $l;
    if ($v === '' && $def !== '' && strtolower($c->getAttribute('Required')) !== 'true') $empty[] = $l;
    $choices = cs_list_choices($c->getAttribute('Type'), $def);
    if ($v !== '' && $choices !== null && !in_array($v, $choices, true)) $list[] = cs_is_masked($c) ? $l : $l . ' (' . ($choices[0] === '' ? 'empty' : $choices[0]) . ')';
  }
  $w = cs_drop_warnings($xml);
  if ($tags) $w[] = 'Unraid removes < and > from a value when the form loads: ' . implode(', ', $tags) . '. Check these in the form.';
  if ($empty) $w[] = 'Left empty, so Unraid fills in the template default: ' . implode(', ', $empty) . '.';
  if ($list) $w[] = "Unraid's form shows a list here and the value is not on it, so it would pick the first option, named in brackets: " . implode(', ', $list) . '.';
  return $w;
}
function cs_plan_live(array $a, string $savedFile): array {
  $block = []; $warn = [];
  $c = cs_container($a['name']);
  if ($c === null) { $block[] = 'There is no container with this name now, or Docker is not running.'; return [$block, $warn, null]; }
  if ($c['project'] !== '' || ($c['managed'] !== '' && $c['managed'] !== 'dockerman')) {
    $block[] = "This container is managed by Compose, not by Unraid's Docker page, so Unraid's form must not recreate it. Make the change in its Compose file.";
  }
  $d = cs_xml($savedFile);
  $net = '';
  if ($d) foreach ($d->documentElement->childNodes as $n) if ($n instanceof DOMElement && $n->tagName === 'Network') $net = trim($n->textContent);
  $p = cs_network_problem($net);
  if ($p !== '') $block[] = $p;
  if ($c['status'] !== 'running') $warn[] = 'This container is not running now. Apply starts it.';
  $dep = cs_dependents($a['name'], $c['id']);
  if ($dep) $warn[] = 'These containers use the network of this one and need a restart afterwards: ' . implode(', ', $dep) . '.';
  $warn[] = 'Keep the name in the form. A new name there leaves this container as it is and makes a second one.';
  return [$block, $warn, $c];
}
/* The Finish step for one app: what would change. Reads the saved file and nothing is written. */
function cs_plan_app(array $a, array $tpl, array $answers): ?array {
  $file = cs_saved_file($a);
  if ($file === null || !cs_safe_name((string)$a['name'])) return null;
  $ops = cs_upgrade_ops($a, $answers);
  $changes = $ops['renames'] || $ops['includes'] || !empty($ops['addressAsked']) || ($ops['image'] ?? '') !== '' || !empty($ops['params']);
  if (!$changes && !$ops['own'] && !$ops['left']) return null;
  if (!$changes) return ['name' => $a['name'], 'rows' => [], 'own' => $ops['own'], 'left' => $ops['left'], 'warnings' => [], 'blocks' => [], 'pinned' => $a['pinned'] ?? ''];
  if (cs_stamp($file) !== ($a['stamp'] ?? '')) return ['name' => $a['name'], 'rows' => [], 'own' => [], 'left' => [], 'warnings' => [], 'pinned' => '', 'blocks' => ['Old settings changed since the last check. Press Check now and go through the issues again.']];
  $b = cs_upgrade_build($file, $tpl, $ops);
  if ($b === null) return null;
  [$block, $warn] = cs_plan_live($a, $file);
  $skip = array_values(array_intersect_key($tpl['quoted'] ?? [], array_flip(array_merge(array_values($ops['renames']), $ops['includes']))));
  if ($skip) $warn[] = 'Left out of the upgraded settings, because the template has a double quote in them that Unraid\'s form would not handle safely: '
    . implode(', ', $skip) . '. Add or change these in the form by hand if you need them.';
  return ['name' => $a['name'], 'rows' => $b['rows'], 'own' => $ops['own'], 'left' => $ops['left'], 'warnings' => array_merge($warn, $b['notes'], cs_upgrade_warnings($b['xml'])), 'blocks' => $block,
          'pinned' => $a['pinned'] ?? '', 'backupDir' => rtrim(cs_path('config'), '/') . '/backups/' . $a['name'] . '/'];
}

/* Runs $fn on the job list under its lock and saves the list. When the lock or the save fails, the job is not recorded
 * and the caller must not report success: $onFail is returned instead of $fn's answer (null: the answer stays, for the
 * poll, whose changes are re-derived at the next one). */
/* $onSaved runs only when the job list was saved, still under the lock: for steps that must not happen unless the list
 * records them (Cancel deletes the upgraded settings file only then). */
function cs_jobs_locked(callable $fn, $onFail = null, ?callable $onSaved = null) {
  @mkdir(cs_path('config'), 0777, true); @mkdir(cs_path('run'), 0755, true);
  $lock = @fopen(rtrim(cs_path('run'), '/') . '/upgrades.lock', 'c');
  $locked = $lock && flock($lock, LOCK_EX);
  if (!$locked && $onFail !== null) { if ($lock) fclose($lock); return $onFail; }
  $jobs = cs_read_json(cs_jobs_file());
  $r = $fn($jobs);
  $saved = cs_write_json(cs_jobs_file(), $jobs);
  if ($saved && $onSaved !== null) $onSaved();
  if ($lock) fclose($lock);
  return $saved || $onFail === null ? $r : $onFail;
}
const CS_NOT_RECORDED = ['error' => 'The upgrade could not be recorded, so nothing was opened.'];
function cs_form_url(string $file): string { return '/Docker/AddContainer?xmlTemplate=' . rawurlencode("user:$file"); }
function cs_baseline(array &$j, string $app, string $file): void {
  $c = cs_container($app);
  $j['baseId'] = $c['id'] ?? ''; $j['baseStamp'] = cs_stamp($file); $j['phase'] = 'form'; $j['since'] = time();
  unset($j['errorFrom'], $j['container'], $j['checked'], $j['differs']);
}
/* Backup first, then the upgraded settings, then the job. The backup of an earlier attempt stands while the saved file
 * has not changed since. */
function cs_backup(string $app, string $file, array $prev): ?array {
  if (!empty($prev['backup']) && is_file($prev['backup']) && ($prev['savedStamp'] ?? '') === cs_stamp($file)) return ['backup' => $prev['backup'], 'taken' => $prev['taken']];
  $dir = rtrim(cs_path('config'), '/') . "/backups/$app";
  if (!is_dir($dir) && !@mkdir($dir, 0777, true)) return null;
  $t = time(); $base = "$dir/my-$app-" . date('Y-m-d-Hi', $t);
  $p = "$base.xml";
  for ($i = 2; file_exists($p); $i++) $p = "$base-$i.xml";
  if (!@copy($file, $p) || md5_file($p) !== md5_file($file)) { @unlink($p); return null; }
  @chmod($p, 0600);
  return ['backup' => $p, 'taken' => $t];
}
function cs_write_private(string $file, string $text): bool {
  $dir = dirname($file);
  if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return false;
  @chmod($dir, 0700);
  $t = "$file." . getmypid();
  $old = umask(077);
  $ok = @file_put_contents($t, $text) === strlen($text) && @rename($t, $file);
  umask($old);
  return $ok;
}
/* ['url' => ...] or ['error' => ...] */
function cs_upgrade_open(array $a, array $tpl, array $answers): array {
  $app = (string)$a['name'];
  $plan = cs_plan_app($a, $tpl, $answers);
  if ($plan === null) return ['error' => 'There is nothing to upgrade for this app.'];
  if ($plan['blocks']) return ['error' => $plan['blocks'][0]];
  if (!$plan['rows']) return ['error' => 'There is nothing to upgrade for this app.'];
  $file = cs_saved_file($a);
  $b = cs_upgrade_build($file, $tpl, cs_upgrade_ops($a, $answers));
  if ($b === null) return ['error' => 'Old settings could not be read.'];
  return cs_jobs_locked(function (array &$jobs) use ($app, $file, $b) {
    $prev = $jobs[$app] ?? [];
    $saved = cs_backup($app, $file, $prev);
    if ($saved === null) return ['error' => 'Old settings could not be saved to the flash drive, so nothing was opened.'];
    $target = cs_upgrade_file($app);
    if (!cs_write_private($target, $b['xml'])) return ['error' => 'The upgraded settings could not be written.'];
    $j = ['file' => basename($file), 'backup' => $saved['backup'], 'taken' => $saved['taken'], 'savedStamp' => cs_stamp($file), 'attempt' => 'upgraded'];
    cs_baseline($j, $app, $file);
    $jobs[$app] = $j;
    return ['url' => cs_form_url($target)];
  }, CS_NOT_RECORDED);
}
/* After a failed Apply, or from the app's row. */
function cs_upgrade_retry(string $app, string $which, bool $confirmed = false): array {
  if (!cs_safe_name($app) || !in_array($which, ['upgraded', 'old'], true)) return ['error' => 'invalid app'];
  return cs_jobs_locked(function (array &$jobs) use ($app, $which, $confirmed) {
    if (!isset($jobs[$app])) return ['error' => 'Nothing is known about this app.'];
    $j = &$jobs[$app];
    $saved = rtrim(cs_path('templates'), '/') . '/' . basename((string)$j['file']);
    $open = $which === 'old' ? (string)$j['backup'] : cs_upgrade_file($app);
    /* a backup is only ever one of this app's own, under the plugin's backups folder */
    if ($which === 'old' && cs_inside($open, rtrim(cs_path('config'), '/') . "/backups/$app") === null) return ['error' => 'The file is not there any more: ' . $open];
    if ($which === 'upgraded' && !is_file($open)) {
      if (($j['attempt'] ?? '') !== 'upgraded' || !is_file($saved)) return ['error' => 'The upgraded settings are gone: they stay in memory only, until a restart. Work through the issues again.'];
      $open = $saved;
    }
    if (!is_file($open)) return ['error' => 'The file is not there any more: ' . $open];
    if (!$confirmed && ($w = cs_drop_warnings((string)@file_get_contents($open)))) return ['warn' => $w];
    $prior = array_intersect_key($j, array_flip(['phase', 'attempt', 'baseId', 'baseStamp', 'container', 'errorFrom', 'checked', 'differs']));
    cs_baseline($j, $app, $saved);
    $j['attempt'] = $which; $j['prior'] = $prior;
    return ['url' => cs_form_url($open)];
  }, CS_NOT_RECORDED);
}
/* Backups of apps with no saved settings and no container left, newest first. An app with a job on screen is not one. */
function cs_gone_backups(array $jobs): array {
  $out = [];
  $root = rtrim(cs_path('config'), '/') . '/backups';
  foreach ((array)@scandir($root) as $app) {
    if (!is_string($app) || !cs_safe_name($app) || !is_dir("$root/$app")) continue;
    if (in_array($jobs[$app]['phase'] ?? '', ['form', 'working', 'failed'], true)) continue;
    if (is_file(rtrim(cs_path('templates'), '/') . "/my-$app.xml") || cs_container($app) !== null) continue;
    $files = [];
    foreach ((array)glob("$root/$app/my-*.xml") as $p) $files[] = ['file' => basename($p), 'path' => $p, 'taken' => (int)@filemtime($p)];
    if (!$files) continue;
    usort($files, function ($a, $b) { return $b['taken'] <=> $a['taken'] ?: strcmp($b['file'], $a['file']); });
    $out[] = ['app' => $app, 'files' => $files];
  }
  return $out;
}
/* Opens a gone app's backup in Unraid's form. Nothing is written until Apply. */
function cs_upgrade_putback(string $app, string $file, bool $confirmed = false): array {
  if (!cs_safe_name($app) || basename($file) !== $file || !preg_match('/^my-.+\.xml$/', $file)) return ['error' => 'invalid app'];
  $open = rtrim(cs_path('config'), '/') . "/backups/$app/$file";
  if (cs_inside($open, rtrim(cs_path('config'), '/') . "/backups/$app") === null) return ['error' => 'The file is not there any more: ' . $open];
  if (!$confirmed && ($w = cs_drop_warnings((string)@file_get_contents($open)))) return ['warn' => $w];
  return cs_jobs_locked(function (array &$jobs) use ($app, $open) {
    $saved = rtrim(cs_path('templates'), '/') . "/my-$app.xml";
    if (is_file($saved) || cs_container($app) !== null) return ['error' => 'This app is back already. Press Check now.'];
    $j = ['file' => "my-$app.xml", 'backup' => $open, 'taken' => (int)@filemtime($open), 'savedStamp' => '', 'attempt' => 'old', 'putback' => true];
    cs_baseline($j, $app, $saved);
    $jobs[$app] = $j;
    return ['url' => cs_form_url($open)];
  }, CS_NOT_RECORDED);
}
const CS_CANCEL_NOT_RECORDED = ['ok' => false, 'error' => 'The answer could not be recorded, so nothing was changed.'];
/* "I did not press Apply": ['ok' => true] when done; ['ok' => false] when the job is not waiting for the form (the next
 * poll shows where it stands); CS_CANCEL_NOT_RECORDED when the job list could not be saved, which the page shows, as it
 * shows CS_NOT_RECORDED for Open. */
function cs_upgrade_cancel_answer(string $app): array {
  if (!cs_safe_name($app)) return ['ok' => false];
  $drop = false;
  return cs_jobs_locked(function (array &$jobs) use ($app, &$drop) {
    if (($jobs[$app]['phase'] ?? '') !== 'form') return ['ok' => false];
    if (empty($jobs[$app]['prior'])) { $drop = true; unset($jobs[$app]); return ['ok' => true]; }
    $jobs[$app] = array_merge($jobs[$app], $jobs[$app]['prior']);
    unset($jobs[$app]['prior']);
    return ['ok' => true];
  }, CS_CANCEL_NOT_RECORDED, function () use ($app, &$drop) { if ($drop) @unlink(cs_upgrade_file($app)); });
}
function cs_upgrade_cancel(string $app): bool { return cs_upgrade_cancel_answer($app)['ok'] === true; }

/* No -e value goes on this command line, and the temporary name stays the only name. */
function cs_recheck_args(array $args): array {
  $out = [];
  for ($i = 0, $n = count($args); $i < $n; $i++) {
    $x = $args[$i];
    if (in_array($x, ['-e', '--env', '--env-file', '--name'], true)) { $i++; continue; }
    if (preg_match('/^(-e.+|--env=.*|--env-file=.*|--name=.*)$/', $x)) continue;
    $out[] = $x;
  }
  return $out;
}
function cs_docker_error(string $text): string {
  $keep = [];
  foreach (explode("\n", trim($text)) as $l) {
    $l = trim($l);
    if ($l === '' || preg_match('/^(See \'|Run \'|Usage:|Unable to find image)/', $l)) continue;
    $keep[] = preg_replace('/^(docker: )?(Error response from daemon: |Error: )?/', '', $l);
  }
  return implode(' ', $keep);
}
/* Unraid keeps no error when the container is missing, so the image and the extra parameters are checked again. The
 * temporary container holds the image and the extra parameters only, is never started and is removed at once. */
function cs_recheck(string $file): array {
  $d = cs_xml($file);
  if ($d === null) return ['', ''];
  $image = ''; $extra = '';
  foreach ($d->documentElement->childNodes as $n) {
    if (!($n instanceof DOMElement)) continue;
    if ($n->tagName === 'Repository') $image = trim($n->textContent);
    if ($n->tagName === 'ExtraParams') $extra = trim($n->textContent);
  }
  if ($image === '' || $image[0] === '-') return ['', ''];
  [$rc] = cs_run([cs_docker(), 'image', 'inspect', '--format', '{{.Id}}', $image]);
  if ($rc !== 0) {
    [$rc, , $e] = cs_run([cs_docker(), 'manifest', 'inspect', $image], 30);
    if ($rc !== 0 && $rc !== 124) { $t = cs_docker_error($e); if ($t !== '') return ['image', $t]; }
  }
  if ($extra === '') return ['', ''];
  $args = cs_split_args($extra);
  if ($args === null) return ['', ''];
  $tmp = 'chronostasis-recheck-' . bin2hex(random_bytes(4));
  [$rc, $o, $e] = cs_run(array_merge([cs_docker(), 'create', '--pull', 'never', '--name', $tmp], cs_recheck_args($args), [$image]), 30);
  $id = trim($o);
  cs_run([cs_docker(), 'rm', '-f', $id !== '' && $rc === 0 ? $id : $tmp]);
  if ($rc === 0) return ['', ''];
  $t = cs_docker_error($e);
  return $t === '' || stripos($t, 'No such image') !== false ? ['', ''] : ['params', $t];
}
/* Field names where what Unraid saved differs from the upgraded settings. */
function cs_saved_differs(string $saved, string $want): array {
  $a = cs_xml($saved); $b = cs_xml($want);
  if ($a === null || $b === null) return [];
  $have = [];
  foreach (cs_configs($a) as $c) $have[cs_config_key($c)] = $c->textContent;
  $out = [];
  foreach (cs_configs($b) as $c) {
    $k = cs_config_key($c);
    if (!array_key_exists($k, $have) || ($c->textContent !== '' && $have[$k] !== $c->textContent)) $out[] = cs_config_label($c);
  }
  return $out;
}
/* Where one job stands. Called while the page is open: Apply happens in another tab and tells nobody. Apply writes the
 * template first and removes the container after that, so a change of either means Apply was pressed. The same
 * check runs after Try again or Go back, with the same CS_SETTLE and CS_UP. */
function cs_job_step(array &$j, string $app): void {
  $phase = $j['phase'] ?? '';
  if (!in_array($phase, ['form', 'working', 'failed'], true)) return;
  $saved = rtrim(cs_path('templates'), '/') . '/' . basename((string)$j['file']);
  [$c, $err] = cs_container_read($app);
  /* Docker did not answer: the job stays where it was, and the page says the state could not be read */
  if ($err !== '') { $j['unread'] = $err; return; }
  unset($j['unread']);
  $stamp = cs_stamp($saved);
  $id = $c['id'] ?? '';
  $up = $c !== null && $c['status'] === 'running' ? cs_docker_time($c['started']) : null;
  /* The container that stopped runs now, with the settings it stopped with: started from the Docker tab, by its
   * restart policy, or while the form of a Try again stood open unapplied. Its id and the saved file are those of the
   * failure, so it is that container, not a new one. */
  $fail = $j['fail'] ?? null;
  if (is_array($fail) && $up !== null && $id === ($fail['id'] ?? '') && $stamp === ($fail['stamp'] ?? '') && $up >= (int)($fail['at'] ?? 0)) {
    if (time() - $up < cs_settle('CS_UP', CS_UP)) return;
    if (!empty($j['prior'])) { $j = array_merge($j, $j['prior']); unset($j['prior']); }
    cs_job_done($j, $app, $saved, (string)($fail['attempt'] ?? ($j['attempt'] ?? 'upgraded')), $up, 'start');
    return;
  }
  if ($stamp === ($j['baseStamp'] ?? '') && $id === ($j['baseId'] ?? '')) return;
  $wrote = $stamp !== ($j['baseStamp'] ?? '') ? (int)@filemtime($saved) : (int)($j['since'] ?? time());
  $settled = time() - $wrote >= cs_settle('CS_SETTLE', CS_SETTLE);
  $new = $id !== '' && $id !== ($j['baseId'] ?? '');
  if ($new && $up !== null) {
    if (time() - $up < cs_settle('CS_UP', CS_UP)) { if ($phase === 'form') $j['phase'] = 'working'; return; }
    cs_job_done($j, $app, $saved, ($j['attempt'] ?? '') === 'old' ? 'old' : 'upgraded', $up, 'apply');
    return;
  }
  $state = $c === null ? 'missing' : ($new ? ($c['status'] === 'created' ? 'created' : 'stopped') : 'unchanged');
  /* with a pull under way the old container stands for as long as the pull takes */
  if ($state === 'unchanged') $settled = time() - $wrote >= 8 * cs_settle('CS_SETTLE', CS_SETTLE);
  if (!$settled) { if ($phase === 'form') $j['phase'] = 'working'; return; }
  $key = "$stamp|$id";
  $d = $state === 'stopped' || $state === 'created' ? cs_stop_details($id) : null;
  /* a container that stopped can be started again: what is known about this stop, for the card and the history line */
  if ($state === 'stopped' || $state === 'created')
    $j['fail'] = ['id' => $id, 'stamp' => $stamp, 'attempt' => ($j['attempt'] ?? '') === 'old' ? 'old' : 'upgraded',
      'at' => $d['at'] ?? ($j['fail']['at'] ?? time()), 'exit' => $state === 'stopped' ? ($d['exit'] ?? null) : null, 'oom' => (bool)($d['oom'] ?? false), 'restarting' => ($c['status'] ?? '') === 'restarting'];
  if (($j['checked'] ?? '') !== $key) {
    $j['checked'] = $key;
    [$from, $text] = ['', ''];
    if ($state === 'created' && trim($c['error']) !== '') [$from, $text] = ['docker', trim($c['error'])];
    elseif ($state === 'stopped') [$from, $text] = trim((string)($d['error'] ?? '')) !== '' ? ['docker', trim($d['error'])] : ['', ''];
    else [$from, $text] = cs_recheck($saved);
    $j['errorFrom'] = $from;
    cs_write_private(cs_error_file($app), $text);
    /* what the form sent, your changes in it included, is what Try again opens */
    if (($j['attempt'] ?? '') === 'upgraded' && is_file($saved)) { $x = @file_get_contents($saved); if ($x !== false) cs_write_private(cs_upgrade_file($app), $x); }
  }
  $j['container'] = $state; $j['phase'] = 'failed';
}
/* Done: the upgraded settings ('upgraded') or the old ones ('old') run. After a stop, the history line keeps when it
 * stopped, its exit code and when it ran: 'apply' after Apply in the form, 'start' when the same container started again. */
function cs_job_done(array &$j, string $app, string $saved, string $which, int $up, string $how): void {
  $done = $which === 'old' ? 'restored' : 'applied';
  $file = cs_upgrade_file($app);
  if ($done === 'applied' && is_file($file)) $j['differs'] = cs_saved_differs($saved, $file);
  @unlink($file);
  if (is_array($j['fail'] ?? null)) $j['history'] = ['stopped' => $j['fail']['at'] ?? null, 'exit' => $j['fail']['exit'] ?? null, 'running' => $up, 'how' => $how];
  else unset($j['history']);
  $j['attempt'] = $which; $j['phase'] = $done; $j['outcome'] = $done; $j['when'] = time();
  unset($j['errorFrom'], $j['container'], $j['checked'], $j['prior'], $j['fail'], $j['unread']);
  @unlink(cs_error_file($app));
}
/* All jobs for the page: names, times, paths and Docker's error text. No value. */
function cs_jobs_state(): array {
  return cs_jobs_locked(function (array &$jobs) {
    $out = [];
    foreach ($jobs as $app => &$j) {
      cs_job_step($j, (string)$app);
      $v = array_intersect_key($j, array_flip(['phase', 'attempt', 'backup', 'taken', 'when', 'container', 'errorFrom', 'differs', 'outcome', 'putback', 'history', 'unread']));
      $v['app'] = (string)$app;
      if (($j['phase'] ?? '') === 'failed' && is_array($j['fail'] ?? null)) $v['stop'] = array_intersect_key($j['fail'], array_flip(['at', 'exit', 'oom', 'restarting']));
      /* names of Required fields that are empty or changed against the backup; no value */
      if (($j['phase'] ?? '') === 'failed' && ($j['attempt'] ?? '') !== 'old' && is_file((string)($j['backup'] ?? '')))
        $v['required'] = cs_required_changes(rtrim(cs_path('templates'), '/') . '/' . basename((string)$j['file']), (string)$j['backup']);
      $v['error'] = ($j['phase'] ?? '') === 'failed' ? (string)@file_get_contents(cs_error_file((string)$app)) : '';
      $out[] = $v;
    }
    return $out;
  });
}
