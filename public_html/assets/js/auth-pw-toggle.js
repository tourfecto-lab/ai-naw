/* زر إظهار/إخفاء كلمة المرور لأي input[type=password] في صفحات الدخول والتسجيل وإعادة التعيين */
(function () {
  var ar = (document.documentElement.lang || 'ar').toLowerCase().indexOf('ar') === 0;
  var showLabel = ar ? 'إظهار كلمة المرور' : 'Show password';
  var hideLabel = ar ? 'إخفاء كلمة المرور' : 'Hide password';
  var eye = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>';
  var eyeOff = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.9 10.9 0 0112 19C5 19 1 12 1 12a18.5 18.5 0 015.06-5.94M9.9 4.24A10.9 10.9 0 0112 4c7 0 11 8 11 8a18.5 18.5 0 01-2.16 3.19M1 1l22 22"/></svg>';
  function wrap(input) {
    if (input.closest('.pw-wrap')) return;
    var box = document.createElement('span');
    box.className = 'pw-wrap';
    input.parentNode.insertBefore(box, input);
    box.appendChild(input);
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'pw-toggle';
    btn.setAttribute('aria-label', showLabel);
    btn.setAttribute('aria-pressed', 'false');
    btn.innerHTML = eye;
    btn.addEventListener('click', function () {
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.setAttribute('aria-pressed', show ? 'true' : 'false');
      btn.setAttribute('aria-label', show ? hideLabel : showLabel);
      btn.innerHTML = show ? eyeOff : eye;
    });
    box.appendChild(btn);
  }
  function init() {
    var list = document.querySelectorAll('input[type="password"]');
    for (var i = 0; i < list.length; i++) wrap(list[i]);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
