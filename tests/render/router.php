<?php
/* Local render harness (php -S, build host only). Unraid's stylesheets, the page body run as PageBuilder does. */
$theme = getenv('THEME') ?: 'black';
$webroot = getenv('WEBROOT');
$plug = "$webroot/plugins/unraid-chronostasis";
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
/* test only: CS_TEST_FAILJOBS names a file holding N; the job list answers N times, then once with an error, as a server
   that did not answer would (the page then shows its "Could not ask" note), then normally again */
if (($ft = getenv('CS_TEST_FAILJOBS')) && is_file($ft) && $uri === '/plugins/unraid-chronostasis/include/action.php' && ($_POST['action'] ?? '') === 'jobs') {
  $left = (int)file_get_contents($ft);
  if ($left > 0) file_put_contents($ft, (string)($left - 1));
  else { unlink($ft); http_response_code(500); header('Content-Type: application/json'); echo '{"ok":false,"error":"test: no answer"}'; return true; }
}
if (preg_match('~^/plugins/unraid-chronostasis/include/(status|action)\.php$~', $uri, $m)) { require "$plug/include/{$m[1]}.php"; return true; }
if ($uri === '/axe.min.js' && getenv('AXE_JS')) { header('Content-Type: text/javascript'); readfile(getenv('AXE_JS')); return true; }
if (strpos($uri, '/plugins/') === 0 || strpos($uri, '/webGui/') === 0) return false;
$docroot = $webroot;
$var = @parse_ini_file(getenv('CS_VARINI')) ?: [];
$page = isset($_GET['about']) ? 'ChronostasisAbout.page' : (isset($_GET['plugins']) ? 'ChronostasisPlugins.page' : 'ChronostasisCheck.page');
$legacy = getenv('WEBGUI') === '6.12';
$styles = $legacy ? ['default-fonts', 'default-cases', 'font-awesome', "default-$theme", "dynamix-$theme"]
                  : ['default-fonts', 'default-cases', 'font-awesome', 'default-color-palette', 'default-base', 'default-dynamix', "themes/$theme"];
?><!DOCTYPE html><html lang="en" class="Theme--<?=htmlspecialchars($theme)?>"><head><meta charset="utf-8">
<?php foreach ($styles as $c): ?><link rel="stylesheet" href="/webGui/styles/<?=$c?>.css"><?php endforeach; ?>
<style>body{padding:16px;background:var(--background-color,#111);color:var(--text-color,#ddd)}</style></head><body>
<?php eval('?>' . explode("\n---\n", file_get_contents("$plug/$page"), 2)[1]); ?>
<?php if (isset($_GET['axe'])): ?>
<script src="/axe.min.js"></script>
<script>/* test only: axe-core on the plugin's own part of the page (Unraid's header is not ours), target-size included;
   with openall every details element is opened first, so closed findings are checked too. The result goes into the
   DOM for --dump-dom; screenshots never load this. */
window.addEventListener('load', function () {
  if (/[?&]openall/.test(location.search)) document.querySelectorAll('details').forEach(function (d) { d.open = true; });
  axe.run(document.querySelector('.cs'), { resultTypes: ['violations'], rules: { 'target-size': { enabled: true } } }).then(function (r) {
    var p = document.createElement('pre'); p.id = 'axe-out';
    p.textContent = JSON.stringify(r.violations.map(function (v) { return [v.id, v.impact, v.nodes.length, v.nodes[0].target.join(' ')]; }));
    document.body.appendChild(p);
  });
});
</script>
<?php endif; ?>
<?php if (isset($_GET['do'])): ?>
<script>/* test only: steps of ?do=, one a beat. A selector clicks; find:TEXT presses Next until the walkthrough shows
   TEXT; pick:VALUE chooses in the pairing list; open:NAME opens the app whose row names NAME; see:TEXT waits until the job
   cards (#cs-jobs, not this script) show TEXT. */
(function(){var q=<?=json_encode(explode(',', (string)$_GET['do']))?>;
function nextBtn(){return document.getElementById('cs-next');}
function n(){if(!q.length)return;var s=q[0];
if(s.indexOf('find:')===0){if(document.getElementById('cs-walk').textContent.indexOf(s.slice(5))>=0)q.shift();else{var x=nextBtn();if(x)x.click();}}
else if(s.indexOf('pick:')===0){var o=document.getElementById('cs-other'),m=document.getElementById('cs-pairshow');if(o){o.value=s.slice(5);o.dispatchEvent(new Event('change'));q.shift();}else if(s==='pick:not paired')q.shift();else if(m)m.click();}
else if(s.indexOf('see:')===0){var jb=document.getElementById('cs-jobs');if(jb&&jb.textContent.indexOf(s.slice(4))>=0)q.shift();}
else if(s.indexOf('open:')===0){var hs=[].filter.call(document.querySelectorAll('.cs-head'),function(b){return b.textContent.indexOf(s.slice(5))>=0;}),h=hs.filter(function(b){return b.getAttribute('aria-expanded')==='false';})[0];if(h){q.shift();h.click();}else if(hs.length)q.shift();}
else{var e=document.querySelector(s);if(e){q.shift();e.click();}}
setTimeout(n,120);}setTimeout(n,500);})();
</script>
<?php endif; ?>
</body></html>
