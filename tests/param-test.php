<?php
/* Offline tests of the Extra Parameters and Post Arguments findings (include/detect.php cs_param_*), the Add to Extra
 * Parameters upgrade (include/upgrade.php) and the page's value read (include/value.php), with the example apps of
 * tests/fixtures/params: a template that added --tmpfs=/run, and saved copies without it, with it in another spelling,
 * with options of their own, with quotes, with shell use, with a secret-like value, and Post Arguments. Example values only. */
$H = dirname(__DIR__); $P = "$H/src/usr/local/emhttp/plugins/unraid-chronostasis";
$W = "$H/tests/.work/param"; exec('rm -rf ' . escapeshellarg($W)); mkdir("$W/fake/c", 0777, true); mkdir("$W/cfg"); mkdir("$W/run");
exec('cp -a ' . escapeshellarg("$H/tests/fixtures/params/templates") . ' ' . escapeshellarg("$W/tpl"));
foreach (['CS_TEMPLATES' => "$W/tpl", 'CS_CONFIG' => "$W/cfg", 'CS_RUN' => "$W/run", 'CS_CACHE' => "$W/cache", 'CS_DOCKER' => "$H/tests/render/fake-docker.sh", 'CS_FAKE_DOCKER' => "$W/fake", 'CS_SETTLE' => '0', 'CS_UP' => '0'] as $k => $v) putenv("$k=$v");
require "$P/include/lib.php"; require "$P/include/detect.php"; require "$P/include/share.php"; require "$P/include/upgrade.php"; require "$P/include/value.php";
$fail = 0; $n = 0;
function t(bool $c, string $m): void { global $fail, $n; $n++; if ($c) echo "ok   $m\n"; else { echo "FAIL $m\n"; $fail = 1; } }
$F = "$H/tests/fixtures/params";
$feed = json_decode(file_get_contents("$F/feed.json"), true); $idx = cs_index($feed);
$entry = function (string $name) use ($feed) { foreach ($feed['applist'] as $e) if ($e['Name'] === $name) return $e; return null; };
$site = fn(string $name) => (string)file_get_contents("$F/site/example/templates/main/$name.xml");
/* one app as the check and the page see it: findings with the reason from the template file, ids and why */
$app = function (string $name) use ($W, $idx, $site) {
  $a = cs_app(cs_read_template("$W/tpl/my-$name.xml"), $idx, 200);
  foreach ($a['findings'] as &$f) if ($f['kind'] === 'param') $f += cs_param_reason($site($name), (string)$a['overview'], $f);
  unset($f);
  return cs_apply_dismissed(['apps' => [$a]], [])['apps'][0];
};
$params = fn(array $a) => array_values(array_filter($a['findings'], fn($f) => $f['kind'] === 'param'));
$up = "|running|2020-01-01T00:00:00.000Z|dockerman||bridge|0|";
$build = function (array $a, array $answers) use ($W, $entry) { return cs_upgrade_build("$W/tpl/my-" . $a['name'] . '.xml', cs_template_data($entry($a['name'])), cs_upgrade_ops($a, $answers)); };
$xml = fn(?array $b, string $tag) => $b === null ? null : (string)simplexml_load_string($b['xml'])->$tag;

