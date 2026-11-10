/* Tourfecto booking widget loader. Usage:
 * <script src="https://tourfecto.pro/assets/js/tf-booking-widget.js" data-site="SLUG" data-tour="TOUR" async></script>
 * No secrets: it only inserts an iframe pointing at this script's own origin. Allowed parent domains are enforced by the server (frame-ancestors). */
(function () {
  var s = document.currentScript;
  if (!s) return;
  var site = s.getAttribute('data-site'), tour = s.getAttribute('data-tour');
  if (!/^[A-Za-z0-9._-]+$/.test(site || '') || !/^[A-Za-z0-9._-]+$/.test(tour || '')) return;
  var origin; try { origin = new URL(s.src).origin; } catch (e) { return; }
  var f = document.createElement('iframe');
  f.src = origin + '/embed/' + encodeURIComponent(site) + '/tours/' + encodeURIComponent(tour) + (s.getAttribute('data-lang') === 'en' ? '?lang=en' : '');
  f.title = 'Booking';
  f.loading = 'lazy';
  f.style.cssText = 'width:100%;max-width:520px;border:0;display:block;min-height:480px';
  f.setAttribute('allow', 'payment');
  var target = s.getAttribute('data-target') && document.querySelector(s.getAttribute('data-target'));
  if (target) target.appendChild(f); else s.parentNode.insertBefore(f, s.nextSibling);
  window.addEventListener('message', function (ev) {
    if (ev.origin !== origin || ev.source !== f.contentWindow || !ev.data || ev.data.type !== 'tf-booking-height') return;
    var h = parseInt(ev.data.height, 10);
    if (h > 200 && h < 5000) f.style.height = h + 'px';
  });
})();
