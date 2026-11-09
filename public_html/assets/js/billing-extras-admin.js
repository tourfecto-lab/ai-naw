(function () {
  'use strict';
  var root, P, csrf = '';
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function post(url, body) {
    return P.fetchJSON(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(Object.assign({ csrf_token: csrf }, body || {})) });
  }
  var LABELS = { company_name: 'اسم الشركة', company_address: 'العنوان', company_tax_id: 'الرقم الضريبي', company_email: 'بريد الفواتير', company_phone: 'تليفون' };

  function render(d) {
    csrf = d.csrf_token || csrf;
    var h = '<div class="p-card"><div class="p-card-head"><h3>بيانات الشركة على الفاتورة</h3></div>';
    Object.keys(LABELS).forEach(function (k) {
      h += '<label style="display:block;margin:8px 0 2px">' + LABELS[k] + '</label><input class="p-input" data-k="' + k + '" value="' + esc((d.company || {})[k]) + '">';
    });
    h += '<p style="font-size:12.5px;opacity:.8">نسبة الضريبة حسب الدولة بتتظبط من قواعد الضرائب (الافتراضي: بدون ضريبة). الضريبة مشمولة في السعر.</p>';
    h += '<h3 style="margin-top:16px">مكافأة الإحالة (سنت)</h3><input class="p-input" id="beReward" type="number" min="0" step="1" value="' + esc(d.referral_reward_cents) + '"><p style="font-size:12.5px;opacity:.8">0 = البرنامج مقفول. 500 = 5.00 دولار لرصيد صاحب الكود عند أول باقة مدفوعة للعميل المُحال.</p>';
    h += '<button class="p-btn primary" id="beSave">حفظ</button></div>';

    h += '<div class="p-card" style="margin-top:14px"><div class="p-card-head"><h3>تصدير السجل المالي (CSV)</h3></div>'
      + 'من <input type="date" id="beFrom" class="p-input" style="width:auto;display:inline-block"> إلى <input type="date" id="beTo" class="p-input" style="width:auto;display:inline-block"> '
      + '<a class="p-btn outline" id="beLedgerW" href="#">حركات المحفظة</a> <a class="p-btn outline" id="beLedgerI" href="#">الفواتير</a></div>';

    var cr = (d.coupon_report && d.coupon_report.coupons) || [];
    h += '<div class="p-card" style="margin-top:14px"><div class="p-card-head"><h3>تقرير الكوبونات</h3><span class="p-card-sub">إنشاء وتعديل الأكواد من «الدفع والكوبونات»</span></div><div class="p-table-scroll"><table class="p-table"><thead><tr><th>الكود</th><th>الاستخدام</th><th>المتبقي</th><th>إجمالي الخصم</th><th>ينتهي</th></tr></thead><tbody>';
    cr.forEach(function (c) {
      h += '<tr><td dir="ltr">' + esc(c.code) + '</td><td>' + esc(c.used) + (c.max_redemptions != null ? ' / ' + esc(c.max_redemptions) : '') + '</td><td>' + (c.remaining == null ? '∞' : esc(c.remaining)) + '</td><td dir="ltr">$' + (Number(c.total_discount_cents) / 100).toFixed(2) + '</td><td>' + esc(c.valid_until || '-') + '</td></tr>';
    });
    h += cr.length ? '' : '<tr><td colspan="5">مفيش كوبونات</td></tr>';
    h += '</tbody></table></div></div>';

    var rf = d.referrals || [];
    h += '<div class="p-card" style="margin-top:14px"><div class="p-card-head"><h3>الإحالات</h3></div><div class="p-table-scroll"><table class="p-table"><thead><tr><th>المُحيل</th><th>المُحال</th><th>الحالة</th><th>تنبيهات</th><th></th></tr></thead><tbody>';
    rf.forEach(function (r) {
      h += '<tr><td>' + esc(r.referrer_email) + '</td><td>' + esc(r.referred_email) + '</td><td>' + esc(r.status) + (Number(r.reward_cents) ? ' ($' + (r.reward_cents / 100).toFixed(2) + ')' : '') + '</td><td>' + esc(r.flags || '') + '</td><td>'
        + ((r.status === 'flagged' || r.status === 'pending') ? '<button class="p-btn outline" data-act="approve" data-id="' + r.id + '">موافقة</button> <button class="p-btn outline" data-act="reject" data-id="' + r.id + '">رفض</button>' : '') + '</td></tr>';
    });
    h += rf.length ? '' : '<tr><td colspan="5">مفيش إحالات</td></tr>';
    h += '</tbody></table></div></div>';
    root.innerHTML = h;

    root.querySelector('#beSave').onclick = function () {
      var body = { referral_reward_cents: parseInt(root.querySelector('#beReward').value || '0', 10) };
      root.querySelectorAll('[data-k]').forEach(function (i) { body[i.getAttribute('data-k')] = i.value; });
      post('/api/admin/billing-extras/settings', body).then(function (r) { P.toast(r.success ? 'اتحفظ' : (r.error || 'تعذر الحفظ'), r.success ? 'success' : 'error'); });
    };
    function ledger(kind) {
      return function (e) {
        e.preventDefault();
        var q = 'kind=' + kind + '&from=' + encodeURIComponent(root.querySelector('#beFrom').value) + '&to=' + encodeURIComponent(root.querySelector('#beTo').value);
        window.location.href = '/admin/export/ledger?' + q;
      };
    }
    root.querySelector('#beLedgerW').onclick = ledger('wallet');
    root.querySelector('#beLedgerI').onclick = ledger('invoices');
    root.querySelectorAll('[data-act]').forEach(function (b) {
      b.onclick = function () {
        post('/api/admin/billing-extras/referral/' + b.getAttribute('data-id') + '/' + b.getAttribute('data-act')).then(function (r) { P.toast(r.success ? 'تم' : (r.error || 'تعذر'), r.success ? 'success' : 'error'); load(); });
      };
    });
  }
  function load() { P.fetchJSON('/api/admin/billing-extras').then(function (r) { if (r.success) render(r.data); else root.textContent = r.error || 'تعذر التحميل'; }); }
  window.BillingExtrasAdmin = { init: function (panel) { P = panel; root = document.getElementById('beAdmin'); load(); } };
})();