/* 1. the template added --tmpfs=/run, old settings have no Extra Parameters */
$a = $app('canarypad'); $p = $params($a);
t(count($p) === 1 && $p[0]['key'] === 'param:--tmpfs /run' && $p[0]['template'] === '--tmpfs=/run' && $p[0]['had'] === false && $p[0]['action'] === 'add' && $p[0]['refused'] === '', 'missing --tmpfs=/run: one finding, action add');
t(empty($p[0]['check']), 'an other difference, not one to check first');
t(($p[0]['reason'] ?? '') === 'Add --tmpfs=/run to Extra Parameters: the app no longer stops after a restart. Existing installs: add --tmpfs=/run to Extra Parameters by hand.' && $p[0]['reasonFrom'] === 'changes', "the template's own reason, from its change log");
t(strpos($p[0]['why'], 'The template\'s change log says: "Add --tmpfs=/run') !== false && strpos($p[0]['note'] ?? '', 'Docker mounts an empty folder in memory') === 0 && strpos($p[0]['why'], 'Docker mounts') === false, 'why: the reason; Docker\'s note on its own (the page shows it once, with its link)');
t(strpos($p[0]['why'], "can't tell whether the template added this after you installed the app or you took it out") !== false, 'why: says plainly that it cannot tell added from removed');
t(strpos($p[0]['why'], 'Add to Extra Parameters puts only these words at the end of yours') !== false, 'why: what the answer does');
t(($p[0]['noteSource'] ?? '') === 'https://docs.docker.com/engine/storage/tmpfs/', "the note names Docker's page");
$b = $build($a, [['id' => $p[0]['id'], 'type' => 'param']]);
t($xml($b, 'ExtraParams') === '--tmpfs=/run', 'Add to Extra Parameters: --tmpfs=/run');
t(($b['rows'][0]['head'] ?? '') === 'Extra Parameters: you answered Add to Extra Parameters for --tmpfs /run' && $b['rows'][0]['old'] === ['Extra Parameters', 'none', true] && $b['rows'][0]['new'] === ['Extra Parameters', '--tmpfs=/run', false], 'the row shows the exact before and after');
t($xml($build($a, []), 'ExtraParams') === '' && $xml($build($a, [['id' => $p[0]['id'], 'type' => 'keep']]), 'ExtraParams') === '', 'no answer, or Leave it out of mine: nothing added');
$set = fn(string $name, ?string $line) => $line === null ? @unlink("$W/fake/c/$name") : file_put_contents("$W/fake/c/$name", "$line\n");
$set('canarypad', "aaa$up");
$plan = cs_plan_app($a, cs_template_data($entry('canarypad')), [['id' => $p[0]['id'], 'type' => 'param']]);
t($plan !== null && !$plan['blocks'] && count($plan['rows']) === 1, 'the Finish step offers the upgrade for this answer alone');
$open = cs_upgrade_open($a, cs_template_data($entry('canarypad')), [['id' => $p[0]['id'], 'type' => 'param']]);
t(isset($open['url']) && (string)simplexml_load_file(cs_upgrade_file('canarypad'))->ExtraParams === '--tmpfs=/run' && strpos(file_get_contents("$W/tpl/my-canarypad.xml"), 'tmpfs') === false,
  'open: the upgraded settings have it, the saved template is untouched until Apply');

/* 2. control: the same option in the other spelling, or the same spelling: no finding */
t($params($app('canaryspelled')) === [], 'control: --tmpfs /run in old settings, --tmpfs=/run in the template: no finding');
t(cs_param_findings('--tmpfs=/run', '--tmpfs=/run') === [] && cs_param_findings('-e TZ=UTC', '--env=TZ=UTC') === [] && cs_param_findings('--init=true', '--init') === [] && cs_param_findings('--init', '--init=true') === [], 'control: same spelling, -e and --env=, a flag written =true on either side');
t(cs_param_findings('--tmpfs /run:noexec', '--tmpfs=/run') === [], 'the same path with mount options of your own is set: no finding (before the fix: replace, which dropped them)');

/* 3. options of your own stay, the new one goes at the end */
$a = $app('canaryown'); $p = $params($a);
t(count($p) === 1 && $p[0]['action'] === 'add' && ($a['paramOnly']['extra'] ?? 0) === 2, 'own options: one finding, and a count of 2 options only in yours');
t(strpos(json_encode($a), '512m') === false && strpos(json_encode($a), 'cpus') === false && strpos(json_encode($a), '--memory') === false, 'the report holds no word of old settings, not even the option names');
t($xml($build($a, [['id' => $p[0]['id'], 'type' => 'param']]), 'ExtraParams') === '--memory=512m --cpus=1 --tmpfs=/run', 'Add: your options stay exactly, --tmpfs=/run at the end');

/* 4. quotes in yours stay as written: an add appends, it never writes yours out again */
$a = $app('canaryquoted'); $p = $params($a);
$b = $build($a, [['id' => $p[0]['id'], 'type' => 'param']]);
t($xml($b, 'ExtraParams') === '--label "example.note=two words" --tmpfs=/run' && !$b['notes'], 'quoted options: kept verbatim, the new words after them, no note');

