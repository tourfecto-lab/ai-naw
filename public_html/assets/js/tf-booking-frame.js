/* Booking widget (iframe page). CSP-safe: no inline code. Reads config from data- attributes only. */
(function () {
  var root = document.getElementById('tfw');
  if (!root) return;
  var base = root.getAttribute('data-base'), lang = root.getAttribute('data-lang') === 'en' ? 'en' : 'ar';
  var T = lang === 'en'
    ? { pick: 'Choose a date', left: 'left', sold: 'Sold out', adults: 'Adults', children: 'Children', name: 'Full name', phone: 'Phone', email: 'Email', go: 'Book now', none: 'No dates available right now.', total: 'Total', done: 'Booking received. Reference:', err: 'Could not complete the booking.' }
    : { pick: 'اختار التاريخ', left: 'متبقي', sold: 'خلصت', adults: 'بالغين', children: 'أطفال', name: 'الاسم', phone: 'الهاتف', email: 'الإيميل', go: 'احجز الآن', none: 'مفيش تواريخ متاحة حاليًا.', total: 'الإجمالي', done: 'تم استلام الحجز. رقم الحجز:', err: 'تعذر إتمام الحجز.' };
  var date = '';
  function el(tag, attrs, text) { var e = document.createElement(tag); for (var k in (attrs || {})) e.setAttribute(k, attrs[k]); if (text) e.textContent = text; return e; }
  function field(label, name, type, val) { var l = el('label', {}, label); var i = el('input', { name: name, type: type }); if (val !== undefined) i.value = val; l.appendChild(i); return { l: l, i: i }; }
  function resize() { try { parent.postMessage({ type: 'tf-booking-height', height: document.documentElement.scrollHeight + 8 }, '*'); } catch (e) {} }
  var h = el('h1', {}, root.getAttribute('data-name') + ' — ' + root.getAttribute('data-price') + ' ' + root.getAttribute('data-currency'));
  var grid = el('div', { 'class': 'tf-dates', role: 'listbox', 'aria-label': T.pick });
  var ad = field(T.adults, 'adults_count', 'number', 1), ch = field(T.children, 'children_count', 'number', 0);
  var nm = field(T.name, 'customer_name', 'text'), ph = field(T.phone, 'customer_phone', 'tel'), em = field(T.email, 'customer_email', 'email');
  ad.i.min = 1; ch.i.min = 0;
  var quote = el('div', { 'class': 'tf-msg', role: 'status' }), msg = el('div', { 'class': 'tf-msg', role: 'status' });
  var go = el('button', { type: 'button', 'class': 'tf-go' }, T.go);
  [h, grid, ad.l, ch.l, nm.l, ph.l, em.l, quote, go, msg].forEach(function (n) { root.appendChild(n); });

  function q() { return 'start_date=' + encodeURIComponent(date) + '&adults_count=' + encodeURIComponent(ad.i.value) + '&children_count=' + encodeURIComponent(ch.i.value); }
  function updateQuote() {
    quote.textContent = '';
    if (!date) return;
    fetch(base + '/quote?' + q(), { headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (r) {
      quote.textContent = r.success && r.data ? T.total + ': ' + r.data.total + ' ' + r.data.currency : (r.error || '');
      resize();
    }).catch(function () {});
  }
  [ad.i, ch.i].forEach(function (i) { i.addEventListener('input', updateQuote); });

  var from = new Date(), to = new Date(); to.setDate(to.getDate() + 90);
  function iso(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  fetch(base + '/availability?from=' + iso(from) + '&to=' + iso(to), { headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (r) {
    var list = r.success && r.data ? r.data.dates : [];
    if (!list.length) { grid.appendChild(el('p', {}, T.none)); resize(); return; }
    list.forEach(function (d) {
      var b = el('button', { type: 'button', 'class': 'tf-d', role: 'option' }, d.date);
      b.appendChild(el('small', {}, d.sold_out ? T.sold : T.left + ' ' + d.remaining));
      if (d.sold_out) b.disabled = true;
      b.addEventListener('click', function () {
        Array.prototype.forEach.call(grid.children, function (c) { c.classList && c.classList.remove('sel'); });
        b.classList.add('sel'); date = d.date; updateQuote();
      });
      grid.appendChild(b);
    });
    resize();
  }).catch(function () { grid.appendChild(el('p', {}, T.none)); resize(); });

  go.addEventListener('click', function () {
    msg.className = 'tf-msg';
    if (!date || !nm.i.value.trim()) { msg.className = 'tf-msg tf-err'; msg.textContent = T.pick + ' / ' + T.name; return; }
    go.disabled = true;
    var rnd = new Uint8Array(16); crypto.getRandomValues(rnd);
    var payload = { start_date: date, adults_count: ad.i.value, children_count: ch.i.value, customer_name: nm.i.value, customer_phone: ph.i.value, customer_email: em.i.value, request_token: Array.prototype.map.call(rnd, function (v) { return ('0' + v.toString(16)).slice(-2); }).join('') };
    fetch(base + '/book', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(payload) })
      .then(function (r) { return r.json(); }).then(function (r) {
        go.disabled = false;
        if (r.success && r.data && r.data.checkout_url) { window.open(r.data.checkout_url, '_top'); return; }
        if (r.success) { msg.textContent = T.done + ' ' + ((r.data && r.data.booking_reference) || ''); resize(); return; }
        msg.className = 'tf-msg tf-err'; msg.textContent = r.error || T.err; resize();
      }).catch(function () { go.disabled = false; msg.className = 'tf-msg tf-err'; msg.textContent = T.err; });
  });
  resize();
})();
