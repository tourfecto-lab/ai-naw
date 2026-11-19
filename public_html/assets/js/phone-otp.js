/* Tourfecto - phone OTP UI (settings card + post-signup prompt). Uses /api/otp/* with CSRF header. Inert unless the server rendered the markup. */
(function () {
  'use strict';
  var FLAG = 'tf_otp_prompt';

  function store(op, k, v) {
    try { return op === 'get' ? window.sessionStorage.getItem(k) : op === 'set' ? window.sessionStorage.setItem(k, v) : window.sessionStorage.removeItem(k); } catch (e) { return null; }
  }
  function csrfToken(card) {
    var m = document.querySelector('meta[name="csrf-token"]');
    return (card && card.getAttribute('data-csrf')) || window.TF_CSRF_TOKEN || (m && m.getAttribute('content')) || '';
  }
  function post(url, body, token) {
    body = body || {};
    body.csrf_token = token;
    return fetch(url, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': token },
      body: JSON.stringify(body)
    }).then(function (r) { return r.json().catch(function () { return { success: false }; }); });
  }

  /* ---- post-signup prompt (non-blocking, dismissible) ---- */
  var prompt = document.getElementById('tfOtpPrompt');
  if (prompt) {
    if (store('get', FLAG) === '1') {
      prompt.style.display = 'flex';
      var close = document.getElementById('tfOtpPromptClose');
      if (close) close.addEventListener('click', function () { store('remove', FLAG); prompt.style.display = 'none'; });
      var link = prompt.querySelector('a');
      if (link) link.addEventListener('click', function () { store('remove', FLAG); });
    }
  }

  /* ---- settings card ---- */
  var card = document.getElementById('tfOtpCard');
  var sendBtn = document.getElementById('tfOtpSend');
  if (!card || !sendBtn) return;
  var codeIn = document.getElementById('tfOtpCode');
  var verifyBtn = document.getElementById('tfOtpVerify');
  var msg = document.getElementById('tfOtpMsg');
  var token = csrfToken(card);
  var timer = null;

  function t(k, fb) { return card.getAttribute('data-m-' + k) || fb || ''; }
  function say(text, ok) {
    msg.textContent = text || '';
    msg.style.color = ok ? '#0e9f6e' : '#dc2626';
  }
  function errText(j) { return (j && (j.error || j.message)) || t('fail'); }

  function countdown(sec) {
    clearInterval(timer);
    sendBtn.disabled = true;
    function tick() {
      if (sec <= 0) {
        clearInterval(timer);
        sendBtn.disabled = false;
        sendBtn.textContent = t('resend');
        return;
      }
      sendBtn.textContent = t('resend_in') + ' ' + sec + ' ' + t('seconds');
      sec--;
    }
    tick();
    timer = setInterval(tick, 1000);
  }

  sendBtn.addEventListener('click', function () {
    sendBtn.disabled = true;
    say(t('sending'), true);
    post('/api/otp/send', {}, token).then(function (j) {
      if (j && j.success) {
        say(t('sent'), true);
        codeIn.style.display = ''; verifyBtn.style.display = '';
        codeIn.value = ''; codeIn.focus();
        countdown(60);
        return;
      }
      say(errText(j), false);
      var ra = j && j.details && parseInt(j.details.retry_after, 10);
      if (ra > 0) { codeIn.style.display = ''; verifyBtn.style.display = ''; countdown(ra); } else { sendBtn.disabled = false; }
    }).catch(function () { say(t('net'), false); sendBtn.disabled = false; });
  });

  codeIn.addEventListener('input', function () {
    codeIn.value = codeIn.value.replace(/[٠-٩]/g, function (d) { return String(d.charCodeAt(0) - 0x660); }).replace(/\D/g, '').slice(0, 6);
    if (codeIn.value.length === 6) verifyBtn.focus();
  });
  codeIn.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); verifyBtn.click(); } });

  verifyBtn.addEventListener('click', function () {
    var code = codeIn.value;
    if (!/^\d{6}$/.test(code)) { say(t('bad_code'), false); return; }
    verifyBtn.disabled = true;
    say(t('verifying'), true);
    post('/api/otp/verify', { code: code }, token).then(function (j) {
      if (j && j.success) {
        store('remove', FLAG);
        say(t('verified'), true);
        setTimeout(function () { window.location.reload(); }, 900);
        return;
      }
      say(errText(j), false);
      verifyBtn.disabled = false;
    }).catch(function () { say(t('net'), false); verifyBtn.disabled = false; });
  });
})();