/* 5. shell use: a finding that says why, and no action */
$a = $app('canaryshell'); $p = $params($a);
t(count($p) === 1 && $p[0]['key'] === 'param:*' && $p[0]['refused'] === 'shell' && $p[0]['action'] === '' && !isset($p[0]['words']), 'shell use in old settings: one finding, refused, no words to apply');
t(strpos($p[0]['why'], 'use the shell for more than plain words') !== false && strpos($p[0]['why'], 'The template sets: --tmpfs=/run') !== false && strpos($p[0]['why'], '$(id') === false, 'why: says why, names the template\'s words, never yours');
t(strpos(json_encode($a), 'example.id') === false, 'the shell words of old settings are not in the report');
$ops = cs_upgrade_ops($a, [['id' => $p[0]['id'], 'type' => 'param']]);
t(($ops['params'] ?? []) === [] && $xml($build($a, [['id' => $p[0]['id'], 'type' => 'param']]), 'ExtraParams') === '--label example.id=$(id -u)', 'an answer for it changes nothing');
foreach (['--memory=1g #note' => 'a # comment', "--memory=1g\n--cpus=1" => 'a new line', '--memory=1g \\' => 'a backslash at the end', "--memory=1g \\\n--cpus=1" => 'a backslash before a new line'] as $v => $what)
  t(cs_split_args($v) === null && cs_param_findings($v, '--tmpfs=/run')[0]['refused'] === 'shell', "refused: $what");
t(cs_split_args('--label=a#b "#c"') === ['--label=a#b', '#c'], 'control: a # inside a word or in quotes is a plain character');
t(cs_param_findings('', '--label x=$(id)') === [] && cs_param_findings('--label x=$(id)', '') === [], "the template's own shell use, or no template words: no finding");

/* 6. secret-like values are never shown */
$a = $app('secretpad'); $p = $params($a);
$b = $build($a, [['id' => $p[0]['id'], 'type' => 'param']]);
t($xml($b, 'ExtraParams') === '-e EXAMPLE_API_KEY=example-secret-value-1234 --init', 'Add keeps your secret-like value in the settings');
t($b['rows'][0]['old'][1] === '-e EXAMPLE_API_KEY=(hidden)' && $b['rows'][0]['new'][1] === '-e EXAMPLE_API_KEY=(hidden) --init' && strpos(json_encode($b['rows']), 'example-secret') === false, 'the rows show it as (hidden)');
t(strpos(json_encode($a), 'example-secret') === false, 'and the report never holds it');
$sec = cs_param_findings('', '-e EXAMPLE_TOKEN=changeme')[0];
t($sec['template'] === '-e EXAMPLE_TOKEN=(hidden)' && !empty($sec['secret']) && cs_param_reason("<Container><Changes>- -e EXAMPLE_TOKEN=changeme</Changes></Container>", '', $sec) === [], "a template's secret-like value is hidden too, and no reason line can quote it");
$rep = ['apps' => [['name' => 'secretpad', 'file' => 'my-secretpad.xml', 'findings' => [['kind' => 'param', 'key' => 'param:--env EXAMPLE_API_KEY']]]]];
t(cs_field_value($rep, 'secretpad', 'param:--env EXAMPLE_API_KEY', "$W/tpl") === ['state' => 'hidden'], 'the page asks for a secret-like option: hidden');
foreach (['API_KEY' => true, 'EXAMPLE_API_KEY' => true, 'DB_USER_PASSWORD' => true, 'apiToken' => true, 'DATABASE_URL' => true,
          'TOKEN_NAME' => false, 'PASSWORD_FILE' => false, 'MYSQL_RANDOM_ROOT_PASSWORD' => false, 'PUBLIC_KEY' => false, 'TZ' => false, 'KEY' => false] as $nm => $want)
  t(cs_secret_name($nm) === $want, "secret-like name $nm: " . ($want ? 'yes' : 'no'));
t(cs_param_shown('-ePASSWORD=x --password abc --token=def -e TZ=UTC') === '(hidden) --password (hidden) --token=(hidden) -e TZ=UTC', 'every way of writing a secret-like option is hidden');

