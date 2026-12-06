/* unraid-chronostasis: the Plugins tab. Starts a check, waits for it, reloads the page (which draws the report
 * server-side), and fills the Copy report box. Text goes in with .value and .textContent only. */
(function () {
  'use strict';
  var me = document.currentScript, root = document.getElementById('cc-root');
  if (!root || !me) return;
  var base = root.getAttribute('data-base'), csrf = me.getAttribute('data-csrf') || '';
  var status = document.getElementById('cc-status'), check = document.getElementById('cc-check'), copy = document.getElementById('cc-copy');
  function post(data) {
    data.csrf_token = csrf;
    var body = Object.keys(data).map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(data[k]); }).join('&');
    return fetch(base + '/include/action.php', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'HTTP ' + r.status }; }); })
      .catch(function (e) { return { ok: false, error: String(e) }; });
  }
  function say(head, rest) {
    status.textContent = '';
    var h = document.createElement('span'); h.className = 'cs-headline'; h.textContent = head; status.appendChild(h);
    if (rest) { var m = document.createElement('span'); m.className = 'cs-muted'; m.textContent = ' ' + rest; status.appendChild(m); }
  }
  var tries = 0;
  function wait() {
    post({ action: 'pluginsstate' }).then(function (r) {
      if (r.ok && r.running && ++tries < 400) { setTimeout(wait, 1500); return; }
      window.location.reload();
    });
  }
  check.addEventListener('click', function () {
    check.disabled = true;
    say('Checking plugins...', 'This page updates when the check is done.');
    post({ action: 'plugins' }).then(function (r) {
      if (r.ok || r.running) { setTimeout(wait, 1000); return; }
      check.disabled = false;
      say('The check did not start', r.error || '');
    });
  });
  if (me.getAttribute('data-running') === '1') setTimeout(wait, 1500);

  var box = document.getElementById('cc-share'), text = document.getElementById('cc-share-text');
  var copyBtn = document.getElementById('cc-share-copy'), msg = document.getElementById('cc-share-msg');
  copy.addEventListener('click', function () {
    box.hidden = false; text.value = 'Building the text...'; msg.textContent = '';
    post({ action: 'pluginsshare' }).then(function (r) {
      text.value = r.ok ? r.text : 'Could not build the text: ' + (r.error || '');
      text.focus(); text.select(); text.scrollTop = 0;
    });
  });
  copyBtn.addEventListener('click', function () {
    text.select();
    var done = function () { msg.textContent = 'Copied.'; };
    var manual = function () { msg.textContent = 'Select the text and copy it with your keyboard: this browser did not allow copying.'; };
    if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text.value).then(done, manual);
    else { try { if (document.execCommand('copy')) done(); else manual(); } catch (e) { manual(); } }
  });
})();
