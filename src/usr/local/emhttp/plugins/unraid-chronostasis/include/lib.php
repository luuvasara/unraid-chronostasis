<?php
/* the status of a template address that was not asked because it is, or redirects to, a local address (net.php) */
const CS_HTTP_LOCAL = -1;
/* unraid-chronostasis: paths. CS_* environment variables exist for the tests. */
function cs_path(string $what): string {
  $d = [
    'run' => getenv('CS_RUN') ?: '/var/run/unraid-chronostasis',
    'cache' => getenv('CS_CACHE') ?: '/tmp/unraid-chronostasis',
    'config' => getenv('CS_CONFIG') ?: '/boot/config/plugins/unraid-chronostasis',
    'templates' => getenv('CS_TEMPLATES') ?: '/boot/config/plugins/dockerMan/templates-user',
    'varini' => getenv('CS_VARINI') ?: '/var/local/emhttp/var.ini',
    'script' => getenv('CS_SCRIPT') ?: dirname(__DIR__) . '/scripts/chronostasis',
    'fcpfeed' => getenv('CS_FCPFEED') ?: '/tmp/fix.common.problems/templates.json',
    'history' => getenv('CS_HISTORY') ?: (getenv('CS_CACHE') ?: '/tmp/unraid-chronostasis') . '/template-history.json',
    'autoupdate' => getenv('CS_AUTOUPDATE') ?: '/boot/config/plugins/ca.update.applications/DockerUpdateSettings.json',
  ];
  return $d[$what];
}
function cs_read_json(string $file): array {
  $j = @json_decode((string)@file_get_contents($file), true);
  return is_array($j) ? $j : [];
}
function cs_write_json(string $file, array $data): bool {
  $tmp = "$file." . getmypid();
  if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) === false) { @unlink($tmp); return false; }
  if (@rename($tmp, $file)) return true;
  @unlink($tmp);
  return false;
}
/* Does another process hold a lock on $file (the helper script holds one for as long as its check runs)? A lock is
 * released by the kernel when its holder ends, however it ends, so unlike a PID in a file it cannot go stale. */
function cs_lock_held(string $file): bool {
  if (!is_file($file) || !($fh = @fopen($file, 'r'))) return false;
  $held = !flock($fh, LOCK_SH | LOCK_NB);
  if (!$held) flock($fh, LOCK_UN);
  fclose($fh);
  return $held;
}
/* The template check's state for the page: [running, step, error]. Running is what the lock says. A state file that says
 * running while nothing holds the lock is a check that was killed (out of memory, SIGKILL) before it could write its own
 * error: that is told, not shown as idle. The lock is asked first and the state file read after it: a check writes its
 * last state before it lets go of the lock, so a free lock is never paired with the state of a check that was still
 * running. A state that says running with a free lock asks the lock once more, for a check that started in between.
 * $state exists for the tests. */
function cs_check_status(?array $state = null): array {
  $lock = cs_path('run') . '/check.lock';
  $running = cs_lock_held($lock);
  $state = $state ?? cs_read_json(cs_path('run') . '/state.json');
  if (!$running && ($state['running'] ?? false) && (string)($state['error'] ?? '') === '') $running = cs_lock_held($lock);
  if ($running) return ['running' => true, 'step' => (string)($state['step'] ?? ''), 'error' => ''];
  $error = (string)($state['error'] ?? '');
  if (($state['running'] ?? false) && $error === '') $error = 'The last check stopped without finishing.';
  return ['running' => false, 'step' => '', 'error' => $error];
}

/* Values from the Community Applications feed, from the template history index and from template files are written
 * by third parties. Each one is checked here before it is kept, and the page draws every value with textContent and
 * every link through an http(s) check, so nothing in them can act as markup or script. */
const CS_MAX_TEMPLATE = 1048576;  // bytes: a saved template larger than this is not read
const CS_MAX_FIELDS = 1000;       // Config fields per template, feed or saved
/* A string with invalid UTF-8 replaced, control characters (\t and \n kept when $multi), bidi overrides and line
 * separators removed, and cut to $max characters. Not a string or number: ''. */