/* 7. Post Arguments: options only when the command is the same */
$a = $app('cmdpad'); $p = $params($a);
t(count($p) === 1 && $p[0]['key'] === 'post:--log-level' && $p[0]['where'] === 'post' && $p[0]['action'] === 'add', 'Post Arguments: the same command, a missing option: add');
t(($p[0]['reason'] ?? '') === 'Post Arguments: server --log-level=info prints one line per request.' && $p[0]['reasonFrom'] === 'description', "no change log: the reason from the template's description");
$b = $build($a, [['id' => $p[0]['id'], 'type' => 'param']]);
t($xml($b, 'PostArgs') === 'server --log-level=info' && $xml($b, 'ExtraParams') === '' && $b['rows'][0]['head'] === 'Post Arguments: you answered Add to Post Arguments for --log-level', 'Add to Post Arguments');
t($b['rows'][0]['old'][1] === '(hidden)' && $b['rows'][0]['new'][1] === '(hidden) --log-level=info', 'the command words of Post Arguments are not shown');
$p = $params($app('cmdother'));
t(count($p) === 1 && $p[0]['refused'] === 'command' && $p[0]['action'] === '' && strpos($p[0]['why'], 'start with other words than the template') !== false, 'another command: shown, no action, says why');
t(cs_param_findings('', 'server --log-level info', 'post')[0]['refused'] === 'command', 'no Post Arguments at all: another command too');

/* 8. the add is checked against the saved file again */
$a = $app('canarypad'); $p = $params($a);
file_put_contents("$W/tpl/my-canarypad.xml", str_replace('<ExtraParams></ExtraParams>', '<ExtraParams>--tmpfs /run</ExtraParams>', file_get_contents("$W/tpl/my-canarypad.xml")));
t($xml($build($a, [['id' => $p[0]['id'], 'type' => 'param']]), 'ExtraParams') === '--tmpfs /run', 'added by hand since the check: not added twice');

/* 9. the text to copy */
$r = ['apps' => [$app('canaryshell'), $app('cmdpad')]];
$s = cs_share_text($r, [], [], '2026.12.13a', '7.4.0');
t(strpos($s, '- Extra Parameters: old settings use the shell, not compared') !== false && strpos($s, '- Post Arguments: the template sets --log-level, old settings do not') !== false && strpos($s, 'example.id') === false, 'copy text: both kinds, no word of yours');

