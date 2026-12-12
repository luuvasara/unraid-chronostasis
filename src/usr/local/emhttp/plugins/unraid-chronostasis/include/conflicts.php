<?php
/* unraid-chronostasis: plugin conflicts, detection only (prototype, branch "conflicts").
 *
 * READ-ONLY. Nothing here writes a file, runs a program, opens a device or reads under /mnt. It reads text files
 * under /boot (the flash drive, which does not spin), /var/log/plugins, /var/lib/pkgtools, /usr/local/emhttp,
 * /etc, /proc and /sys. So it cannot wake a disk: no smartctl, no hdparm, no /dev, no /mnt/disk*, no /mnt/user.
 * tests/conflicts-test.sh checks that under strace.
 *
 * Every path goes through p(), so the tests point $root at a directory laid out like the server.
 * Where each fact comes from is cited next to the code (Unraid webGUI master 6ed056248, 2026-11-18, unless noted).
 */

final class CcScan
{
  private string $root;
  private int $now;
  private array $kb;
  private array $findings = [];
  private array $notes = [];
  private array $pointers = [];     // Fix Common Problems check => findings it covers on this server
  private ?array $fcpCache = null;
  private ?array $records = null;   // pkgtools package records
  private ?array $plugins = null;   // installed plugins
  private ?array $code = null;      // plugin name => [[file, lineNo, text], ...] (bounded)

  const MAX_FILE = 1 << 20;        // a file larger than this is not read whole
  const MAX_CODE_FILES = 600;      // per plugin: files of its own web folder read for the static scans
  const MAX_CODE_BYTES = 262144;   // per file
  // webgui etc/rc.d/rc.local:103 (the two "quiet" ones, unraid.patch and its boot loader, are deleted without a trace)
  const OS_OBSOLETE = ['flash.remount', 'vfio.pci', 'dynamix.wireguard', 'dynamix.ssd.trim', 'dynamix.file.manager', 'gui.search', 'unlimited-width', 'proxy.editor', 'theme.engine', 'dark.theme'];
  const CODE_EXT = ['sh', 'bash', 'php', 'page', 'plg', 'py', 'inc', 'cron', 'pl'];
  // the update plugin of Unraid itself is not a third party changing Unraid's files
  const OS_PLUGINS = ['unRAIDServer'];
  const PATH = ['/usr/local/sbin', '/usr/local/bin', '/usr/sbin', '/sbin', '/usr/bin', '/bin'];

  public function __construct(string $root = '', ?array $kb = null, ?int $now = null)
  {
    $this->root = rtrim($root, '/');
    $this->now = $now ?? time();
    $this->kb = $kb ?? (json_decode((string)@file_get_contents(__DIR__ . '/conflicts-kb.json'), true) ?: ['entries' => []]);
  }

  /* ---------- reading, all bounded ---------- */

  private function p(string $path): string { return $this->root . $path; }

  private function read(string $path, int $max = self::MAX_FILE): ?string
  {
    $f = $this->p($path);
    if (!is_file($f) || !is_readable($f)) return null;
    $s = @filesize($f);
    if ($s !== false && $s > $max) { $this->notes[] = "skipped $path: larger than $max bytes"; return null; }
    $t = @file_get_contents($f, false, null, 0, $max);
    return $t === false ? null : $t;
  }

  private function lines(string $path): array
  {
    $t = $this->read($path);
    return $t === null ? [] : preg_split('/\r?\n/', $t);
  }

  private function glob(string $pattern, int $flags = 0): array
  {
    $n = strlen($this->root);
    return array_map(fn($f) => substr($f, $n), glob($this->p($pattern), $flags) ?: []);
  }

  /* A symlink chain resolved inside $root: an absolute target is taken as relative to $root, as on the server. */
  private function resolve(string $path): string
  {
    for ($i = 0; $i < 16 && is_link($this->p($path)); $i++) {
      $t = (string)readlink($this->p($path));
      $path = $t[0] === '/' ? $t : dirname($path) . '/' . $t;
      $path = preg_replace('#/(\./)+#', '/', $path);
      while (preg_match('#/[^/]+/\.\./#', $path)) $path = preg_replace('#/[^/]+/\.\./#', '/', $path, 1);
    }
    return $path;
  }

  private static function clean($v, int $max = 300): string
  {
    $v = is_scalar($v) ? (string)$v : '';
    $v = (string)preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', strip_tags(html_entity_decode($v, ENT_QUOTES)));
    return mb_substr(trim($v), 0, $max);
  }

  /* ---------- facts every detector shares ---------- */

  public function unraidVersion(): string
  {
    // /etc/unraid-version holds version="7.4.0"
    return preg_match('/version="([^"]+)"/', (string)$this->read('/etc/unraid-version'), $m) ? $m[1] : '';
  }

  /* Installed plugins: /var/log/plugins/<name>.plg (the plugin manager keeps a link per installed plugin). */
  public function plugins(): array
  {
    if ($this->plugins !== null) return $this->plugins;
    $this->plugins = [];
    foreach ($this->glob('/var/log/plugins/*.plg') as $f) {
      $name = basename($f, '.plg');
      $t = (string)$this->read($f);
      $ent = [];
      if (preg_match_all('/<!ENTITY\s+(\w+)\s+"([^"]*)"\s*>/', $t, $m, PREG_SET_ORDER))
        foreach ($m as $e) $ent[$e[1]] = $e[2];
      // entities refer to entities (&plugin; = "/boot/config/plugins/&name;" in the Realtek r8125 plugin's .plg): expand to a fixed point
      for ($i = 0; $i < 5; $i++) foreach ($ent as $k => $v) $ent[$k] = preg_replace_callback('/&(\w+);/', fn($y) => $y[1] === $k ? $y[0] : ($ent[$y[1]] ?? $y[0]), $v);
      $t = preg_replace_callback('/&(\w+);/', fn($y) => $ent[$y[1]] ?? $y[0], $t);
      $attr = [];
      if (preg_match('/<PLUGIN\b([^>]*)>/s', $t, $m) && preg_match_all('/(\w+)="([^"]*)"/', $m[1], $a, PREG_SET_ORDER))
        foreach ($a as $x) $attr[$x[1]] = preg_replace_callback('/&(\w+);/', fn($y) => $ent[$y[1]] ?? $y[0], $x[2]);
      // the plugin's own web folders: every /usr/local/emhttp/plugins/<dir> its .plg names, not Unraid's own
      $dirs = [];
      if (preg_match_all('#/usr/local/emhttp/plugins/([A-Za-z0-9._-]+)#', $t, $d))
        foreach (array_unique($d[1]) as $x) if (!$this->stockDir($x) || $x === $name) $dirs[] = $x;
      if (!$dirs && is_dir($this->p("/usr/local/emhttp/plugins/$name"))) $dirs[] = $name;
      $this->plugins[$name] = ['name' => $name, 'file' => $f, 'title' => self::clean($attr['name'] ?? $name, 80),
        'author' => self::clean($attr['author'] ?? '', 80), 'version' => self::clean($attr['version'] ?? '', 40),
        'url' => self::clean($attr['pluginURL'] ?? '', 400), 'dirs' => array_values(array_unique($dirs)), 'text' => $t,
        'folder' => self::clean($attr['name'] ?? $name, 80)];
    }
    ksort($this->plugins, SORT_STRING);
    // a folder named after another installed plugin is that plugin's, even when this .plg names it: Auto Update
    // Applications tests community.applications/Backup.page in its .plg and is not the owner of CA's code
    $owners = [];
    foreach ($this->plugins as $n => $p) { $owners[$n] = $n; $owners[$p['folder']] ??= $n; }
    foreach ($this->plugins as $n => &$p)
      $p['dirs'] = array_values(array_filter($p['dirs'], fn($d) => $d === $n || $d === $p['folder'] || !isset($owners[$d])));
    unset($p);
    return $this->plugins;
  }

  public function installed(string $name): bool { return isset($this->plugins()[$name]); }

  /* pkgtools records: one text file per installed package, "PACKAGE LOCATION:" then "FILE LIST:" (Slackware pkgtools). */
  public function records(): array
  {
    if ($this->records !== null) return $this->records;
    $this->records = [];
    foreach ($this->glob('/var/lib/pkgtools/packages/*') as $f) {
      $full = basename($f);
      // name-version-arch-build; a package packed without arch and build (radeontop-2023.02.22,
      // unraid-ltfs-2025.01.22, seen on a 7.4.0 test server) keeps its name and version, with no build
      if (!preg_match('/^(.+)-([^-]+)-([^-]+)-([^-]+)$/', $full, $s) && !preg_match('/^(.+)-([0-9][^-]*)()()$/', $full, $s)) continue;
      $loc = ''; $files = []; $in = false;
      foreach ($this->lines($f) as $l) {
        if (strpos($l, 'PACKAGE LOCATION:') === 0) $loc = trim(substr($l, 17));
        elseif ($l === 'FILE LIST:') $in = true;
        elseif ($in && $l !== '' && $l !== './' && substr($l, -1) !== '/' && strpos($l, 'install/') !== 0) $files[] = '/' . $l;
      }
      $this->records[$full] = ['name' => $s[1], 'version' => $s[2], 'build' => $s[4], 'location' => $loc, 'files' => $files];
    }
    return $this->records;
  }

  /* Which plugin put a package on the server, from its PACKAGE LOCATION. */
  public function origin(string $loc): array
  {
    if (preg_match('#^/boot/extra/#', $loc)) return ['kind' => 'boot-extra', 'who' => '/boot/extra', 'plugin' => null];
    if (preg_match('#^/boot/config/plugins/([^/]+)/#', $loc, $m)) {
      $dir = $m[1];
      if ($this->installed($dir)) return ['kind' => 'plugin', 'who' => $dir, 'plugin' => $dir];
      foreach ($this->plugins() as $n => $p)
        if ($p['folder'] === $dir || strpos($p['text'], "/boot/config/plugins/$dir/") !== false || strpos($p['text'], "/boot/config/plugins/$dir\"") !== false)
          return ['kind' => 'plugin', 'who' => $n, 'plugin' => $n];
      return ['kind' => 'orphan', 'who' => "/boot/config/plugins/$dir", 'plugin' => null];
    }
    if ($loc === '') return ['kind' => 'base', 'who' => 'Unraid', 'plugin' => null];
    return ['kind' => 'other', 'who' => $loc, 'plugin' => null];
  }

