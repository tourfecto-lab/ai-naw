/* Date picker for the generated booking site: shows only available dates with remaining seats.
 * Progressive enhancement: if nothing is configured/available, the native date input stays as is. */
(function () {
  var form = document.getElementById('wsBookingForm'), box = document.getElementById('wsDatePicker');
  if (!form || !box || /\/rooms\//.test(form.getAttribute('data-action') || '')) return;
  var input = form.elements.start_date;
  if (!input) return;
  var lang = (document.documentElement.lang || 'ar').slice(0, 2) === 'en' ? 'en' : 'ar';
  var L = lang === 'en' ? { left: 'left', sold: 'Sold out' } : { left: 'متبقي', sold: 'خلصت' };
  function iso(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  var from = new Date(), to = new Date(); to.setDate(to.getDate() + 120);
  var url = form.getAttribute('data-action').replace(/\/book$/, '/availability') + '?from=' + iso(from) + '&to=' + iso(to);
  fetch(url, { headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (r) {
    var list = r && r.success && r.data ? r.data.dates : [];
    if (!list.length) return;
    box.style.cssText = 'display:grid;grid-template-columns:repeat(auto-fill,minmax(88px,1fr));gap:6px;margin:8px 0';
    list.forEach(function (d) {
      var b = document.createElement('button');
      b.type = 'button'; b.textContent = d.date; b.style.cssText = 'padding:6px;border:1px solid #ccd;border-radius:8px;background:transparent;color:inherit;cursor:pointer';
      var s = document.createElement('small'); s.style.display = 'block'; s.textContent = d.sold_out ? L.sold : L.left + ' ' + d.remaining; b.appendChild(s);
      if (d.sold_out) { b.disabled = true; b.style.opacity = '.5'; }
      b.addEventListener('click', function () {
        Array.prototype.forEach.call(box.children, function (c) { c.style.outline = ''; });
        b.style.outline = '2px solid currentColor';
        input.value = d.date; input.dispatchEvent(new Event('input', { bubbles: true }));
      });
      box.appendChild(b);
    });
  }).catch(function () {});
})();