/* CodeRabbit round of 2026-12-13 (cr5), each input as reported */
$pf = fn(string $saved, string $tpl, string $w) => cs_param_findings($saved, $tpl, $w);
$c = $pf('', '-eAPI_KEY=canary', 'extra');
t(count($c) === 1 && $c[0]['label'] === '--env API_KEY' && strpos(json_encode(array_diff_key($c[0], ['words' => 1])), 'canary') === false, 'compact -eAPI_KEY=canary: keyed by the name, the value in no shown field (words stay for the upgrade, as for --env)');
$c = $pf('--env API_KEY=other', '-eAPI_KEY=canary', 'extra');
t(count($c) === 1 && $c[0]['action'] === 'replace' && strpos(json_encode(array_diff_key($c[0], ['words' => 1])), 'canary') === false, 'compact and long -e of one name are the same option');
$c = $pf('a $(b)', '--token=canary --tmpfs=/run', 'extra');
t(count($c) === 1 && $c[0]['refused'] === 'shell' && $c[0]['template'] === '--token=(hidden) --tmpfs=/run', 'shell-refused card: the template\'s secret-like value hidden, the rest readable');
$c = $pf('program', 'program --restart=always', 'post');
t(count($c) === 1 && !isset($c[0]['note']) && ($pf('', '--restart=always', 'extra')[0]['note'] ?? '') !== '', 'Docker\'s note only for Extra Parameters, not for a program\'s --restart');
$c = array_column($pf('server --verbose run', 'server --verbose stop --cache=on', 'post'), null, 'label');
t(($c['--verbose']['refused'] ?? '') === 'words' && ($c['--verbose']['action'] ?? 'x') === '' && ($c['--cache']['action'] ?? '') === 'add', 'Post Arguments: a value that may be the next command is not replaced; a new --cache=on is still added');
t(strpos(cs_diagnosis(['name' => 'x'], $c['--verbose'] + ['kind' => 'param']), 'can\'t tell an option\'s value from the program\'s own words') !== false, 'why: says why no change is offered');
$c = $pf('grep -i -- pattern /input', 'grep -i -n -- pattern /input', 'post');
t(count($c) === 1 && $c[0]['refused'] === 'words' && $c[0]['action'] === '', 'Post Arguments with -- : nothing is put after the end of the options');
$c = $pf('server --log-level warn', 'server --log-level=info', 'post');
t(count($c) === 1 && $c[0]['refused'] === 'words', 'control for two words: yours written with a separate value is not replaced either');
$c = $pf('server --log-level=warn', 'server --log-level=info', 'post');
t(count($c) === 1 && $c[0]['action'] === 'replace', 'control: both written --opt=value can be replaced');
/* live check 2026-12-13: your own mount options on the same path count as set (no finding); controls */
$c = $pf('--tmpfs=/run:rw,noexec,nosuid,size=16m --memory=512m --cap-drop=ALL', '--tmpfs=/run', 'extra');
t($c === [], 'your --tmpfs=/run:rw,noexec,nosuid,size=16m sets the template\'s --tmpfs=/run: no finding');
t($pf('--tmpfs /run:size=16m', '--tmpfs /run', 'extra') === [] && $pf('-v /a:/b:ro', '-v /a:/b', 'extra') === [] && $pf('--device=/dev/dri:/dev/dri', '--device=/dev/dri', 'extra') === [], 'the other spelling, -v with :ro and --device with a path: no finding');
$c = $pf('--tmpfs=/run', '--tmpfs=/run:size=16m', 'extra');
t(count($c) === 1 && $c[0]['action'] === 'replace', 'control: the template adds mount options to yours: differs, replace offered');
$c = $pf('--tmpfs=/runner:size=1m', '--tmpfs=/run', 'extra');
t(count($c) === 1 && $c[0]['action'] === 'add', 'control: another path that starts the same is not the same mount');
$c = $pf('--tmpfs=/run=x', '--tmpfs=/run', 'extra');
t(count($c) === 1 && $c[0]['action'] === 'replace', 'control: only a ":" starts mount options (/run=x is another value)');
$c = $pf('-p 8080:80', '-p 8080', 'extra');
t(count($c) === 1 && $c[0]['action'] === 'replace', 'control: --publish 8080:80 is not 8080 with options');
/* CodeRabbit round of 2026-12-13 (cr7) */
$c = $pf('server', 'server --verbose run', 'post');
t(count($c) === 1 && $c[0]['refused'] === 'words' && $c[0]['action'] === '', 'Post Arguments: an added option with a separate word (maybe the next command) is not added');
$c = $pf('server', 'server --verbose=run', 'post');
t(count($c) === 1 && $c[0]['refused'] === '' && $c[0]['action'] === 'add', 'control: the same option written --opt=value is added');
$c = $pf('', '--tmpfs /run', 'extra');
t(count($c) === 1 && $c[0]['action'] === 'add', 'control: Extra Parameters are Docker\'s own options, a separate value is still added');
t(cs_param_shown('-lTOKEN=canary -lcom.example=x') === '(hidden) -lcom.example=x' && cs_param_shown('-eTOKEN=canary') === '(hidden)', 'compact -l with a secret-like name is hidden like compact -e; other labels stay');
$f = $pf('', '--tmpfs=/run', 'extra')[0];
t(cs_param_reason('<Container><Changes>- Add --tmpfs=/run and --token=canary' . "\n" . '- Add --tmpfs=/run so it starts</Changes></Container>', '', $f) === ['reason' => 'Add --tmpfs=/run so it starts', 'reasonFrom' => 'changes'], 'reason: a change-log line naming a secret-like option is skipped, the next one used');
t(cs_param_reason('', 'Needs --tmpfs=/run with API_KEY=x.', $f) === [], 'reason: a description sentence naming a secret-like variable is not used');

echo "$n tests, " . ($fail ? 'FAILED' : 'all passed') . "\n";
exit($fail);