function cs_text($v, int $max = 200, bool $multi = false): string {
  if (is_int($v) || is_float($v)) $v = (string)$v;
  if (!is_string($v)) return '';
  if (strlen($v) > 4 * $max + 16) $v = substr($v, 0, 4 * $max + 16);
  $v = function_exists('mb_scrub') ? mb_scrub($v, 'UTF-8') : htmlspecialchars_decode(htmlspecialchars($v, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
  $v = (string)preg_replace($multi ? '/[\x00-\x08\x0B-\x1F\x7F\x{80}-\x{9F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2028}\x{2029}\x{2066}-\x{2069}\x{FEFF}]/u'
                                   : '/[\x00-\x1F\x7F\x{80}-\x{9F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2028}\x{2029}\x{2066}-\x{2069}\x{FEFF}]/u', '', $v);
  return function_exists('mb_substr') ? mb_substr($v, 0, $max, 'UTF-8') : substr($v, 0, $max);
}
/* An http or https address with a host, no user info, spaces, quotes or angle brackets; else ''. For links. */
function cs_http_url($v): string {
  if (!is_string($v)) return '';
  $v = trim($v);
  if ($v === '' || strlen($v) > 2048 || preg_match('/[\x00-\x20\x7F"\'<>\\\\^`{|}]/', $v)) return '';
  $p = parse_url($v);
  if (!is_array($p) || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || ($p['host'] ?? '') === '' || isset($p['user']) || isset($p['pass'])) return '';
  return $v;
}
/* $file when it is a plain file (no symlink) whose real directory is $dir's, else null. */
function cs_inside(string $file, string $dir): ?string {
  if (strpos($file, "\0") !== false || !is_file($file) || is_link($file)) return null;
  $rd = realpath($dir); $rf = realpath($file);
  return $rd !== false && $rf !== false && dirname($rf) === $rd ? $file : null;
}
/* A template file's text for parsing, or null: missing, over CS_MAX_TEMPLATE, or with a DOCTYPE (entities never expand). */
function cs_template_text(string $file): ?string {
  clearstatcache(true, $file);
  if (!is_file($file) || (int)@filesize($file) > CS_MAX_TEMPLATE) return null;
  $raw = @file_get_contents($file, false, null, 0, CS_MAX_TEMPLATE + 1);
  if (!is_string($raw) || $raw === '' || strlen($raw) > CS_MAX_TEMPLATE || stripos($raw, '<!DOCTYPE') !== false || stripos($raw, '<!ENTITY') !== false) return null;
  return $raw;
}
/* A time as a date and its age as of now, ex. "Wed 2026-12-10 00:47 (41 h ago)" or "Thu 2026-12-11 04:30 (in 10 h)":
 * worked out when the page is shown, so a report from yesterday does not say "next Thu" or "54 min ago". */
function cs_when(int $t, int $now): string {
  $d = $now - $t; $a = abs($d);
  $age = $a < 60 ? 'now' : ($a < 5400 ? intdiv($a + 30, 60) . ' min' : ($a < 172800 ? intdiv($a + 1800, 3600) . ' h' : intdiv($a + 43200, 86400) . ' days'));
  return date('D Y-m-d H:i', $t) . ' (' . ($age === 'now' ? 'now' : ($d >= 0 ? "$age ago" : "in $age")) . ')';
}
/* A finding's fact as text: each {{at:unix time}} the check stored becomes cs_when() of now. */
function cs_fact($x, int $now): string {
  return (string)preg_replace_callback('/\{\{at:(\d{1,12})\}\}/', fn($m) => cs_when((int)$m[1], $now), (string)$x);
}
/* How old a report is, in words, ex. "41 h"; '' when its time cannot be read. */
function cs_age(string $iso, int $now): string {
  $t = strtotime($iso);
  // a report stamped later than now (the clock was set back since) has no age to show
  if ($t === false || $t > $now + 60) return '';
  $a = max(0, $now - $t);
  return $a < 5400 ? intdiv($a + 30, 60) . ' min' : ($a < 172800 ? intdiv($a + 1800, 3600) . ' h' : intdiv($a + 43200, 86400) . ' days');
}
/* ExtraParams as the shell would split them, or null when they use the shell for more than that. */
function cs_split_args(string $s): ?array {
  $out = []; $cur = ''; $in = false; $q = '';
  for ($i = 0, $n = strlen($s); $i < $n; $i++) {
    $ch = $s[$i];
    if ($q !== '') {
      if ($ch === $q) $q = '';
      // inside double quotes a backslash escapes only $ ` " \ and a newline; before anything else it stays
      elseif ($ch === '\\' && $q === '"' && $i + 1 < $n) $cur .= strpos("$`\"\\\n", $s[$i + 1]) !== false ? $s[++$i] : $ch;
      // inside double quotes the shell still expands $ and `: Unraid runs the parameters through one, this check does not
      elseif ($q === '"' && ($ch === '$' || $ch === '`')) return null;
      else $cur .= $ch;
    } elseif ($ch === '\'' || $ch === '"') { $q = $ch; $in = true; }
    // a backslash before a new line joins two lines, and one at the very end joins the parameters to whatever Unraid writes after them
    elseif ($ch === '\\') { if ($i + 1 >= $n || $s[$i + 1] === "\n" || $s[$i + 1] === "\r") return null; $cur .= $s[++$i]; $in = true; }
    // an unquoted new line ends the command for the shell, and a # at the start of a word makes the rest a comment:
    // the words after either are not what Docker gets, and anything added after a comment would be ignored
    elseif ($ch === "\n" || $ch === "\r" || ($ch === '#' && !$in)) return null;
    elseif (ctype_space($ch)) { if ($in) { $out[] = $cur; $cur = ''; $in = false; } }
    elseif (strpos(';|&$`<>()', $ch) !== false) return null;
    // unquoted * ? [ are file name patterns, a ~ at the start of a word or after = or : is a home folder and {a,b} a list: the shell
    // would change them, so they are not compared (quoted, the words could no longer mean what they meant)
    elseif (strpos('*?[', $ch) !== false || ($ch === '~' && (!$in || in_array(substr($cur, -1), ['=', ':'], true))) || ($ch === '{' && preg_match('/^\{[^\s{}]*(,|\.\.)[^\s{}]*\}/', substr($s, $i)))) return null;
    else { $cur .= $ch; $in = true; }
  }
  if ($q !== '') return null;
  if ($in) $out[] = $cur;
  return $out;
}
/* Extra Parameters as options, in order: key, the value (null for a flag) and the words as written. The key is the long
 * name; an option that can come more than once (-e, -v, --log-opt, ...) is keyed by its name and the part of the value
 * before "=" or ":", ex. "--log-opt max-size". A word that is not an option stays, under the key "". null: the parameters
 * use the shell for more than words (cs_split_args), so they are not compared. */
const CS_PARAM_ALIAS = ['-e' => '--env', '-l' => '--label', '-v' => '--volume', '-m' => '--memory', '-h' => '--hostname', '-p' => '--publish',
  '-u' => '--user', '-w' => '--workdir', '--net' => '--network'];
const CS_PARAM_FLAGS = ['--privileged', '--init', '--rm', '-t', '-i', '-d', '-it', '-ti', '--tty', '--interactive', '--detach', '--read-only',
  '--no-healthcheck', '--oom-kill-disable', '--publish-all', '-P'];
const CS_PARAM_MULTI = ['--env', '--label', '--volume', '--publish', '--device', '--mount', '--add-host', '--cap-add', '--cap-drop', '--sysctl',
  '--ulimit', '--tmpfs', '--security-opt', '--log-opt', '--dns', '--dns-search', '--dns-option', '--expose', '--group-add', '--link',
  '--env-file', '--label-file', '--device-cgroup-rule', '--storage-opt', '--attach', '--volumes-from'];
function cs_param_list(string $s): ?array {
  $w = cs_split_args($s);
  if ($w === null) return null;
  $out = [];
  for ($i = 0, $n = count($w); $i < $n; $i++) {
    $a = $w[$i];
    if ($a === '' || $a[0] !== '-' || $a === '-' || $a === '--') { $out[] = ['key' => '', 'value' => null, 'words' => [$a]]; continue; }
    $eq = strpos($a, '=');
    if ($eq !== false && strncmp($a, '--', 2) === 0) { $name = substr($a, 0, $eq); $val = substr($a, $eq + 1); $words = [$a]; }
    /* -eNAME=value and -lNAME=value in one word: Docker reads them as -e NAME=value; the key is the name, never the value */
    elseif (preg_match('/^-[el][A-Za-z_][A-Za-z0-9_.]*=/', $a)) { $name = substr($a, 0, 2); $val = substr($a, 2); $words = [$a]; }
    elseif (in_array($a, CS_PARAM_FLAGS, true) || $i + 1 >= $n || ($w[$i + 1] !== '' && $w[$i + 1][0] === '-')) { $name = $a; $val = null; $words = [$a]; }
    else { $name = $a; $val = $w[++$i]; $words = [$a, $val]; }
    $name = CS_PARAM_ALIAS[$name] ?? $name;
    /* --mount is told apart by its target (dst, destination or target); with none named, by its whole value */
    if ($name === '--mount' && $val !== null) $key = '--mount ' . (preg_match('/(?:^|,)(?:dst|destination|target)=([^,]*)/', $val, $mm) ? $mm[1] : $val);
    else $key = in_array($name, CS_PARAM_MULTI, true) && $val !== null ? $name . ' ' . preg_split('/[=:]/', $val, 2)[0] : $name;
    $out[] = ['key' => $key, 'value' => $val, 'words' => $words];
  }
  return $out;
}
/* Does a variable or option name look like it holds a secret? The rules of the template history index (App Chronicle
 * build.py secret_like(), FORMAT.md "secrets"): the name split into upper-case words, PASSWORD, TOKEN, API_KEY and the
 * like count, unless a word says the name describes the secret (PASSWORD_FILE, TOKEN_TTL) rather than holds it. */
const CS_SECRET_WORDS = ['PASSWORD', 'PASSWD', 'PASS', 'PWD', 'PASSPHRASE', 'SECRET', 'SECRETS', 'TOKEN', 'TOKENS', 'APIKEY',
  'CREDENTIAL', 'CREDENTIALS', 'CREDS', 'OTP', 'TOTP', 'WEBHOOK', 'DSN', 'PSK', 'PRIVATE'];
const CS_KEY_AFTER = ['API', 'ACCESS', 'SECRET', 'PRIVATE', 'LICENSE', 'LICENCE', 'AUTH', 'ENCRYPTION', 'CRYPT', 'SIGNING',
  'APP', 'CLIENT', 'MASTER', 'SESSION', 'JWT', 'HMAC', 'WG', 'WIREGUARD', 'ENC', 'SHARED', 'PRODUCT', 'SERIAL'];
const CS_NOT_SECRET = ['FILE', 'PATH', 'DIR', 'LENGTH', 'LEN', 'ENABLE', 'ENABLED', 'DISABLE', 'DISABLED', 'POLICY', 'EXPIRY',
  'EXPIRE', 'EXPIRES', 'TTL', 'TIMEOUT', 'MIN', 'MAX', 'REQUIRED', 'REQUIREMENTS', 'RESET', 'MODE', 'METHOD', 'HEADER',
  'COMPLEXITY', 'BYPASS', 'PASSTHROUGH', 'COMPASS', 'PASSIVE', 'PUBLIC', 'PUID', 'PGID', 'THROUGH', 'RANDOM', 'ALLOW', 'EMPTY',
  'VALIDITY', 'GENERATE', 'SKIP'];
const CS_NOT_SECRET_AFTER = ['TYPE', 'PORT', 'HOST', 'USER', 'USERNAME', 'NAME', 'TIME'];
const CS_DB_URL = ['DATABASE_URL', 'DB_URL', 'CONNECTION_STRING', 'DB_CONNECTION_STRING', 'MONGO_URL', 'MONGODB_URI'];
function cs_secret_name(string $name): bool {
  $n = (string)preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', trim($name));
  $w = array_values(array_filter(preg_split('/[^A-Za-z0-9]+/', strtoupper($n)), fn($x) => $x !== ''));
  if (!$w) return false;
  if (in_array(implode('_', $w), CS_DB_URL, true)) return true;
  if (array_intersect($w, CS_NOT_SECRET)) return false;
  $last = -1;
  foreach ($w as $i => $x) {
    $end = false;
    foreach (['APIKEY', 'SECRETKEY', 'PRIVATEKEY', 'AUTHKEY', 'ACCESSKEY'] as $e) if (substr($x, -strlen($e)) === $e) $end = true;
    if (in_array($x, CS_SECRET_WORDS, true) || ($x === 'KEY' && $i > 0 && in_array($w[$i - 1], CS_KEY_AFTER, true)) || $end) $last = $i;
  }
  return $last >= 0 && !array_intersect(array_slice($w, $last + 1), CS_NOT_SECRET_AFTER);
}
/* Is the value of this option (cs_param_list) one that is never shown: -e/--env or --label with a secret-like name, or a
 * --password, --token, --api-key, --secret, --auth-key or --credentials option (the index's SECRET_FLAGS). */
function cs_param_secret(array $o): bool {
  /* -eNAME=value in one word: Docker reads it as -e NAME=value */
  if (preg_match('/^-e([A-Za-z_][A-Za-z0-9_.]*)=/', (string)($o['words'][0] ?? ''), $m)) return cs_secret_name($m[1]);
  if ($o['value'] === null || $o['key'] === '') return false;
  if (preg_match('/^--(?:env|label) (.+)$/', (string)$o['key'], $m)) return cs_secret_name($m[1]);
  return preg_match('/^--(?:password|passwd|pass|token|api-?key|secret|auth-?key|credentials?)$/i', explode(' ', (string)$o['key'])[0]) === 1;
}
/* Parameters for the page: as written when nothing in them is secret-like; else option by option, with each secret-like
 * value shown as (hidden). Words that are not options are shown as (hidden) too when $positional is false (Post
 * Arguments: they are the command the container runs and can hold anything, ex. a token). */
function cs_param_shown(string $s, bool $positional = true): string {
  $l = cs_param_list($s);
  if ($l === null) return '(not shown: these use the shell)';
  $hide = fn($o) => cs_param_secret($o) || (!$positional && $o['key'] === '');
  if (!array_filter($l, $hide)) return $s;
  return implode(' ', array_map(function ($o) use ($hide) {
    if (!$hide($o)) return implode(' ', array_map('cs_shell_word', $o['words']));
    if ($o['key'] === '' || preg_match('/^-[el][^-]/', $o['words'][0])) return '(hidden)';
    $w0 = $o['words'][0]; $eq = strpos($w0, '=');
    $name = $eq !== false && strncmp($w0, '--', 2) === 0 ? substr($w0, 0, $eq) : $w0;
    $pre = preg_match('/^--(?:env|label) (.+)$/', $o['key'], $m) ? $m[1] . '=' : '';
    return count($o['words']) > 1 ? "$name $pre(hidden)" : "$name=$pre(hidden)";
  }, $l));
}
/* One word for the shell: as it is when it is plain, else in single quotes. */
function cs_shell_word(string $w): string { return $w !== '' && preg_match('~^[A-Za-z0-9_./:=,@%+\-]+$~', $w) ? $w : "'" . str_replace("'", "'\\''", $w) . "'"; }