  /* Lines of each installed plugin's own code: its .plg and the text files of its web folders (bounded). */
  public function code(): array
  {
    if ($this->code !== null) return $this->code;
    $this->code = [];
    foreach ($this->plugins() as $n => $p) {
      $out = [];
      // Chronostasis itself only names commands and files in its own texts (seen on a test VM: "python3" in the
      // Plugins tab's help made it a python3 user); it runs none of them
      if ($n === 'unraid-chronostasis') { $this->code[$n] = []; continue; }
      foreach (preg_split('/\r?\n/', $p['text']) as $i => $l) $out[] = [$p['file'], $i + 1, $l];
      $count = 0;
      foreach ($p['dirs'] as $d) {
        $base = $this->p("/usr/local/emhttp/plugins/$d");
        if (!is_dir($base) || is_link($base)) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
          if (++$count > self::MAX_CODE_FILES) { $this->notes[] = "$n: only the first " . self::MAX_CODE_FILES . ' files were read'; break 2; }
          if ($f->isLink() || !$f->isFile() || $f->getSize() > self::MAX_CODE_BYTES) continue;
          // code only: data files (a CPE map naming python3, a rules JSON naming r8125.conf) are not use (live run 2026-12-06)
          $fn = $f->getFilename();
          $ext = strtolower(pathinfo($fn, PATHINFO_EXTENSION));
          if ($ext !== '' && !in_array($ext, self::CODE_EXT, true) && !preg_match('/^(rc\.|.*\.(sh|php)\.)/', $fn)) continue;
          $t = @file_get_contents($f->getPathname());
          if ($t === false || strpos($t, "\0") !== false) continue;
          if ($ext === '' && strncmp($t, '#!', 2) !== 0 && strpos($f->getPathname(), '/event/') === false) continue;
          $rel = substr($f->getPathname(), strlen($this->root));
          foreach (preg_split('/\r?\n/', $t) as $i => $l) $out[] = [$rel, $i + 1, $l];
        }
      }
      $this->code[$n] = $out;
    }
    return $this->code;
  }

  /* [plugin => [[file, line, text], ...]] for lines that match $rx and do not match $not. */
  private function grepCode(string $rx, string $not = ''): array
  {
    $hits = [];
    foreach ($this->code() as $n => $lines)
      foreach ($lines as $l)
        if (preg_match($rx, $l[2]) && ($not === '' || !preg_match($not, $l[2])) && !preg_match('/^\s*(#|\/\/|\*)/', $l[2]))
          $hits[$n][] = [$l[0], $l[1], self::clean($l[2], 200)];
    return $hits;
  }

  /* ---------- Unraid's own files, and what each plugin writes ---------- */

  /* Unraid's own web folders (webgui emhttp/plugins/ at 6ed056248), not third-party dynamix.* plugins such as
   * dynamix.cache.dirs. */
  public function stockDir(string $d): bool { return in_array($d, $this->kb['stock']['emhttp_dirs'] ?? ['dynamix'], true); }

  /* /usr/local/emhttp/webGui is a link to plugins/dynamix (webgui emhttp/webGui -> plugins/dynamix), so one file has
   * two names; this gives the one name. */
  public static function canon(string $path): string
  {
    return (string)preg_replace('#^/usr/local/emhttp/webGui/#', '/usr/local/emhttp/plugins/dynamix/', preg_replace('#/+#', '/', $path));
  }

  private ?array $stockSet = null;
  /* A file Unraid ships, from the exact lists in the knowledge base (webgui emhttp/plugins/*, sbin/*, etc/rc.d/*).
   * Exact files, not whole folders: plugins put their own files into Unraid's folders (CA's pre-hooks/CA_preHook,
   * FolderView Plus' post-hooks/00-folderview.plus-registration), and Unraid itself ships a disabled copy
   * (dynamix/DashboardCustomTileExample.page-). */
  public function stockFile(string $path): bool
  {
    $path = self::canon($path);
    if ($this->stockSet === null) {
      $this->stockSet = array_fill_keys($this->kb['stock']['files'] ?? [], true);
      foreach ($this->kb['stock']['emhttp_files'] ?? [] as $f) $this->stockSet["/usr/local/emhttp/plugins/$f"] = true;
    }
    if (preg_match('#^/usr/local/emhttp/plugins/([^/]+)/.#', $path, $m) && !isset($this->kb['stock']['emhttp_files']))
      return $this->stockDir($m[1]);   // an older knowledge base without the file list
    return isset($this->stockSet[$path]);
  }

  /* The stock file a backup copy belongs to: mover.old -> mover, OpenDevices.page- -> OpenDevices.page,
   * DockerClient.php.dpspeedup.orig -> DockerClient.php. Null when the path is not a backup name. */
  public function backupOf(string $path): ?string
  {
    foreach (['/\.[A-Za-z0-9]+\.orig$/', '/\.(orig|old|bak|backup|dist|save|sav)$/i', '/-$/', '/~$/', '/\.pre[-_][A-Za-z0-9.]+$/'] as $rx) {
      $base = (string)preg_replace($rx, '', $path);
      if ($base !== $path && $this->stockFile($base)) return self::canon($base);
    }
    return null;
  }

  private ?array $writes = null;
  public array $gated = [];   // [plugin => [target => where]]: writes skipped because they are for other Unraid versions
  /* What each plugin's code writes: [plugin => [[target, how, file, line], ...]]. A line counts when a path is the
   * target of a command that changes it (redirect, tee, sed -i, cp/mv/install/ln/rm, patch, PHP file functions,
   * sysctl -w, cpufreq-set), never when it is only read or tested. Shell variables set to a path in the same file
   * ("local file=/sys/.../no_turbo", "for f in /sys/.../scaling_governor") are followed. */
  public function writes(): array
  {
    if ($this->writes !== null) return $this->writes;
    $this->writes = []; $this->gated = [];
    $ver = $this->unraidVersion();
    foreach ($this->code() as $n => $lines) {
      $vars = []; $cur = ''; $sh = []; $php = [];
      foreach ($lines as $l) {
        if ($l[0] !== $cur || preg_match('#</?(FILE|INLINE)\b#', $l[2])) { if ($l[0] !== $cur) $vars = []; $cur = $l[0]; $sh = []; $php = []; }
        $t = $l[2];
        if (preg_match('/^\s*(#|\/\/|\*)/', $t)) continue;
        $gate = $this->versionGate($t, $sh, $php);
        if (preg_match_all('/(?:^|[\s;(])(?:local\s+|export\s+|readonly\s+|declare\s+\S+\s+)?([A-Za-z_][A-Za-z0-9_]*)=(["\']?)(\/[^"\'\s;)]+)\2/', $t, $m, PREG_SET_ORDER))
          foreach ($m as $x) $vars[$x[1]] = $x[3];
        if (preg_match('/\bfor\s+([A-Za-z_][A-Za-z0-9_]*)\s+in\s+["\']?(\/[^"\'\s;]+)/', $t, $x)) $vars[$x[1]] = $x[2];
        if (preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)\s*=\s*["\'](\/[^"\']+)["\']\s*;/', $t, $m, PREG_SET_ORDER)) foreach ($m as $x) $vars[$x[1]] = $x[2];
        $sub = fn($w) => preg_replace_callback('/\$\{?([A-Za-z_][A-Za-z0-9_]*)\}?/', fn($y) => $vars[$y[1]] ?? $y[0], trim($w, "\"' "));
        $out = [];
        // PHP
        if (preg_match_all('/\b(file_put_contents|copy|rename|unlink|symlink|fopen)\s*\(\s*([^,)]+)(?:,\s*([^,)]+))?/', $t, $m, PREG_SET_ORDER))
          foreach ($m as $x) {
            if ($x[1] === 'fopen' && !preg_match('/,\s*["\'][wax]/', $t)) continue;
            $arg = in_array($x[1], ['copy', 'rename', 'symlink'], true) ? ($x[3] ?? '') : $x[2];
            if ($x[1] === 'rename') $out[] = [$sub($x[2]), 'php rename'];
            $out[] = [$sub($arg), 'php ' . $x[1]];
          }
        // shell, one command at a time
        foreach (self::shellCommands($t) as [$w, $redir]) {
          foreach ($redir as $x) $out[] = [$sub($x), 'writes'];
          while ($w && in_array($w[0], ['if', 'elif', 'while', 'until', '!', '{', '(', 'exec', 'then', 'do', 'else', 'sudo'], true)) array_shift($w);
          $seg = implode(' ', $w);
          $cmd = basename($w[0] ?? '');
          $args = array_values(array_filter(array_slice($w, 1), fn($a) => $a !== '' && $a[0] !== '-'));
          if ($cmd === 'sed' && preg_match('/\s(-[a-zA-Z]*i\b|--in-place)/', $seg) && $args) $out[] = [$sub(end($args)), 'sed -i'];
          elseif (in_array($cmd, ['cp', 'install', 'ln'], true) && count($args) >= 2) $out[] = [$sub(end($args)), $cmd === 'ln' ? 'links over' : 'copies over'];
          elseif ($cmd === 'mv' && count($args) >= 2) { $out[] = [$sub($args[0]), 'moves away']; $out[] = [$sub(end($args)), 'moves over']; }
          elseif ($cmd === 'rm') foreach ($args as $a) $out[] = [$sub($a), 'removes'];
          elseif ($cmd === 'tee') foreach ($args as $a) $out[] = [$sub($a), 'writes'];
          elseif ($cmd === 'patch') foreach ($args as $a) $out[] = [$sub($a), 'patch'];
          elseif ($cmd === 'sysctl' && preg_match('/\s-w\s+([a-z0-9_.]+)=/', $seg, $x)) $out[] = ['sysctl:' . $x[1], 'sysctl -w'];
          elseif ($cmd === 'cpufreq-set' || ($cmd === 'cpupower' && strpos($seg, 'frequency-set') !== false)) $out[] = ['cpufreq:governor', $cmd];
          elseif ($cmd === 'nvme' && preg_match('/set-feature.*-f\s*0x0?c\b/i', $seg)) $out[] = ['nvme:apst', 'nvme set-feature'];
        }
        // a write in a branch for other Unraid versions does not happen here (Mover Tuning backs up mover only below
        // 7.2.1; on 7.3.6 test servers its mover has no .old copy)
        if ($gate !== '' && $ver !== '' && !version_compare($ver, ltrim($gate, '<>='), $gate[0] === '<' ? '<' : '>=')) {
          foreach ($out as [$target]) if (($target[0] ?? '') === '/') $this->gated[$n][$target][] = ["$l[0]:$l[1]", $gate];
          continue;
        }
        foreach ($out as [$target, $how]) if ($target !== '' && ($target[0] === '/' || (int)strpos($target, ':') > 0))
          $this->writes[$n][] = [$target, $how, $l[0], $l[1], $gate];
      }
    }
    return $this->writes;
  }

  /* The Unraid version a line of code runs on, when it sits in a branch on the version: "<7.2.1" or ">=7.2.1", else ''.
   * Two common forms only: shell "if version_ge \"$UNRAID_VERSION\" \"7.2.1\"; then ... else ... fi" (Mover Tuning's
   * .plg) and PHP "if ( version_compare($version['version'],\"6.7.9\",\"<\") ) { ... }" (Auto Update
   * Applications' .plg). Other version tests are not followed: their writes count on every version. */
  private function versionGate(string $t, array &$sh, array &$php): string
  {
    // shell: a stack of [gate if true, gate if false, which branch]
    // also after other tests joined with && (Mover Tuning's removal: "if [[ -n \"$UNRAID_VERSION\" ]] && ! version_ge
    // \"$UNRAID_VERSION\" \"7.2.1\"; then"): the then-branch keeps the gate, the else-branch is unknown
    if (preg_match('/^\s*(el)?if\s+(.*?(?:&&|&amp;&amp;)\s*)?(!\s+)?version_(ge|gt|lt|le)\s+\S+\s+["\']?([0-9][0-9.]*)/', $t, $m)
        && strpos($m[2], '||') === false) {
      $ge = (in_array($m[4], ['ge', 'gt'], true) xor $m[3] !== '');   // xor binds looser than =
      $g = [$ge ? ">={$m[5]}" : "<{$m[5]}", $m[2] !== '' ? '' : ($ge ? "<{$m[5]}" : ">={$m[5]}"), 0];
      if ($m[1]) { if ($sh) $sh[count($sh) - 1] = ['', '', 0]; }   // elif: the rest of the chain is not followed
      elseif (!preg_match('/\bfi\b/', $t)) $sh[] = $g;
    } elseif (preg_match('/^\s*if\s+[^(]/', $t) && !preg_match('/\bfi\b/', $t)) $sh[] = ['', '', 0];
    elseif (preg_match('/^\s*else\b/', $t) && $sh) $sh[count($sh) - 1][2] = 1;
    elseif (preg_match('/^\s*fi\b/', $t)) array_pop($sh);
    // PHP: a stack of [gate, brace depth at which it ends]
    $open = substr_count($t, '{'); $close = substr_count($t, '}');
    if (preg_match('/\bif\s*\(\s*version_compare\s*\(\s*\$[^,]*version[^,]*,\s*["\']([0-9][0-9.a-z-]*)["\']\s*,\s*["\'](<|lt|<=|le|>=|ge|>|gt)["\']\s*\)\s*\)/i', $t, $m)) {
      $lt = in_array($m[2], ['<', 'lt', '<=', 'le'], true);
      $php[] = [$lt ? "<{$m[1]}" : ">={$m[1]}", 0, 0, 0];
    }
    $g = '';
    foreach ($sh as $f) if ($f[$f[2]] !== '') $g = $f[$f[2]];
    foreach ($php as $i => $f) {
      if ($g === '') $g = $f[0];
      $php[$i][2] += $open - $close;
      if ($open) $php[$i][1] = 1;
      $php[$i][3]++;
    }
    // ends when its braces close; a test without braces on its own or the next line ("if (...) exit(1);") is dropped
    $php = array_values(array_filter($php, fn($f) => $f[1] ? $f[2] > 0 : $f[3] < 2));
    return $g;
  }

  /* One line of shell as commands: [[words], [redirect targets]] per command, split on ; && || | outside quotes, with
   * quotes kept out of the split (sed -i "s/sleep(1);/sleep(3);/" FILE is one command). Words keep their quotes off. */
  public static function shellCommands(string $line): array
  {
    $cmds = []; $words = []; $redir = []; $cur = ''; $q = ''; $has = false; $toRedir = false;
    $flushWord = function () use (&$cur, &$words, &$redir, &$has, &$toRedir) {
      if ($has) { if ($toRedir) { $redir[] = $cur; $toRedir = false; } else $words[] = $cur; }
      $cur = ''; $has = false;
    };
    $flushCmd = function () use (&$cmds, &$words, &$redir, $flushWord) { $flushWord(); if ($words || $redir) $cmds[] = [$words, $redir]; $words = []; $redir = []; };
    $n = strlen($line);
    for ($i = 0; $i < $n; $i++) {
      $c = $line[$i];
      if ($q !== '') { if ($c === $q) $q = ''; elseif ($c === '\\' && $q === '"' && $i + 1 < $n) $cur .= $line[++$i]; else $cur .= $c; continue; }
      if ($c === '"' || $c === "'") { $q = $c; $has = true; continue; }
      if ($c === '#' && !$has) break;
      if ($c === ' ' || $c === "\t") { $flushWord(); continue; }
      if ($c === ';' || $c === '|' || ($c === '&' && ($line[$i + 1] ?? '') === '&')) { $flushCmd(); if ($c !== ';' && ($line[$i + 1] ?? '') === $c) $i++; continue; }
      if ($c === '>' ) {
        $fd = $has && preg_match('/^[0-9&]$/', $cur);
        if ($fd) { $cur = ''; $has = false; } else $flushWord();
        if (($line[$i + 1] ?? '') === '>') $i++;
        if (($line[$i + 1] ?? '') === '&') { $i++; continue; }   // >&2 is not a file
        if (!$fd) $toRedir = true; else $toRedir = 'fd';
        continue;
      }
      if ($c === '<') { $flushWord(); continue; }
      $cur .= $c; $has = true;
    }
    $flushCmd();
    // a redirect of fd 2 (2>/dev/null) is noise, not a change
    foreach ($cmds as &$x) $x[1] = array_values(array_filter($x[1], fn($r) => $r !== '/dev/null' && $r !== ''));
    return $cmds;
  }

  /* ---------- the report ---------- */

  /* A fact is a string, or [string, [shown name => full path]] when it shortens a path or names a package: the page
   * puts the full path in a tooltip of the short name (2026.12.12: "listings like this need to contain the full path
   * as tooltips"). The report keeps the text as before in 'facts' and the full paths by fact index in 'paths'. */
  private function add(string $class, string $severity, string $key, string $title, array $facts, ?string $kbId = null, array $extra = []): void
  {
    $paths = [];
    foreach (array_values($facts) as $i => $x) if (is_array($x)) {
      $m = array_filter((array)($x[1] ?? []), fn($v, $k) => is_string($v) && $v !== '' && $v[0] === '/' && (string)$k !== '', ARRAY_FILTER_USE_BOTH);
      if ($m) $paths[$i] = $m;
    }
    $facts = array_map(fn($x) => is_array($x) ? (string)($x[0] ?? '') : (string)$x, array_values($facts));
    if ($paths) $extra['paths'] = $paths;
    $kb = $kbId ? ($this->kbEntry($kbId) ?? []) : ($this->kb['classes'][$class] ?? []);
    // Fix Common Problems first: when the installed FCP has the check that covers this finding (its function is in
    // FCP's own code), the page gives a one-line pointer to FCP's result instead of a second copy of the finding
    $check = (string)($kb['fcp_check'] ?? '');   // $kb is the class text only when the finding has no entry of its own
    if ($check !== '') {
      $fcp = $this->fcp();
      if (in_array($check, $fcp['checks'], true)) {
        $this->pointers[$check] ??= ['check' => $check, 'fcp' => $fcp['version'], 'titles' => [], 'covers' => []];
        array_push($this->pointers[$check]['covers'], ...(array)($kb['covers_error'] ?? []));
        if (count($this->pointers[$check]['titles']) < 5) $this->pointers[$check]['titles'][] = $title;
        return;
      }
      $facts[] = $fcp['installed'] ? "Fix Common Problems {$fcp['version']} does not check this yet (no $check in its scan list)" : 'Fix Common Problems is not installed; it does not check this';
      $extra['fcpMissing'] = $check;
    }
    // the plugin versions the knowledge base entry was seen in: an installed version that is newer still gets the
    // finding, marked as not yet checked (Unraid compares plugin versions as strings, plugin script:645, 763)
    $unverified = false;
    foreach ((array)($kb['verified'] ?? []) as $plg => $vers) {
      // only for a plugin this finding names (an entry can list several plugins, a finding is about some of them)
      if (!$this->installed((string)$plg) || !is_array($vers) || !$vers || !preg_match('/(^|[\s(])' . preg_quote((string)$plg, '/') . '([\s.,;:)]|$)/', $title . ' ' . implode(' ', $facts))) continue;
      $have = $this->plugins()[$plg]['version'];
      usort($vers, 'strcmp'); $top = (string)end($vers);
      if ($have === '' || in_array($have, $vers, true)) continue;
      if (strcmp($have, $top) > 0) { $facts[] = "$plg: seen in $top; not yet checked in $have, so it may be fixed"; $unverified = true; }
      else $facts[] = "$plg: seen in " . implode(', ', $vers) . "; this server has $have";
    }
    if ($unverified) $extra['unverified'] = true;
    $this->findings[] = [
      'class' => $class, 'severity' => $severity, 'key' => $key, 'title' => $title, 'facts' => array_values($facts),
      'kb' => $kbId, 'why' => $kb['why'] ?? '', 'example' => $kb['example'] ?? '', 'resolution' => $kb['resolution'] ?? [],
      'undo' => $kb['undo'] ?? '', 'sources' => $kb['sources'] ?? [], 'fcp' => $kb['fcp'] ?? '',
    ] + $extra;
  }

  /* The checks the installed Fix Common Problems runs: a function in include/tests.php whose name is also in the
   * list of scripts/scan.php, on a line that is not commented out (FCP main 8427246 keeps "extraPackages" defined
   * but commented out there, scan.php:162, so it does not run). Read as text, never run. */
  public function fcp(): array
  {
    if ($this->fcpCache !== null) return $this->fcpCache;
    $p = $this->plugins()['fix.common.problems'] ?? null;
    $checks = [];
    $base = '/usr/local/emhttp/plugins/fix.common.problems';
    if ($p && preg_match_all('/^\s*function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/m', (string)$this->read("$base/include/tests.php", 4 << 20), $m)) {
      $listed = [];
      foreach ($this->lines("$base/scripts/scan.php") as $l)
        if (!preg_match('#^\s*(//|\#|\*)#', $l) && preg_match_all('/["\']([A-Za-z_][A-Za-z0-9_]*)["\']/', $l, $x)) foreach ($x[1] as $n) $listed[$n] = true;
      $checks = array_values(array_filter(array_unique($m[1]), fn($n) => isset($listed[$n])));
    }
    return $this->fcpCache = ['installed' => (bool)$p, 'version' => $p['version'] ?? '', 'checks' => $checks];
  }

  private function kbEntry(string $id): ?array
  {
    foreach ($this->kb['entries'] ?? [] as $e) if (($e['id'] ?? '') === $id) return $e;
    return null;
  }

  /* Each detector by the label "What is checked" gives it on the Plugins tab (plugins.php CC_CHECKS): a note names
   * the check the reader can find, never the method (tests/plugins-text-test.php keeps the two lists in step). */
  const CHECK_LABEL = ['runtimes' => 'Shared commands', 'feedStatus' => 'Apps status', 'rules' => 'Known pairs',
    'smartPollers' => 'Disk polling', 'fuseLayers' => 'Share layers', 'webguiPatchers' => 'Unraid files changed by plugins',
    'fileCollisions' => 'Same file', 'unraidFiles' => 'Unraid files in plugin packages', 'systemDirs' => 'System folders',
    'sharedPackages' => 'Shared packages', 'perlModules' => 'Perl modules', 'modprobe' => 'Drivers', 'tweaks' => 'Same setting',
    'cron' => 'Schedules', 'flashWriters' => 'Flash writes', 'leftovers' => 'Leftovers', 'ports' => 'Ports'];

  public function run(?array $only = null): array
  {
    $all = ['runtimes', 'feedStatus', 'rules', 'smartPollers', 'fuseLayers', 'webguiPatchers', 'fileCollisions',
            'unraidFiles', 'systemDirs', 'sharedPackages', 'perlModules', 'modprobe', 'tweaks', 'cron', 'flashWriters', 'leftovers', 'ports'];
    foreach ($all as $d) if ($only === null || in_array($d, $only, true)) {
      try { $this->$d(); } catch (Throwable $e) { $this->notes[] = 'The check "' . (self::CHECK_LABEL[$d] ?? $d) . '" stopped: ' . $e->getMessage(); }
    }
    $order = ['error' => 0, 'warning' => 1, 'notice' => 2, 'info' => 3];
    usort($this->findings, fn($a, $b) => [$order[$a['severity']], $a['class'], $a['key']] <=> [$order[$b['severity']], $b['class'], $b['key']]);
    // the id each finding gets in Copy report: a name that is not public (not in the feed, not Lime Technology's)
    // or a package name is replaced, so a private plugin's name never leaves the page
    $pub = $this->publicNames();
    foreach ($this->findings as &$f) $f['shareKey'] = self::shareKey($f['key'], $pub);
    unset($f);
    $kbOld = [];
    foreach ($this->kb['entries'] ?? [] as $e) if (($e['recheck'] ?? '9999') < date('Y-m-d', $this->now)) $kbOld[] = $e['id'];
    // schema 2 (2026.12.11c): times in facts are {{at:unix time}}, written out when the page is shown
    return ['schema' => 2, 'time' => date('c', $this->now), 'unraid' => $this->unraidVersion(),
      'plugins' => count($this->plugins()), 'kbUpdated' => $this->kb['updated'] ?? '', 'kbDue' => $kbOld,
      'findings' => $this->findings, 'notes' => $this->notes, 'list' => $this->pluginList(), 'fcpPointers' => array_values($this->pointers)];
  }

  /* Plugin names anyone can look up: the .plg file names in the Community Applications feed and Lime Technology's. */
  public function publicNames(): array
  {
    $pub = array_flip($this->kb['official_plugins'] ?? []);
    foreach ($this->feed()['apps'] as $a)
      if (is_string($a['PluginURL'] ?? null) && preg_match('#/([A-Za-z0-9._-]+)\.plg$#', $a['PluginURL'], $m)) $pub[$m[1]] = true;
    return $pub;
  }

  public static function shareKey(string $key, array $pub): string
  {
    if (preg_match('/^(orphan|dup|files|replaced|unraidfile-gone|unraidfile|rootpkg|perlxs|sharedpkg)-/', $key, $m)) return "$m[1]-(package)";
    if (preg_match('/^err-(.+)\.plg$/', $key, $m)) return isset($pub[$m[1]]) ? $key : 'err-(private plugin)';
    if (preg_match('/^flash-(.+)$/', $key, $m)) return isset($pub[$m[1]]) ? $key : 'flash-(private plugin)';
    return $key;
  }

  /* Installed plugins for the copyable report: name, version, and whether the name is public (its .plg is in the
   * Community Applications feed, or it is one of Lime Technology's). A private plugin's name stays on the server. */
  public function pluginList(): array
  {
    $pub = $this->publicNames();
    $out = [];
    foreach ($this->plugins() as $n => $p) $out[] = ['name' => $n, 'version' => $p['version'], 'public' => isset($pub[$n])];
    return $out;
  }

  /* ---------- 1. shared runtimes ---------- */

  /* Who provides a command: Python Toolkit wrapper, a package record (file list, or a doinst.sh link), or unknown. */
  public function provider(string $cmd): ?array
  {
    foreach (self::PATH as $dir) {
      $p = "$dir/$cmd";
      if (!file_exists($this->p($p)) && !is_link($this->p($p))) continue;
      $r = $this->resolve($p);
      $head = (string)@file_get_contents($this->p($r), false, null, 0, 400);
      if (preg_match('/^# python\.toolkit:([a-f0-9]{8}):/m', $head, $m))   // Toolkit helper_commands.php:3-17
        return ['path' => $p, 'resolved' => $r, 'kind' => 'plugin', 'who' => 'python.toolkit', 'plugin' => 'python.toolkit', 'pkg' => "wrapper of instance {$m[1]}"];
      foreach ($this->records() as $full => $rec)
        if (array_intersect([$p, $r], $rec['files'])) return ['path' => $p, 'resolved' => $r, 'pkg' => $full] + $this->origin($rec['location']);
      // makepkg turns links into doinst.sh lines: ( cd usr/bin ; ln -sf python3.12 python3 )
      $rel = ltrim(dirname($p), '/');
      foreach ($this->glob('/var/lib/pkgtools/scripts/*') as $s) {
        if (preg_match('#\( *cd ' . preg_quote($rel, '#') . ' *; *[^)]*ln -sf [^ ]+ ' . preg_quote($cmd, '#') . ' *\)#', (string)$this->read($s))) {
          $rec = $this->records()[basename($s)] ?? null;
          return ['path' => $p, 'resolved' => $r, 'pkg' => basename($s)] + ($rec ? $this->origin($rec['location']) : ['kind' => 'unknown', 'who' => '?', 'plugin' => null]);
        }
      }
      return ['path' => $p, 'resolved' => $r, 'kind' => 'unknown', 'who' => 'no package record', 'plugin' => null, 'pkg' => ''];
    }
    return null;
  }

  private function runtimes(): void
  {
    $rt = $this->kb['runtimes'] ?? [];
    foreach ($rt as $cmd => $info) {
      $prov = $this->provider($cmd);
      // consumers: the knowledge base list, plus any installed plugin whose code calls the command
      $cons = [];
      foreach ($info['consumers'] ?? [] as $c) if ($this->installed($c['plugin'])) $cons[$c['plugin']] = $c['note'] ?? 'listed in the knowledge base';
      $rx = '#(^|[\s;&|(`"\'])(/usr/bin/(env +)?)?' . preg_quote($cmd, '#') . '([\s;&|)`"\']|$)|^\#!\S*' . preg_quote($cmd, '#') . '\b#';
      foreach ($this->grepCode($rx, '/\b(command -v|which|type)\s+' . preg_quote($cmd, '/') . '|' . preg_quote($cmd, '/') . '-[0-9]/') as $n => $h)
        if (!isset($cons[$n]) && $n !== ($prov['plugin'] ?? '') && !in_array($n, $info['providers_plugins'] ?? [], true))
          $cons[$n] = "{$h[0][0]}:{$h[0][1]}";
      // every package of this runtime that some plugin or /boot/extra would install at boot
      $cands = [];
      foreach (array_merge($this->glob('/boot/extra/*.t?z'), $this->glob('/boot/config/plugins/*/*.t?z'), $this->glob('/boot/config/plugins/*/*/*.t?z')) as $f)
        if (preg_match('/^' . ($info['package'] ?? preg_quote($cmd, '/')) . '-[0-9]/', basename($f))) {
          $o = $this->origin($f);
          $cands[$o['who']][] = $f;
        }
      $facts = [];
      if ($prov) $facts[] = ["$cmd is {$prov['path']}" . ($prov['resolved'] !== $prov['path'] ? " ({$prov['resolved']})" : '') . ", from " . $this->whoText($prov), $this->whoPaths($prov)];
      foreach ($cons as $c => $why) $facts[] = "used by $c ($why)";
      $eos = $prov && $prov['plugin'] ? ($info['end_of_support'][$prov['plugin']] ?? null) : null;
      if (!$prov && $cons) {
        $this->add('runtime', 'warning', "$cmd-missing", "$cmd is missing, and " . count($cons) . ' installed plugin(s) use it', $facts, $info['kb_missing'] ?? null);
        continue;
      }
      if (!$prov) continue;
      // the commands that belong with it (pip3, pip for python3) from another interpreter: pip then installs
      // modules this python3 cannot import (Python Toolkit's pip wrapper runs its own instance: helper_commands.php:527-536 at f5e4277)
      $split = [];
      foreach ($info['companions'] ?? [] as $c) {
        $pc = $this->provider($c);
        if (!$pc) continue;
        $a = $this->interpreter($prov, $cmd); $b = $this->interpreter($pc, $cmd);
        if ($a !== '' && $b !== '' && $a !== $b) $split[] = ["$c is {$pc['path']}" . ($pc['resolved'] !== $pc['path'] ? " ({$pc['resolved']})" : '') . ', from ' . $this->whoText($pc) . ', and runs ' . self::interpText($b) . ', not ' . self::interpText($a), $this->whoPaths($pc)];
      }
      $names = array_map(fn($x) => strtok($x[0], ' '), $split);
      if ($split) $this->add('runtime', 'warning', "$cmd-split", implode(' and ', $names) . ' install' . (count($names) > 1 ? '' : 's') . " modules for another $cmd than the one that runs",
        array_merge(array_slice($facts, 0, 1), $split), $info['kb_split'] ?? null);
      if ($eos) $this->add('runtime', 'warning', "$cmd-eos", "$cmd comes from {$prov['plugin']}, which reached its end of support on {$eos['date']}", array_merge($facts, ["end of support: {$eos['source']}"]), $info['kb_eos'] ?? null);
      if ($prov['kind'] === 'orphan') $this->add('runtime', 'warning', "$cmd-orphan", "$cmd comes from a folder no installed plugin owns", $facts, $info['kb_orphan'] ?? null);
      if ($prov['kind'] === 'plugin' && !in_array($prov['plugin'], $info['providers_plugins'] ?? [], true) && $cons)
        $this->add('runtime', 'notice', "$cmd-side-effect", "$cmd comes with {$prov['plugin']}, a plugin with another purpose; " . count($cons) . ' other plugin(s) use it', array_merge($facts, ["removing {$prov['plugin']} removes $cmd for the plugins above"]), $info['kb_side'] ?? null);
      if (count($cands) > 1) {
        $order = $this->bootOrder(array_keys($cands));
        $this->add('runtime', 'notice', "$cmd-several", count($cands) . " places would install their own $cmd at boot", array_merge(
          array_map(fn($w) => ["$w: " . implode(', ', array_map('basename', $cands[$w])), array_combine(array_map('basename', $cands[$w]), $cands[$w])], array_keys($cands)),
          ['install order at boot: ' . implode(' then ', $order) . ' (rc.local:190-192 installs /boot/extra first, then rc.local:224-230 every .plg in name order)'],
          $prov ? [['running now: ' . $this->whoText($prov), $this->whoPaths($prov)]] : []), $info['kb_several'] ?? null);
      }
    }
  }

  /* Which interpreter a command runs: "toolkit:<instance>" for a Python Toolkit wrapper (its marker line,
   * helper_commands.php:514 at f5e4277), else the resolved file of the interpreter itself, or of a script's #! line
   * (#!/usr/bin/python3.12, #!/usr/bin/env python3). '' when it cannot be told. */
  private function interpreter(array $prov, string $runtime): string
  {
    if (preg_match('/^wrapper of instance ([a-f0-9]{8})$/', (string)($prov['pkg'] ?? ''), $m)) return "toolkit:$m[1]";
    $base = basename($prov['resolved']);
    if (preg_match('/^' . preg_quote($runtime, '/') . '(\.[0-9]+)*$/', $base)) return 'file:' . $prov['resolved'];
    $head = (string)@file_get_contents($this->p($prov['resolved']), false, null, 0, 256);
    if (!preg_match('/^#!\s*(\S+)(?:\s+(\S+))?/', $head, $m)) return '';
    if (basename($m[1]) === 'env' && !empty($m[2])) { $p = $this->provider($m[2]); return $p ? 'file:' . $p['resolved'] : ''; }
    if (!preg_match('/^' . preg_quote($runtime, '/') . '(\.[0-9]+)*$/', basename($m[1]))) return '';
    return 'file:' . $this->resolve($m[1]);
  }

  private static function interpText(string $i): string
  {
    return strpos($i, 'toolkit:') === 0 ? 'Python Toolkit instance ' . substr($i, 8) : substr($i, 5);
  }

  private function whoText(array $p): string
  {
    switch ($p['kind']) {
      case 'plugin': return "the plugin {$p['plugin']}" . ($p['pkg'] ? " (package {$p['pkg']})" : '');
      case 'boot-extra': return "/boot/extra (package {$p['pkg']}), which no plugin removes";
      case 'orphan': return "{$p['who']} (package {$p['pkg']}), a folder of a plugin that is no longer installed";
      case 'base': return 'Unraid itself';
      default: return "{$p['who']}" . (!empty($p['pkg']) ? " (package {$p['pkg']})" : '');
    }
  }

  /* The package record of an installed package: records() reads them in /var/lib/pkgtools/packages (on Slackware 15
   * and Unraid 7 /var/log/packages is a link to that folder). Shown as the tooltip of the package name. */
  const RECORDS = '/var/lib/pkgtools/packages';
  private function recPath(string $full): array { return $full !== '' && isset($this->records()[$full]) ? [$full => self::RECORDS . "/$full"] : []; }
  /* The full paths of the names whoText() shortens: the package of a provider. */
  private function whoPaths(array $p): array { return $this->recPath((string)($p['pkg'] ?? '')); }

  /* rc.local:190-192 installs /boot/extra, then :214-230 dynamix.unraid.net.plg, then $CONFIG/plugins/*.plg in glob order.
   * Glob order follows the collation of the boot shell (C at boot is an inference: uppercase names before lowercase). */
  private function bootOrder(array $who): array
  {
    usort($who, function ($a, $b) {
      $ka = $a === '/boot/extra' ? 0 : ($a === 'dynamix.unraid.net' ? 1 : 2);
      $kb = $b === '/boot/extra' ? 0 : ($b === 'dynamix.unraid.net' ? 1 : 2);
      return [$ka, strcmp($a, $b)] <=> [$kb, 0];
    });
    return $who;
  }

  /* ---------- 2. retired, deprecated, blacklisted, MaxVer, requirements (CA feed) ---------- */

  /* The CA feed as cached on the server: Fix Common Problems keeps the raw feed (fix.common.problems paths.php:27,
   * scan.php:72-76); Community Applications keeps its processed list (community.applications paths.php:69). */
  private ?array $feedCache = null;
  public function feed(): array
  {
    if ($this->feedCache !== null) return $this->feedCache;
    return $this->feedCache = $this->readFeed();
  }

  private function readFeed(): array
  {
    // Fix Common Problems' copy, Community Applications' copy, then the one Chronostasis' own template check downloads
    foreach (['/tmp/fix.common.problems/templates.json', '/tmp/community.applications/tempFiles/templates_new.json', '/tmp/unraid-chronostasis/feed.json'] as $f) {
      $j = json_decode((string)$this->read($f, 64 << 20), true);
      if (!is_array($j)) continue;
      $list = $j['applist'] ?? (array_is_list($j) ? $j : []);
      unset($j);
      $apps = [];
      foreach ($list as $a) if (is_array($a) && !empty($a['Plugin'])) { unset($a['Overview'], $a['Description'], $a['Config'], $a['Changes']); $apps[] = $a; }
      unset($list);
      if ($apps) return ['file' => $f, 'age' => $this->now - (int)@filemtime($this->p($f)), 'apps' => $apps];
    }
    return ['file' => '', 'age' => 0, 'apps' => []];
  }

  /* Neutral facts on a feed entry, for comparing candidates: in CA since, last version, downloads, minimum Unraid,
   * project page. Only what the feed holds (FirstSeen, pluginVersion, downloads, MinVer, Project). */
  public static function feedFacts(array $b): string
  {
    $f = [];
    if (!empty($b['FirstSeen']) && is_numeric($b['FirstSeen'])) $f[] = 'in CA since ' . gmdate('Y-m-d', (int)$b['FirstSeen']);
    if (!empty($b['pluginVersion'])) $f[] = 'version ' . self::clean($b['pluginVersion'], 30);
    if (isset($b['downloads']) && is_numeric($b['downloads'])) $f[] = (int)$b['downloads'] . ' downloads in CA';
    if (!empty($b['MinVer'])) $f[] = 'needs Unraid ' . self::clean($b['MinVer'], 20) . ' or newer';
    if (!empty($b['Project'])) $f[] = 'project ' . self::clean($b['Project'], 200);
    return $f ? ': ' . implode(', ', $f) : '';
  }

  /* GitHub repository name of a plugin URL, without the owner: raw.githubusercontent.com/<owner>/<repo>/... and
   * github.com/<owner>/<repo>/... give "<repo>" in lower case; other hosts give ''. */
  public static function repoOf(string $u): string
  {
    return preg_match('#^https?://(?:raw\.githubusercontent\.com|github\.com)/[^/]+/([^/]+)/#i', $u, $m) ? strtolower($m[1]) : '';
  }

  private function feedStatus(): void
  {
    $feed = $this->feed();
    $ver = $this->unraidVersion();
    // Unraid itself retires these: rc.local:103-127 moves their .plg to plugins-error at boot
    foreach (self::OS_OBSOLETE as $o)
      if (is_file($this->p("/boot/config/plugins-error/$o.plg")))
        $this->add('retired', 'info', "os-$o", "Unraid retired $o: its feature is built in now", ["/boot/config/plugins-error/$o.plg (moved there at boot by rc.local:103-127)"], 'os-obsolete');
    if (!$feed['apps']) { $this->notes[] = 'No Community Applications feed is on this server yet, so the checks of what Community Applications says about each plugin were skipped. Press Check now on the Check tab once (it downloads the feed), or open Apps, then check plugins again.'; return; }
    if ($feed['age'] > 7 * 86400) $this->notes[] = "The cached feed {$feed['file']} is " . intdiv($feed['age'], 86400) . ' days old.';
    $byUrl = []; $byBase = []; $byRepo = [];
    foreach ($feed['apps'] as $a) {
      $u = (string)($a['PluginURL'] ?? '');
      if ($u === '') continue;
      $byUrl[$u] = $a; $byBase[basename($u)][] = $a;
      if ($r = self::repoOf($u)) $byRepo[$r][] = $a;
    }
    foreach ($this->plugins() as $n => $p) {
      $a = $byUrl[$p['url']] ?? null;
      if (!$a) continue;   // "not known to CA" is Fix Common Problems' own check (tests.php:2119)
      $name = self::clean($a['Name'] ?? $n, 80);
      $mod = self::clean($a['ModeratorComment'] ?? '', 400);
      $ca = self::clean($a['CAComment'] ?? '', 400);
      $facts = ["feed entry: $name by " . self::clean($a['Author'] ?? '', 60) . " ({$p['url']})"];
      if ($mod !== '') $facts[] = "moderator comment: $mod";
      if ($ca !== '') $facts[] = "CA comment: $ca";
      $alts = [];
      // the same plugin from another maintainer: the same .plg file name (Mover Tuning), or a fork of the same
      // repository with a new file name (desertwitch/NUT-unRAID nut-dw.plg -> andrebrait/NUT-unRAID nut3.plg)
      $same = array_merge($byBase[basename($p['url'])] ?? [], $byRepo[self::repoOf($p['url'])] ?? []);
      foreach ($same as $b)
        if (($b['PluginURL'] ?? '') !== $p['url'] && empty($b['Deprecated']) && empty($b['Blacklist']) && (empty($b['MaxVer']) || !$ver || version_compare($b['MaxVer'], $ver) >= 0))
          $alts[$b['PluginURL']] = self::clean($b['Name'] ?? '', 80) . ' by ' . self::clean($b['Author'] ?? '', 60) . ' (' . self::clean($b['PluginURL'], 300) . ')' . self::feedFacts($b);
      if ($alts) $facts[] = 'same plugin from another maintainer, not deprecated in Community Applications (not assessed here): ' . implode('; ', $alts);
      // "install the successor" only when CA's own moderator comment names one (SimonFair's NUT: "install NUT from
      // Rysz instead"); otherwise the candidates are listed and the choice is the user's
      $named = $mod !== '' && preg_match('/\b(install|switch|use|successor|replac|instead|version from|recommended)/i', $mod);
      $depId = $named ? 'ca-deprecated' : 'ca-deprecated-nosuccessor';
      $flag = fn($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN);
      // CA helpers.php:1130 (Blacklist), :1132 (DeprecatedMaxVer: deprecated when Unraid is newer), :1236 (MaxVer)
      if ($flag($a['Blacklist'] ?? false))
        $this->add('feed', 'error', "$n-blacklist", "$name is blacklisted in Community Applications", $facts, 'ca-blacklist');
      elseif ($flag($a['Deprecated'] ?? false))
        $this->add('feed', 'warning', "$n-deprecated", "$name is deprecated in Community Applications", $facts, $depId);
      elseif (!empty($a['DeprecatedMaxVer']) && $ver && version_compare($ver, (string)$a['DeprecatedMaxVer'], '>'))
        $this->add('feed', 'warning', "$n-deprecatedmax", "$name is deprecated for Unraid newer than " . self::clean($a['DeprecatedMaxVer'], 20), $facts, 'ca-deprecatedmaxver');
      if (!empty($a['MaxVer']) && $ver && version_compare((string)$a['MaxVer'], $ver) < 0)
        $this->add('feed', 'warning', "$n-maxver", "$name is marked for Unraid " . self::clean($a['MaxVer'], 20) . " or older; this server runs $ver", $facts, 'ca-maxver');
      if (!empty($a['RequiresFile']) && !file_exists($this->p((string)$a['RequiresFile'])))
        $this->add('feed', 'warning', "$n-requires", "$name requires something that is missing", array_merge($facts, ['requires: ' . self::clean($a['Requires'] ?? '', 300), 'missing file: ' . self::clean($a['RequiresFile'], 200)]), 'ca-requires');
      // Requires naming a plugin the feed marks deprecated (Disk Talkers -> "Python 3 for UNRAID")
      $req = self::clean($a['Requires'] ?? '', 400);
      foreach ($feed['apps'] as $b)
        if ($req !== '' && $flag($b['Deprecated'] ?? false) && strlen((string)($b['Name'] ?? '')) > 5 && stripos($req, (string)$b['Name']) !== false)
        {
          [$more, $rel] = $this->requiredRuntime($b, $feed, $ver);
          $this->add('feed', 'notice', "$n-requires-deprecated", "$name asks for " . self::clean($b['Name'], 80) . ', which is deprecated', array_merge($facts, ["requires: $req"], $more), 'ca-requires-deprecated', $rel ? ['related' => $rel] : []);
        }
      if ($ca !== '' && !$flag($a['Deprecated'] ?? false) && !$flag($a['Blacklist'] ?? false))
        $this->add('feed', 'info', "$n-cacomment", "Community Applications has a note on $name", $facts, 'ca-comment');
    }
  }

  /* What a deprecated plugin named in a Requires text brings, when the knowledge base lists it among the plugins that
   * bring a command (Disk Talkers asks for "Python 3 for UNRAID", dwpython.plg, a python3 provider): the command,
   * whether this server has it now and from which plugin (the same provider() the Shared command findings use), and
   * when it has none, the plugins in the feed that bring it today. Gives [facts, keys of the Shared command findings
   * about that command]; runtimes() runs before feedStatus(), so those findings exist by now. ([[], []] otherwise.) */
  private function requiredRuntime(array $b, array $feed, string $ver): array
  {
    $plg = basename((string)($b['PluginURL'] ?? ''), '.plg');
    if ($plg === '') return [[], []];
    $flag = fn($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN);
    foreach ($this->kb['runtimes'] ?? [] as $cmd => $info) {
      $provs = array_map('strval', (array)($info['providers_plugins'] ?? []));
      if (!in_array($plg, $provs, true)) continue;
      $facts = [self::clean($b['Name'] ?? $plg, 80) . " is asked for its command $cmd: the knowledge base of Chronostasis lists $plg among the plugins that bring $cmd (" . implode(', ', $provs) . ')'];
      $prov = $this->provider((string)$cmd);
      if ($prov) {
        $v = $this->records()[$prov['pkg'] ?? '']['version'] ?? '';
        $facts[] = ["$cmd" . ($v !== '' ? " $v" : '') . " is on this server now: {$prov['path']}, from " . $this->whoText($prov), $this->whoPaths($prov)];
      } else {
        $facts[] = "no $cmd on this server now (looked in " . implode(', ', self::PATH) . ')';
        $today = [];
        foreach ($feed['apps'] as $a) {
          $u = (string)($a['PluginURL'] ?? '');
          $p = basename($u, '.plg');
          if ($p !== $plg && in_array($p, $provs, true) && !$flag($a['Deprecated'] ?? false) && !$flag($a['Blacklist'] ?? false)
              && (empty($a['MaxVer']) || $ver === '' || version_compare((string)$a['MaxVer'], $ver) >= 0)
              && (empty($a['DeprecatedMaxVer']) || $ver === '' || version_compare($ver, (string)$a['DeprecatedMaxVer'], '<=')))
            $today[$u] = self::clean($a['Name'] ?? $p, 80) . ' by ' . self::clean($a['Author'] ?? '', 60) . ' (' . self::clean($u, 300) . ')';
        }
        $others = array_values(array_diff($provs, [$plg]));
        $facts[] = $today ? "$cmd comes today with: " . implode('; ', $today) . " (Community Applications, as listed in {$feed['file']}, not deprecated there)"
          : "none of the other plugins that bring $cmd (" . ($others ? implode(', ', $others) : 'none listed') . ") is a current entry in Community Applications, as listed in {$feed['file']}";
      }
      $rel = [];
      foreach ($this->findings as $f)
        if ($f['class'] === 'runtime' && preg_match('/^' . preg_quote((string)$cmd, '/') . '-(missing|split|eos|orphan|side-effect|several)$/', $f['key'])) $rel[] = $f['key'];
      return [$facts, $rel];
    }
    return [[], []];
  }

  /* ---------- 3. curated pairs and single-plugin rules (knowledge base) ---------- */

  private function cond(array $c): array   // [bool, fact]
  {
    if (isset($c['all'])) { $f = []; foreach ($c['all'] as $x) { [$ok, $t] = $this->cond($x); if (!$ok) return [false, '']; $f[] = $t; } return [true, implode('; ', array_filter($f))]; }
    if (isset($c['any'])) { foreach ($c['any'] as $x) { [$ok, $t] = $this->cond($x); if ($ok) return [true, $t]; } return [false, '']; }
    if (isset($c['not'])) { [$ok] = $this->cond($c['not']); return [!$ok, '']; }
    if (isset($c['plugin'])) return [$this->installed($c['plugin']), "{$c['plugin']} is installed (/var/log/plugins/{$c['plugin']}.plg)"];
    if (isset($c['process'])) {
      foreach ($this->glob('/proc/[0-9]*/comm') as $f) if (trim((string)$this->read($f, 64)) === $c['process']) return [true, "a process named {$c['process']} runs (" . dirname($f) . ')'];
      return [false, ''];
    }
    if (isset($c['file'])) return [file_exists($this->p($c['file'])), "{$c['file']} exists"];
    if (isset($c['syslinux_after_cr'])) {   // a parameter after a carriage return on a kernel/append line, compared with /proc/cmdline
      $t = $this->read($c['syslinux_after_cr']);
      if ($t === null) return [false, ''];
      $lost = [];
      foreach (explode("\n", $t) as $i => $l)
        if (preg_match('/^\s*(kernel|append)\b/i', $l) && preg_match('/\r\s*(\S.*?)\s*\r?$/', $l, $m)) $lost[$i + 1] = trim($m[1]);
      if (!$lost) return [false, ''];
      $cmd = ' ' . trim((string)$this->read('/proc/cmdline', 8192)) . ' ';
      $f = [];
      foreach ($lost as $ln => $txt) foreach (preg_split('/\s+/', $txt) as $tok)
        $f[] = "{$c['syslinux_after_cr']}:$ln has \"$tok\" after a carriage return, and " . (strpos($cmd, " $tok ") !== false ? 'it is in /proc/cmdline all the same' : 'it is not in /proc/cmdline');
      return [true, implode('; ', $f)];
    }
    if (isset($c['crlf'])) { $t = $this->read($c['crlf']); return [$t !== null && strpos($t, "\r\n") !== false, "{$c['crlf']} has CRLF line endings"]; }
    if (isset($c['cfg'])) {
      $t = (string)$this->read($c['cfg']);
      $ok = preg_match('/^\s*' . preg_quote($c['key'], '/') . '\s*=\s*"?([^"\r\n]*)"?/m', $t, $m) && $m[1] === $c['eq'];
      return [(bool)$ok, "{$c['cfg']}: {$c['key']}=\"{$c['eq']}\""];
    }
    if (isset($c['value'])) {
      $v = trim((string)$this->read($c['value'], 4096));
      if ($v === '') return [false, ''];
      $ok = isset($c['lt']) ? (float)$v < $c['lt'] : (isset($c['ne']) ? $v !== (string)$c['ne'] : (isset($c['eq']) ? $v === (string)$c['eq'] : true));
      return [$ok, "{$c['value']} = $v"];
    }
    if (isset($c['mount'])) {   // {"mount": "/mnt/user", "fstype": "fuse.<prefix>"}
      foreach ($this->lines('/proc/mounts') as $l) {
        $f = explode(' ', $l);
        if (count($f) > 2 && $f[1] === $c['mount'] && strpos($f[2], $c['fstype']) === 0 && $f[2] !== 'fuse.shfs') return [true, "{$f[2]} is mounted on {$f[1]} (/proc/mounts)"];
      }
      return [false, ''];
    }
    if (isset($c['count_plugins'])) {
      $have = array_values(array_filter($c['count_plugins'], fn($x) => $this->installed($x)));
      return [count($have) >= ($c['min'] ?? 2), 'installed: ' . implode(', ', $have)];
    }
    return [false, ''];
  }

  private function rules(): void
  {
    foreach ($this->kb['entries'] ?? [] as $e) {
      if (empty($e['when'])) continue;
      [$ok, $fact] = $this->cond($e['when']);
      if ($ok) $this->add($e['class'], $e['severity'], $e['id'], $e['title'], array_filter(explode('; ', $fact)), $e['id']);
    }
  }

  /* ---------- 4. several plugins asking drives for SMART or spin state ---------- */

  /* Several plugins that ask drives for SMART data or the power state. Counted only: whether a call can wake a
   * sleeping drive depends on code around the line (a spin-state check first), which a line scan cannot see, so
   * this release does not judge single calls. */
  private function smartPollers(): void
  {
    $pollers = [];
    foreach ($this->grepCode('/\b(smartctl|hdparm)\s+-/') as $n => $h) $pollers[$n] = count($h);
    if (count($pollers) >= 2)
      $this->add('smart', 'info', 'smart-several', count($pollers) . ' installed plugins can ask drives for SMART data or power state, besides Unraid itself: ' . implode(', ', array_keys($pollers)),
        array_map(fn($n) => "$n: {$pollers[$n]} call(s) of smartctl/hdparm in its code", array_keys($pollers)));
  }

  /* ---------- 5. FUSE layers over Unraid's user shares ---------- */

  private function fuseLayers(): void
  {
    $on = [];
    foreach ($this->lines('/proc/mounts') as $l) {
      $f = explode(' ', $l);
      if (count($f) < 3 || !preg_match('#^/mnt/(user0?|disk\d+|cache[^/]*)(/|$)#', $f[1])) continue;
      if (strpos($f[2], 'fuse') === 0 && $f[2] !== 'fuse.shfs') $on[$f[1]][] = "{$f[2]} from {$f[0]}";
    }
    foreach ($on as $mp => $layers)
      $this->add('fuse', count($layers) > 1 ? 'warning' : 'notice', "fuse-$mp", count($layers) > 1 ? count($layers) . " FUSE layers are stacked on $mp" : "A plugin's FUSE layer sits on $mp, above Unraid's shfs",
        array_merge(array_map(fn($x) => "$mp: $x (/proc/mounts)", $layers)), null);
  }

  /* ---------- 6. plugins that change Unraid's own files ---------- */

  private function webguiPatchers(): void
  {
    $official = $this->kb['official_plugins'] ?? [];
    $by = [];   // stock file => plugin => [where]
    $copyPaths = [];   // stock file => plugin => [backup copy name => its full path]
    foreach ($this->writes() as $n => $list) {
      if (in_array($n, self::OS_PLUGINS, true)) continue;
      foreach ($list as [$t, $how, $file, $line]) {
        if (strpos($t, '*') !== false || strpos($t, '$') !== false) continue;
        $base = $this->backupOf($t);
        $t = self::canon($t);
        if ($base === null && !$this->stockFile($t)) continue;
        $by[$base ?? $t][$n]["$file:$line"][] = $how . ($base ? ' ' . basename($t) : '');
        if ($base) $copyPaths[$base][$n][basename($t)] = $t;
      }
    }
    // evidence that a stock file is changed now, not only that some code can change it
    foreach (array_keys($by) as $t) $by[$t]['(now)'] = $this->changedNow($t, array_keys($by[$t]));
    foreach ($by as $t => $who) {
      $now = $who['(now)']; unset($who['(now)']);
      $plugins = array_keys($who);
      $facts = [];
      // one entry per line of code: "mv -f mover.old mover" is one write, not "moves away mover.old" + "moves over"
      foreach ($who as $n => $where) $facts[] = ["$n: " . implode(', ', array_map(fn($at) => "$at (" . implode(' + ', array_unique($where[$at])) . ')', array_slice(array_keys($where), 0, 4))), $copyPaths[$t][$n] ?? []];
      $facts[] = $now ? ['changed now: ' . implode('; ', $now), $this->linkPaths[$t] ?? []] : 'not changed now as far as can be seen (no backup copy, not a link, same age as the files beside it)';
      $names = implode(' and ', $plugins);
      $allOfficial = !array_diff($plugins, $official);
      if (count($plugins) >= 2) $sev = $now ? 'warning' : 'notice';
      else $sev = $now && !$allOfficial ? 'notice' : 'info';
      $this->add('patch', $sev, "patch-$t", ($now ? "$names changed" : "$names can change") . " Unraid's " . basename($t) . ($allOfficial ? ' (Limetech-maintained plugin' . (count($plugins) > 1 ? 's' : '') . ')' : ''), array_merge(["file: $t"], $facts));
    }
    // writes left out because they are for other Unraid versions, said once so the reader sees why nothing is shown
    $ver = $this->unraidVersion();
    $gn = [];
    foreach ($this->gated as $n => $ts) foreach ($ts as $t => $where) {
      $f = $this->backupOf($t) ?? ($this->stockFile($t) ? self::canon($t) : null);
      if ($f === null || isset($by[$f]) || in_array($n, self::OS_PLUGINS, true)) continue;
      foreach ($where as [$at, $g]) { $gn["$n\t$f"]['at'][$at] = true; $gn["$n\t$f"]['gate'] = $g; }
    }
    foreach ($gn as $k => $x) {
      [$n, $f] = explode("\t", $k);
      $g = $x['gate'][0] === '<' ? 'below ' . substr($x['gate'], 1) : 'from ' . substr($x['gate'], 2) . ' on';
      $this->notes[] = "$n changes Unraid's " . basename($f) . " only on Unraid $g (" . implode(', ', array_slice(array_keys($x['at']), 0, 3)) . "); this server runs $ver, so it is not counted";
    }
    // backup copies nobody's code explains
    $seen = [];
    foreach (['/usr/local/emhttp/plugins/*/*', '/usr/local/emhttp/plugins/*/*/*', '/usr/local/sbin/*'] as $g)
      foreach ($this->glob($g) as $f) {
        $base = $this->backupOf($f);
        if ($base === null || isset($by[$base]) || isset($seen[$base]) || $this->stockFile($f) || is_link($this->p($f))) continue;
        $seen[$base] = true;
        // whose code names the copy's suffix or the file (Docker Page Speedup writes "$DC.dpspeedup.orig" through a variable)
        $suffix = substr(basename($f), strlen(basename($base)));
        // a short, common suffix ("-", ".orig", ".bak") names nothing: every plugin's code has a "-" (the second
        // live run blamed 33 plugins for Unraid's own DashboardCustomTileExample.page-); then the file name must appear
        $specific = strlen($suffix) >= 6 && !preg_match('/^[.~-]*(orig|old|bak|backup|save|sav|dist)?$/i', ltrim($suffix, '.'));
        $namers = array_keys($this->grepCode('/' . ($specific ? preg_quote($suffix, '/') . '|' : '') . preg_quote(basename($base), '/') . '/'));
        $namers = array_values(array_diff($namers, self::OS_PLUGINS));
        if ($namers) $this->add('patch', array_diff($namers, $official) ? 'notice' : 'info', "patch-$base", implode(' and ', $namers) . " changed Unraid's " . basename($base), ["file: $base", 'changed now: backup copy ' . $f, implode(', ', $namers) . "'s code names the file or the copy's suffix $suffix"]);
        else $this->add('patch', 'info', "patch-$base", "A copy of Unraid's " . basename($base) . " exists, and no installed plugin's code names it", ["file: $base", "copy: $f", 'a plugin removed since, or a change by hand']);
      }
  }

  /* Read-only signs that a stock file differs from what Unraid installed: it is a link, it is gone while a backup copy
   * exists, a backup copy sits next to it, or it is newer than most files in its folder (Unraid's files share their
   * release's time). */
  private array $linkPaths = [];   // stock file => [relative link target => its full path]
  private function changedNow(string $t, array $writers = []): array
  {
    $out = [];
    $f = $this->p($t);
    if (is_link($f)) {
      $l = (string)readlink($f);
      $out[] = "$t is a link to $l";
      // a relative target is shown as written, with its full path in the tooltip
      if ($l !== '' && $l[0] !== '/') $this->linkPaths[$t][$l] = dirname($t) . "/$l";
    }
    // a name Unraid itself ships (mover.old next to mover, webgui sbin/) is not a backup copy
    $copies = array_values(array_filter($this->glob($t . '*'), fn($x) => $x !== $t && !$this->stockFile($x) && $this->backupOf($x) === $t));
    if ($copies) $out[] = 'backup copy ' . implode(', ', $copies);
    if (!file_exists($f) && !is_link($f)) { if ($copies) $out[] = "$t itself is gone"; return $out; }
    // text added to the file that names the folder of a plugin whose code writes it (Tips and Tweaks appends its
    // rc.tweaks call to rc.local_shutdown, rc.tweaks:128; seen on a test server). Writers only: Unraid's
    // own diagnostics names fix.common.problems/ (webgui scripts/diagnostics:507).
    if (!is_link($f) && $writers && ($txt = $this->read($t)) !== null && strpos($txt, "\0") === false)
      foreach (array_intersect_key($this->plugins(), array_flip($writers)) as $n => $p) {
        foreach ($p['dirs'] as $d) {
          if ($this->stockDir($d) || ($pos = strpos($txt, "/usr/local/emhttp/plugins/$d/")) === false) continue;
          $out[] = 'line ' . (substr_count($txt, "\n", 0, $pos) + 1) . " names $n's folder (/usr/local/emhttp/plugins/$d/)";
          break;
        }
      }
    // the date is a supporting fact only, never the sole sign: Unraid's own files in one folder carry the dates of
    // the releases that last changed them (/usr/local/sbin on 7.3.6: 12 regular files 2023-11-16, pairs on three
    // later dates; stock mover 2026-11-20), so "newer than most" alone can call a stock file changed
    if (!is_link($f) && $out) {
      $days = [];
      foreach (glob(dirname($f) . '/*') ?: [] as $s) if ($s !== $f && is_file($s) && !is_link($s)) $days[] = date('Y-m-d', (int)filemtime($s));
      if (count($days) >= 3) {
        $c = array_count_values($days); arsort($c); $mode = array_key_first($c);
        $mine = date('Y-m-d', (int)filemtime($f));
        if ($c[$mode] * 2 > count($days) && $mine > $mode) $out[] = "dated $mine, most files beside it $mode";
      }
    }
    return $out;
  }

  /* ---------- 7. two packages owning the same file, and package-level clashes ---------- */

  private function fileCollisions(): void
  {
    $own = []; $byName = [];
    foreach ($this->records() as $full => $r) {
      $byName[$r['name']][] = $full;
      foreach ($r['files'] as $f) $own[$f][] = $full;
    }
    $groups = [];
    foreach ($own as $f => $pk) {
      if (count($pk) < 2) continue;
      $who = array_map(fn($x) => $this->origin($this->records()[$x]['location'])['who'], $pk);
      if (count(array_unique($who)) < 2 && count(array_unique(array_map(fn($x) => $this->records()[$x]['name'], $pk))) < 2) continue; // same package twice: below
      sort($pk); $groups[implode(' + ', $pk)][] = $f;
    }
    foreach ($groups as $pair => $files) {
      $who = array_map(fn($x) => [$x . ' (from ' . $this->whoText(['kind' => $this->origin($this->records()[$x]['location'])['kind'], 'plugin' => $this->origin($this->records()[$x]['location'])['plugin'], 'who' => $this->origin($this->records()[$x]['location'])['who'], 'pkg' => '']) . ')', $this->recPath($x)], explode(' + ', $pair));
      $this->add('files', 'warning', "files-$pair", count($files) . ' file(s) are owned by more than one installed package',
        array_merge($who, ['files: ' . implode(', ', array_slice($files, 0, 6)) . (count($files) > 6 ? ', ...' : '')]));
    }
    foreach ($byName as $name => $list) if (count($list) > 1)
      $this->add('files', 'warning', "dup-$name", "Package $name is installed more than once", array_map(fn($x) => [$x, $this->recPath($x)], $list));
    // a plugin replaced one of Unraid's packages: removed_packages keeps "<old>-upgraded-<date>"
    foreach ($this->glob('/var/lib/pkgtools/removed_packages/*-upgraded-*') as $f) {
      $old = preg_replace('/-upgraded-.*$/', '', basename($f));
      if (!preg_match('/^(.+)-([^-]+)-([^-]+)-([^-]+)$/', $old, $s)) continue;
      $oldLoc = '';
      foreach ($this->lines($f) as $l) if (strpos($l, 'PACKAGE LOCATION:') === 0) $oldLoc = trim(substr($l, 17));
      if (preg_match('#^/boot/#', $oldLoc)) continue;
      foreach ($this->records() as $full => $r)
        if ($r['name'] === $s[1] && ($o = $this->origin($r['location']))['kind'] !== 'base')
          $this->add('files', 'warning', "replaced-{$s[1]}", "Unraid's own {$s[1]} {$s[2]} was replaced by {$r['version']} from {$o['who']}", [["$full, location {$r['location']}", $this->recPath($full)], "the old record: $f"]);
    }
  }

  /* ---------- 7b. Unraid's own files in plugin packages, folder owners and modes, shared packages, perl modules ---------- */

  /* Files a package lists, with the links its doinst.sh makes (makepkg turns links into "( cd usr/lib64 ; ln -sf
   * libicuuc.so.72.1 libicuuc.so )" lines; a link packed as a link is in the file list itself). */
  private function packageFiles(string $full, array $rec, string $scripts = '/var/lib/pkgtools/scripts'): array
  {
    $files = $rec['files'];
    $s = $this->read("$scripts/$full");
    if ($s !== null && preg_match_all('#\(\s*cd\s+([^ ;)]+)\s*;\s*[^)]*?ln -sf\s+\S+\s+(\S+?)\s*\)#', $s, $m, PREG_SET_ORDER))
      foreach ($m as $x) $files[] = '/' . trim($x[1], '/') . '/' . $x[2];
    return $files;
  }

  /* A package record read from any folder (packages/ or removed_packages/): its file list. */
  private function recordFiles(string $path): array
  {
    $files = []; $in = false;
    foreach ($this->lines($path) as $l) {
      if ($l === 'FILE LIST:') $in = true;
      elseif ($in && $l !== '' && $l !== './' && substr($l, -1) !== '/' && strpos($l, 'install/') !== 0) $files[] = '/' . $l;
    }
    return $files;
  }

  /* Files Unraid ships that plugin packages are known to carry (knowledge base 'unraid_files'). Unraid's own package
   * records mostly list no files, so removepkg of the plugin's package deletes the file: nothing else claims it. */
  private function unraidFiles(): void
  {
    $known = [];
    foreach ($this->kb['unraid_files'] ?? [] as $u) foreach ((array)($u['paths'] ?? []) as $p) $known[$p] = $u;
    if (!$known) return;
    $listed = [];   // path => [package, ...] of installed packages that are not Unraid's own
    foreach ($this->records() as $full => $r) {
      $o = $this->origin($r['location']);
      foreach (array_intersect($this->packageFiles($full, $r), array_keys($known)) as $f) {
        if ($o['kind'] === 'base') { $listed[$f]['base'] = true; continue; }
        $listed[$f]['pkg'][$full] = $o;
      }
    }
    $by = [];   // package => [files]
    foreach ($listed as $f => $x) if (!empty($x['pkg']) && empty($x['base'])) foreach ($x['pkg'] as $full => $o) $by[$full][] = $f;
    foreach ($by as $full => $files) {
      $o = $this->origin($this->records()[$full]['location']);
      $what = array_map(function ($f) use ($known) {
        $l = is_link($this->p($f)) ? (string)readlink($this->p($f)) : null;
        return ["$f (" . ($known[$f]['what'] ?? 'a file Unraid ships') . ')' . ($l !== null ? ", now a link to $l" : (file_exists($this->p($f)) ? ', now the package\'s copy' : ', missing now')),
          $l !== null && $l !== '' && $l[0] !== '/' ? [$l => dirname($f) . "/$l"] : []];
      }, $files);
      $this->add('files', 'notice', "unraidfile-$full", "A plugin's package replaces " . (count($files) > 1 ? count($files) : 'one') . " of Unraid's own files",
        array_merge([["package $full, from " . $this->whoText($o + ['pkg' => '']), $this->recPath($full)]], $what, ['no Unraid package record lists ' . (count($files) > 1 ? 'these files' : 'this file') . ', so removing the package deletes ' . (count($files) > 1 ? 'them' : 'it') . ' until the next reboot']),
        $known[$files[0]]['kb'] ?? 'unraid-file-in-plugin');
    }
    // gone now, and a removed package listed it: removepkg took Unraid's file with it
    $gone = array_filter(array_keys($known), fn($f) => !file_exists($this->p($f)) && !is_link($this->p($f)) && !isset($listed[$f]['pkg']));
    if (!$gone) return;
    foreach ($this->glob('/var/lib/pkgtools/removed_packages/*') as $rf) {
      $name = basename($rf);
      if (strpos($name, '-upgraded-') !== false) continue;
      $scriptDir = '/var/lib/pkgtools/removed_scripts';
      $base = preg_replace('/-removed-.*$/', '', $name);
      $hit = array_values(array_intersect($gone, $this->packageFiles($name, ['files' => $this->recordFiles($rf)], $scriptDir)));
      if (!$hit) continue;
      $gone = array_diff($gone, $hit);
      $this->add('files', 'warning', "unraidfile-gone-$base", "Removing a plugin's package deleted " . (count($hit) > 1 ? count($hit) : 'one') . " of Unraid's own files",
        array_merge(array_map(fn($f) => "$f (" . ($known[$f]['what'] ?? 'a file Unraid ships') . ') is missing now', $hit), ["the removed package $base listed it (/var/lib/pkgtools/removed_packages/$name)", 'Unraid puts it back at the next reboot']),
        $known[$hit[0]]['kb_gone'] ?? 'unraid-file-removed');
    }
  }

  /* Owner and mode of the system folders. sshd refuses key logins when a folder on the way to the keys file is not
   * owned by root or is writable by group or others (OpenSSH misc.c safe_path); a package whose ./ or usr/ entry has
   * another owner or mode 775 sets / or /usr that way when it is installed on a running server. */
  const SYSTEM_DIRS = ['/', '/usr', '/usr/local', '/usr/local/bin', '/usr/bin', '/usr/sbin', '/usr/lib64', '/etc', '/root'];
  private function systemDirs(): void
  {
    $bad = [];
    foreach (self::SYSTEM_DIRS as $d) {
      $f = $this->p($d);
      if (!is_dir($f) || is_link($f)) continue;
      $st = @stat($f);
      if (!$st) continue;
      $why = [];
      if ($st['uid'] !== 0) $why[] = "owned by uid {$st['uid']}";
      if ($st['mode'] & 0022) $why[] = sprintf('mode %o (writable by %s)', $st['mode'] & 0777, ($st['mode'] & 0020 ? 'group' : '') . (($st['mode'] & 0022) === 0022 ? ' and ' : '') . ($st['mode'] & 0002 ? 'others' : ''));
      if ($why) $bad[] = "$d: " . implode(', ', $why);
    }
    // packages known to do this (knowledge base 'root_dirs_packages'), installed now
    $known = [];
    foreach ($this->kb['root_dirs_packages'] ?? [] as $k)
      foreach ($this->records() as $full => $r) {
        if ($r['name'] !== ($k['package'] ?? '')) continue;
        $vb = $r['version'] . ($r['build'] !== '' ? "-{$r['build']}" : '');
        $seen = (array)($k['seen'] ?? []);
        if (!$seen) continue;
        usort($seen, 'strcmp');
        $top = (string)end($seen);
        if (strcmp($vb, $top) < 0 && !in_array($vb, $seen, true)) continue;   // older than every version seen: not judged
        $note = in_array($vb, $seen, true) ? "seen in $vb" : "seen in $top; not yet checked in $vb, so it may be fixed";
        $known[] = ['full' => $full, 'k' => $k, 'note' => $note, 'unverified' => !in_array($vb, $seen, true), 'o' => $this->origin($r['location'])];
      }
    if ($bad)
      $this->add('sysdir', 'warning', 'sysdir-owner-mode', count($bad) > 1 ? count($bad) . ' system folders are not root-only' : 'A system folder is not root-only',
        array_merge($bad, array_map(fn($x) => ["installed package {$x['full']} ({$x['k']['what']}; {$x['note']}), from " . $this->whoText($x['o'] + ['pkg' => '']), $this->recPath($x['full'])], $known),
          $known ? [] : ['no installed package is known to cause this; a package installed by hand, or a change by hand, can']), 'sysdir-owner-mode');
    foreach ($known as $x)
      $this->add('sysdir', 'notice', "rootpkg-{$x['full']}", "The package of {$x['o']['who']} sets " . $x['k']['dirs'] . ' when it is installed', array_merge(
        [["package {$x['full']}: {$x['k']['what']} ({$x['note']})", $this->recPath($x['full'])], $bad ? 'the folders are changed now: the System folders finding about them is linked under Related findings' : 'the folders are as Unraid sets them now (root, 755): an install, update or reinstall of the plugin while the server runs changes them again; a reboot puts them back']),
        $x['k']['kb'] ?? null, ($x['unverified'] ? ['unverified' => true] : []) + ($bad ? ['related' => ['sysdir-owner-mode']] : []));
  }

  /* A package that two installed plugins bring: the one in use belongs to plugin A, plugin B keeps its own copy of
   * the same package in its folder. Removing A runs removepkg on the package B also needs, and B lacks it until B is
   * installed again (next boot). The commands of the knowledge base 'runtimes' have their own check above. */
  private function sharedPackages(): void
  {
    $skip = array_map(fn($r) => $r['package'] ?? '', $this->kb['runtimes'] ?? []);
    $notes = $this->kb['shared_packages'] ?? [];
    $copies = [];   // package name => plugin => file
    foreach (array_merge($this->glob('/boot/config/plugins/*/*.t?z'), $this->glob('/boot/config/plugins/*/*/*.t?z')) as $f) {
      if (!preg_match('/^(.+)-([^-]+)-([^-]+)-([^-]+)\.t[gx]z$/', basename($f), $m)) continue;
      $o = $this->origin($f);
      if ($o['kind'] === 'plugin') $copies[$m[1]][$o['plugin']] = $f;
    }
    foreach ($this->records() as $full => $r) {
      if (in_array($r['name'], $skip, true)) continue;
      $o = $this->origin($r['location']);
      if ($o['kind'] !== 'plugin') continue;
      $others = array_diff_key($copies[$r['name']] ?? [], [$o['plugin'] => true]);
      if (!$others) continue;
      $facts = [["{$r['name']} in use: $full, installed from {$o['plugin']}'s folder ({$r['location']})", $this->recPath($full)]];
      foreach ($others as $n => $file) $facts[] = "$n brings its own copy: $file";
      $facts[] = "removing {$o['plugin']} removes $full; " . implode(' and ', array_keys($others)) . ' then lack' . (count($others) > 1 ? '' : 's') . ' it until the next reboot';
      if (isset($notes[$r['name']]['note'])) $facts[] = (string)$notes[$r['name']]['note'];
      $this->add('files', 'notice', "sharedpkg-{$r['name']}", "{$r['name']} comes from {$o['plugin']}; " . implode(' and ', array_keys($others)) . ' also bring' . (count($others) > 1 ? '' : 's') . ' it',
        $facts, $notes[$r['name']]['kb'] ?? 'shared-package');
    }
  }

  /* Perl modules with compiled parts (auto/.../*.so) in a plugin's package, built for another perl than the one
   * installed: perl refuses to load them ("Perl API version v5.40.0 of ... does not match v5.44.0", perl util.c
   * Perl_xs_handshake). The .so names the perl API it was built for as a "v5.NN.N" string. Read only: nothing runs. */
  const MAX_SO = 8 << 20;
  private function perlModules(): void
  {
    $perl = ''; $perlFull = '';
    foreach ($this->records() as $full => $r) if ($r['name'] === 'perl') { $perl = $r['version']; $perlFull = $full; }
    if (!preg_match('/^5\.(\d+)/', $perl, $pm)) return;
    foreach ($this->records() as $full => $r) {
      if ($r['name'] === 'perl') continue;
      $o = $this->origin($r['location']);
      if ($o['kind'] === 'base') continue;
      $so = array_values(array_filter($r['files'], fn($f) => preg_match('#/perl5/.*/auto/.+\.so$#', $f)));
      if (!$so) continue;
      $bad = [];
      foreach (array_slice($so, 0, 40) as $f) {
        $t = $this->read($f, self::MAX_SO);
        if ($t === null || !preg_match('/\x00v5\.(\d+)\.(\d+)\x00/', $t, $m)) continue;
        // shown from the module's own folder under auto/, with the full path (from the package record) in the tooltip
        $short = (string)preg_replace('#^.*/auto/#', '', $f);
        if ((int)$m[1] !== (int)$pm[1]) $bad[] = ["$short (built for perl 5.$m[1])", [$short => $f]];
      }
      if (!$bad) continue;
      $this->add('runtime', 'warning', "perlxs-$full", count($bad) . " perl module" . (count($bad) > 1 ? 's' : '') . " of a plugin's package do not load with this server's perl $perl",
        array_merge([["package $full, from " . $this->whoText($o + ['pkg' => '']), $this->recPath($full)]], array_slice($bad, 0, 8), count($bad) > 8 ? [(count($bad) - 8) . ' more'] : [], [["installed perl: $perl (its package record)", ['its package record' => self::RECORDS . "/$perlFull"]]]),
        'perl-xs-mismatch');
    }
  }

  /* ---------- 8. kernel module blacklists and options on the flash drive ---------- */

  private function modprobe(): void
  {
    $bl = []; $opt = [];
    foreach ($this->glob('/boot/config/modprobe.d/*.conf') as $f)
      foreach ($this->lines($f) as $i => $l) {
        if (preg_match('/^\s*blacklist\s+(\S+)/', $l, $m)) $bl[$m[1]][] = [basename($f) . ':' . ($i + 1), [basename($f) => $f]];
        if (preg_match('/^\s*options\s+(\S+)\s+(.*)$/', $l, $m)) $opt[$m[1]][] = [basename($f) . ':' . ($i + 1) . ' ' . trim($m[2]), [basename($f) => $f]];
      }
    $loaded = [];
    foreach ($this->lines('/proc/modules') as $l) if ($l !== '') $loaded[strtok($l, ' ')] = true;
    foreach ($opt as $mod => $where) {
      if (count($where) > 1) $this->add('modprobe', 'warning', "opt-$mod", "Options for $mod are set in " . count($where) . ' places', $where, 'modprobe-options-twice');
      if (isset($bl[$mod])) $this->add('modprobe', 'notice', "optbl-$mod", "$mod is blacklisted and also given options", array_merge($bl[$mod], $where));
    }
    foreach ($bl as $mod => $where) if (isset($loaded[$mod]))
      $this->add('modprobe', 'notice', "blloaded-$mod", "$mod is blacklisted but loaded", array_merge($where, ["$mod is in /proc/modules"]), 'modprobe-blacklisted-loaded');
    // who writes each file: installed plugins whose code names it
    $files = array_map('basename', $this->glob('/boot/config/modprobe.d/*.conf'));
    $writers = [];
    foreach ($this->writes() as $n => $list)
      foreach ($list as [$t, $how, $file, $line])
        if (preg_match('#^/boot/config/modprobe\.d/([A-Za-z0-9._-]+\.conf)$#', $t, $m)) $writers[$m[1]][$n] = "$file:$line, $how";
    foreach ($writers as $file => $by) if (count($by) > 1)
      $this->add('modprobe', 'notice', "shared-$file", count($by) . " installed plugins use /boot/config/modprobe.d/$file", array_merge(
        array_map(fn($n) => "$n ($by[$n])", array_keys($by)), [[in_array($file, $files, true) ? "$file exists now" : "$file does not exist now", [$file => "/boot/config/modprobe.d/$file"]]]), 'modprobe-shared-file');
  }

  /* ---------- 9. kernel and power settings written by several plugins ---------- */

  private function tweaks(): void
  {
    foreach ($this->kb['knobs'] ?? [] as $k) {
      $hits = [];
      foreach ($this->writes() as $n => $list) {
        if (in_array($n, self::OS_PLUGINS, true) || in_array($n, $k['ignore'] ?? [], true)) continue;
        foreach ($list as [$t, $how, $file, $line]) if (preg_match($k['target'], $t)) { $hits[$n] = "$file:$line ($how)"; break; }
      }
      if (count($hits) < 2) continue;
      $names = array_keys($hits);
      $live = isset($k['live']) ? trim((string)$this->read($k['live'], 4096)) : '';
      // what each plugin is set to write, from its own settings file (knob 'intents' in the knowledge base)
      $want = [];
      foreach ($names as $n) $want[$n] = $this->intent($k, $n);
      $known = array_map(fn($v) => strtok($v, ' '), array_filter($want, fn($v) => $v !== null));
      $facts = [];
      foreach ($names as $n) $facts[] = "$n writes it: {$hits[$n]}" . ($want[$n] !== null ? ", set to {$want[$n]}" : ', its setting is not read');
      if ($live !== '') $facts[] = "live value: {$k['live']} = $live";
      // the "started" event runs plugins' event scripts in name order (emhttp_event:96), so the last name writes last
      $evt = array_values(array_filter($names, fn($n) => (bool)array_filter($this->plugins()[$n]['dirs'], fn($d) => file_exists($this->p("/usr/local/emhttp/plugins/$d/event/started")))));
      sort($evt, SORT_STRING);
      if (count($evt) > 1) $facts[] = 'at array start their event scripts run in name order: ' . implode(', then ', $evt) . ' (the last one wins until the next Apply)';
      $who = implode(' and ', $names);
      if (count($known) === count($names) && count(array_unique($known)) === 1)
        $this->add('tweak', 'info', "knob-{$k['id']}", "$who both set {$k['title']}, to the same value (" . reset($known) . ')', $facts, $k['kb'] ?? null);
      elseif (count(array_unique($known)) > 1)
        $this->add('tweak', 'notice', "knob-{$k['id']}", "$who set {$k['title']} to different values", $facts, $k['kb'] ?? null);
      else
        $this->add('tweak', 'info', "knob-{$k['id']}", "$who can both set {$k['title']}; their settings were not compared", $facts, $k['kb'] ?? null);
    }
  }

  /* A plugin's intended value for a knob, from its settings file, mapped as the knowledge base says; null = unknown. */
  private function intent(array $k, string $plugin): ?string
  {
    foreach ($k['intents'] ?? [] as $i) {
      if ($i['plugin'] !== $plugin) continue;
      $t = $this->read($i['cfg']);
      $v = ($t !== null && preg_match('/^\s*' . preg_quote($i['key'], '/') . '\s*=\s*"?([^"\r\n]*)"?/m', $t, $m)) ? $m[1] : ($i['default'] ?? null);
      if ($v === null) return null;
      $r = $i['map'][$v] ?? ($i['identity'] ?? false ? $v : null);
      if ($r === '@schedutil-or-powersave')   // autotweak "balanced": schedutil when the CPU offers it (autotweak apply())
        $r = strpos((string)$this->read('/sys/devices/system/cpu/cpu0/cpufreq/scaling_available_governors', 4096), 'schedutil') !== false ? 'schedutil' : 'powersave';
      if ($r === null || $r === '') return null;
      return "$r ({$i['key']}=\"$v\")";
    }
    return null;
  }

  /* ---------- 10. schedules: Timetable's collectors when it is installed ---------- */

  private function cron(): void
  {
    $inc = $this->p('/usr/local/emhttp/plugins/unraid-timetable/include/Collect.php');
    if (is_file($inc) && !class_exists('TtCollect')) @include_once $inc;
    if (class_exists('TtCollect') && class_exists('TtAnalyse')) {
      // the same three calls as Timetable's own page (unraid-timetable include/Render.php:43-59)
      $c = (new TtCollect($this->root, $this->now))->collect();
      $jobs = $c['jobs'];
      TtAnalyse::prepare($jobs);
      $w = array_values(TtAnalyse::warnings($jobs, $this->now, 7, $c['context']));
      $byId = []; $gone = [];
      foreach ($jobs as $j) {
        $byId[$j['id']] = $j['title'] ?? $j['id'];
        if ($this->ttGone($j)) $gone[$j['id']] = true;
      }
      // overlaps only: two or more jobs and a rule Timetable gives to jobs that run at the same time. Its other advice
      // names several jobs too but is no overlap (array-manual: "the array does not start by itself" lists every job that
      // needs the array; mover-blocked-by-check, duplicate, stale-live, s3-sleep: unraid-timetable include/Analyse.php).
      // A warning on a scrub or balance of a pool that is gone is left out (an older Timetable still listed those).
      $w = array_values(array_filter($w, fn($x) => is_array($x) && in_array($x['rule'] ?? '', self::TT_OVERLAP, true)
        && count(array_unique($x['jobs'] ?? [])) >= 2 && !array_filter((array)$x['jobs'], fn($id) => isset($gone[$id]))));
      usort($w, fn($a, $b) => [($a['sev'] ?? '') === 'warning' ? 0 : 1, -($a['count'] ?? 0)] <=> [($b['sev'] ?? '') === 'warning' ? 0 : 1, -($b['count'] ?? 0)]);
      // times are stored as {{at:unix time}} and written out when the page is shown (cs_fact in lib.php): a weekday or
      // "N min ago" written at check time is wrong a day later
      $ver = $this->plugins()['unraid-timetable']['version'] ?? '';
      $facts = ['from Timetable' . ($ver !== '' ? ' ' . self::clean($ver, 40) : '') . ', for the 7 days after the check of {{at:' . $this->now . '}}'];
      foreach (array_slice($w, 0, 6) as $x) {
        $jobsTxt = implode(' + ', array_map(fn($id) => self::clean($byId[$id] ?? $id, 60), array_slice(array_unique($x['jobs']), 0, 4)));
        $facts[] = self::clean($x['title'] ?? $x['rule'], 160) . " [$jobsTxt]" . (($x['count'] ?? 0) > 1 ? ", {$x['count']} times" : '') . (isset($x['window'][0]) ? ', first {{at:' . (int)$x['window'][0] . '}}' : '');
      }
      if (count($w) > 6) $facts[] = (count($w) - 6) . ' more: Settings, Timetable';
      if ($gone) $this->notes[] = 'Schedules: ' . count($gone) . ' scrub or balance job(s) of a pool or array disk that is gone, or that has another file system now, left out of the overlaps';
      if ($w) $this->add('cron', 'notice', 'cron-timetable', count($w) . ' schedule overlap' . (count($w) === 1 ? '' : 's') . ' in the 7 days after the check (from Timetable)', $facts, 'cron-overlap');
      return;
    }
    // without Timetable: the same start minute in .cron files of two different plugins (update_cron:6-16 joins them)
    $at = [];
    foreach ($this->glob('/boot/config/plugins/*/*.cron') as $f)
      foreach ($this->lines($f) as $i => $l)
        if (preg_match('/^\s*([0-9]+)\s+([0-9]+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(.+)$/', $l, $m))
          $at[sprintf('%02d:%02d', $m[2], $m[1]) . " {$m[3]} {$m[4]} {$m[5]}"][basename(dirname($f))] = [basename($f) . ':' . ($i + 1) . ': ' . self::clean($l, 160), [basename($f) => $f]];
    foreach ($at as $when => $by) if (count($by) > 1) {
      [$hm, $dom, $mon, $dow] = explode(' ', $when);
      $days = ($dom === '*' && $mon === '*' && $dow === '*') ? 'every day' : "day $dom, month $mon, weekday $dow";
      $this->add('cron', 'info', "cron-$when", count($by) . " plugins start a job at $hm, $days", array_map(fn($n) => ["$n: {$by[$n][0]}", $by[$n][1]], array_keys($by)), 'cron-overlap');
    }
    if (!$at) $this->notes[] = 'Schedules: install Timetable for overlap warnings that know how long jobs run.';
  }

  /* Timetable rules for jobs that run at the same time (unraid-timetable include/Analyse.php pairRule, overlaps, warnings). */
  private const TT_OVERLAP = ['app-overlap', 'app-stopped', 'backup-mover', 'backup-parity', 'cluster', 'containers-twice', 'mover-mover',
    'mover-parity', 'overlap-any', 'parity-parity', 'pool-backup', 'pool-mover', 'pool-pool', 'same-start', 'scrub-balance', 'scrub-parity', 'trim-parity'];

  /* A scrub or balance of a pool or array disk that is known to be gone (no /boot/config/pools/<name>.cfg; an array disk
   * with no slot or an empty one in disks.ini) or that has another file system now (a btrfs balance of a disk that is xfs):
   * Timetable leaves these out itself since 2026.12.11a (include/Collect.php poolJob, deviceGone); an older one listed them.
   * When the files are not there it is not known, and the job stays. */
  private function ttGone(array $j): bool
  {
    $name = (string)($j['pool'] ?? '');
    if (($j['category'] ?? '') !== 'pool' || $name === '' || !preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $name)) return false;
    $want = str_contains((string)($j['command'] ?? ''), 'zfs_scrub') ? 'zfs' : 'btrfs';
    $ini = $this->read('/var/local/emhttp/disks.ini');
    $disks = $ini !== null ? (@parse_ini_string($ini, true, INI_SCANNER_RAW) ?: []) : null;
    $fs = null;
    if (preg_match('/^disk\d+$/', $name)) {
      if ($disks === null) return false;
      $d = $disks[$name] ?? null;
      if (!is_array($d) || str_starts_with((string)($d['status'] ?? ''), 'DISK_NP')) return true;
      $fs = (string)($d['fsType'] ?? '');
    } else {
      if (!is_dir($this->p('/boot/config/pools'))) return false;
      $cfg = $this->read("/boot/config/pools/$name.cfg");
      if ($cfg === null) return true;
      $fs = (string)($disks[$name]['fsType'] ?? (preg_match('/^\s*diskFsType\s*=\s*"?([^"\r\n]*)/m', $cfg, $m) ? $m[1] : ''));
    }
    $fs = strtolower(trim($fs));
    if (str_starts_with($fs, 'luks:')) $fs = substr($fs, 5);
    return preg_match('/^[a-z0-9]{2,12}$/', $fs) && $fs !== 'auto' && $fs !== $want;
  }

  /* ---------- 11. files on the flash drive written recently ---------- */

  private function flashWriters(): void
  {
    $root = $this->p('/boot');
    if (!is_dir($root)) return;
    $recent = []; $n = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
      if (++$n > 20000) { $this->notes[] = 'Flash writes: stopped after 20000 entries'; break; }
      if (!$f->isFile() || $f->isLink()) continue;
      $age = $this->now - $f->getMTime();
      if ($age < 0 || $age > 86400) continue;
      $rel = substr($f->getPathname(), strlen($root));
      // only a plugin's own folder names a plugin: Unraid writes disk.cfg, ident.cfg, pools/ and the .plg files in
      // /boot/config/plugins itself (array start, plugin install; seen on a test VM)
      if (!preg_match('#^/config/plugins/([^/]+)/#', $rel, $m)) { $other = ($other ?? 0) + 1; continue; }
      $owner = $m[1];
      // packages and their checksums are written when a plugin is installed or updated, not while it runs (a fresh
      // install of LLDP for UNRAID on a test VM looked like a flash writer)
      if (preg_match('/\.(t[gx]z|md5|sha256|plg)$/i', $rel)) { $other = ($other ?? 0) + 1; continue; }
      // Unraid's own settings folders (dynamix holds its notifications, dockerMan its templates): Unraid itself, not a plugin
      if (in_array($owner, $this->kb['stock']['flash_dirs'] ?? ['dynamix', 'dockerMan'], true)) { $unraid = ($unraid ?? 0) + 1; continue; }
      $recent[$owner][] = [$rel, $age];
    }
    if (!empty($unraid)) $this->notes[] = "Flash writes: $unraid file(s) written in the last day by Unraid itself (its own settings folders), not counted";
    if (!empty($other)) $this->notes[] = "Flash writes: $other file(s) written in the last day by installs and updates or outside plugin folders (packages, .plg files, Unraid's settings), not counted";
    foreach ($recent as $owner => $files) {
      $hour = array_filter($files, fn($x) => $x[1] < 3600);
      $db = array_filter($files, fn($x) => preg_match('/\.(sqlite3?|db|log|journal|wal|rrd)$/i', $x[0]) && $x[1] < 3600);
      if (!$db && count($hour) < 3) continue;
      // the time of the write, not its age: the age is worked out when the page is shown (cs_fact in lib.php)
      $this->add('flash', 'notice', "flash-$owner", "$owner wrote to the flash drive in the hour before the check", array_map(fn($x) => "/boot{$x[0]}, written {{at:" . ($this->now - $x[1]) . '}}', array_slice($hour ?: $files, 0, 6)), 'flash-writer');
    }
    // whole-device counter since boot: /proc/diskstats field 10 = sectors written
    foreach ($this->lines('/proc/mounts') as $l) {
      $f = explode(' ', $l);
      if (($f[1] ?? '') !== '/boot' || !preg_match('#^/dev/([a-z]+)\d*$#', $f[0], $m)) continue;
      foreach ($this->lines('/proc/diskstats') as $d) {
        $x = preg_split('/\s+/', trim($d));
        if (($x[2] ?? '') === $m[1]) {
          $up = (float)strtok((string)$this->read('/proc/uptime', 64), ' ');
          // a rate per day only after a day: right after boot, install writes would be multiplied (a 20-minute
          // uptime gave "105 MB per day" on a test VM)
          if ($up > 0) $this->notes[] = sprintf('flash drive %s: %.1f MB written since boot', $m[1], $x[9] * 512 / 1e6)
            . ($up >= 86400 ? sprintf(' (%.1f MB per day)', $x[9] * 512 / 1e6 / ($up / 86400)) : ' (up less than a day, so no rate per day)');
        }
      }
    }
  }

  /* ---------- 12. leftovers: /boot/extra, folders without a plugin, packages of removed plugins ---------- */

  private function leftovers(): void
  {
    $extra = $this->glob('/boot/extra/*.t?z');
    if ($extra) $this->add('leftover', 'info', 'boot-extra', count($extra) . ' package(s) in /boot/extra are installed at every boot, by no plugin', array_map(fn($f) => [basename($f), [basename($f) => $f]], $extra), 'boot-extra');
    foreach ($this->records() as $full => $r)
      if ($this->origin($r['location'])['kind'] === 'orphan')
        $this->add('leftover', 'warning', "orphan-$full", "Package $full comes from the folder of a plugin that is not installed", ["PACKAGE LOCATION: {$r['location']}"], 'orphan-package');
    // a plugins-error file a knowledge base finding already explains (covers_error) is not listed twice
    $covered = [];
    foreach ($this->findings as $x) foreach ((array)(($this->kbEntry((string)$x['kb']) ?? [])['covers_error'] ?? []) as $c) $covered[$c] = true;
    foreach ($this->pointers as $x) foreach ($x['covers'] ?? [] as $c) $covered[$c] = true;
    foreach ($this->glob('/boot/config/plugins-error/*.plg') as $f)
      if (!in_array(basename($f, '.plg'), self::OS_OBSOLETE, true) && !isset($covered[basename($f)]))
      $this->add('leftover', 'info', 'err-' . basename($f), basename($f) . ' is in plugins-error: Unraid did not install it at boot', [$f], 'plugins-error');
  }

  /* ---------- 13. ports a plugin is set to use that another program holds ---------- */

  /* Two plugins set to the same port in their settings files. Only the settings are compared: which program holds
   * a port now is not judged (a plugin's daemon often runs under another name). */
  private function ports(): void
  {
    $claims = [];
    foreach ($this->plugins() as $n => $p)
      foreach ($this->glob("/boot/config/plugins/$n/*.cfg") as $cfg)
        foreach ($this->lines($cfg) as $l)
          if (preg_match('/^\s*([A-Za-z_]*PORT[A-Za-z_]*)\s*=\s*"?(\d{2,5})"?\s*$/i', $l, $m)) $claims[(int)$m[2]][$n] = [basename($cfg) . " {$m[1]}={$m[2]}", [basename($cfg) => $cfg]];
    foreach ($claims as $port => $by)
      if (count($by) > 1) $this->add('port', 'warning', "port-$port", count($by) . " plugins are set to use port $port", array_map(fn($n) => ["$n: {$by[$n][0]}", $by[$n][1]], array_keys($by)));
  }
}
