<?php

/**
 * Admin: "تكلفة المنصة" - صرف الشهر لكل مزوّد/ميزة، التوقع، الميزانيات القابلة للتعديل، kill switch لكل مزوّد، سجل الإيقاف التلقائي،
 * وفحص قيمة تسويق المنصة. أدمن بس + CSRF على كل التعديلات. مفيش أي تأثير على أسعار العملاء.
 */
class AdminCostController extends Controller
{
    private function isAdmin(): bool
    {
        return in_array($this->user['role'] ?? '', ['admin', 'super_admin'], true);
    }

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function usd($v, int $d = 2): string
    {
        return '$' . number_format((float) $v, $d);
    }

    /** GET /admin/platform-cost */
    public function page(array $params = []): array
    {
        if (!$this->isAdmin()) {
            http_response_code(403);
            echo 'Forbidden';
            exit;
        }
        $month = isset($_GET['month']) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', (string) $_GET['month']) ? (string) $_GET['month'] : null;
        $r = new CostReport();
        $o = $r->overview($month);
        $v = $r->valueCheck($month);
        $body = $this->html($o, $v);
        echo $this->renderPanelPage('platform-cost', 'تكلفة المنصة', 'كل دولار بيتصرف على الخدمات المدفوعة، وميزانية بتقف لوحدها', $body, $this->script());
        exit;
    }

    /** GET /api/admin/platform-cost */
    public function data(array $params = []): array
    {
        if (!$this->isAdmin()) {
            return $this->error('Forbidden', 403);
        }
        $r = new CostReport();
        return $this->success(['overview' => $r->overview(), 'value_check' => $r->valueCheck()]);
    }

    /** POST /api/admin/platform-cost/budgets  {budgets: {provider|global: usd}} */
    public function saveBudgets(array $params = []): array
    {
        if (!$this->isAdmin()) {
            return $this->error('Forbidden', 403);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        $in = $this->get('budgets');
        if (!is_array($in) || !$in) {
            return $this->error('ابعت ميزانية واحدة على الأقل', 422);
        }
        $saved = CostGuard::saveBudgets($in);
        if (!$saved) {
            return $this->error('الأرقام لازم تكون أكبر من صفر', 422);
        }
        $this->log('Admin Set Cost Budgets', ['providers' => $saved]);
        return $this->success(['saved' => $saved], 'اتحفظت الميزانيات');
    }

    /** POST /api/admin/platform-cost/pause  {provider, paused: bool} */
    public function pause(array $params = []): array
    {
        if (!$this->isAdmin()) {
            return $this->error('Forbidden', 403);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        $provider = (string) $this->get('provider', '');
        $paused = filter_var($this->get('paused', true), FILTER_VALIDATE_BOOLEAN);
        if (!CostGuard::setPaused($provider, $paused, (int) ($this->user['id'] ?? 0))) {
            return $this->error('مزوّد غير معروف', 422);
        }
        $this->log($paused ? 'Admin Paused Provider' : 'Admin Resumed Provider', ['provider' => $provider]);
        return $this->success(['provider' => $provider, 'paused' => $paused], $paused ? 'اتوقف فورًا' : 'اتفتح تاني');
    }

    // ------------------------------------------------------------------ HTML

    private function html(array $o, array $v): string
    {
        $usd = [self::class, 'usd'];
        $csrf = class_exists('Csrf') ? Csrf::token() : '';
        $h = '<div id="cost-root" data-csrf="' . self::e($csrf) . '" dir="rtl" style="display:grid;gap:16px">';
        if (!$o['tables_ready']) {
            $h .= '<div class="p-card" style="padding:12px;border-inline-start:4px solid #d97706">جداول التكلفة لسه ماتطبقتش (database/migrations/2026_11_19_000001_cost_guard.sql)، والأرقام شغالة من العدّادات الاحتياطية: المجاميع الشهرية بس من غير تفاصيل الميزات والعملاء.</div>';
        }
        // ملخص
        $g = $o['global'];
        $h .= '<div class="p-card" style="padding:16px"><div style="font-size:15px;color:#6b7280">إجمالي الصرف في ' . self::e($o['month']) . '</div>'
            . '<div style="font-size:30px;font-weight:700">' . $usd($o['total']) . ' <span style="font-size:14px;font-weight:400;color:#6b7280">من ميزانية ' . $usd($g['budget'], 0) . ' (' . self::e($g['pct'] ?? 0) . '%)</span></div>'
            . '<div style="margin-top:6px">' . self::e($o['trend_line']) . '</div>'
            . '<div style="margin-top:6px;color:#6b7280">متوقع آخر الشهر: <b>' . $usd($o['projected']) . '</b> · عملاء بيدفعوا: ' . (int) $o['paying_customers']
            . ($o['cost_per_paying'] !== null ? ' · تكلفة كل عميل بيدفع: <b>' . $usd($o['cost_per_paying'], 3) . '</b>' : ' · (مفيش عملاء بيدفعوا لحساب التكلفة لكل عميل)') . '</div>'
            . '<div style="margin-top:10px"><button class="p-btn outline sm" data-pause="global" data-paused="' . ($g['paused'] ? '0' : '1') . '">' . ($g['paused'] ? '▶ استئناف كل الخدمات المدفوعة' : '⛔ إيقاف كل الخدمات المدفوعة فورًا') . '</button></div></div>';
        // المزودين + الميزانيات
        $h .= '<div class="p-card" style="padding:16px;overflow:auto"><h3 style="margin:0 0 8px">الصرف والميزانية لكل مزوّد</h3><table style="width:100%;border-collapse:collapse"><thead><tr style="text-align:right"><th>المزوّد</th><th>الصرف</th><th>النداءات</th><th>الميزانية الشهرية ($)</th><th>%</th><th>الحالة</th><th></th></tr></thead><tbody>';
        foreach ($o['providers'] as $p) {
            $state = $p['paused'] ? '<b style="color:#dc2626">⛔ موقوف يدويًا</b>' : ($p['stopped'] ? '<b style="color:#dc2626">⛔ وقف تلقائي (الميزانية خلصت)</b>' : '<span style="color:#16a34a">شغال</span>');
            $h .= '<tr style="border-top:1px solid rgba(128,128,128,.25)"><td>' . self::e($p['label']) . '</td><td>' . $usd($p['spend'], 3) . '</td><td>' . (int) $p['calls'] . '</td>'
                . '<td>' . ($p['budget'] !== null ? '<input type="number" min="1" step="1" style="width:90px" data-budget="' . self::e($p['provider']) . '" value="' . self::e($p['budget']) . '" dir="ltr">' : '—') . '</td>'
                . '<td>' . ($p['pct'] !== null ? self::e($p['pct']) . '%' : '—') . '</td><td>' . $state . '</td>'
                . '<td><button class="p-btn outline xs" data-pause="' . self::e($p['provider']) . '" data-paused="' . ($p['paused'] ? '0' : '1') . '">' . ($p['paused'] ? 'استئناف' : 'إيقاف فوري') . '</button></td></tr>';
        }
        $h .= '</tbody></table><div style="margin-top:10px">ميزانية المنصة الكلية ($): <input type="number" min="1" step="1" style="width:100px" data-budget="global" value="' . self::e($g['budget']) . '" dir="ltr"> <button class="p-btn sm" id="cost-save-budgets">حفظ الميزانيات</button> <span id="cost-msg" style="margin-inline-start:8px"></span></div>'
            . '<div style="margin-top:6px;color:#6b7280;font-size:13px">لما الصرف + تكلفة النداء المتوقعة تعدّي ميزانية المزوّد بتقف طلباته لباقي الشهر (من غير ما تتحسب على رصيد أي عميل) وبيوصلك تنبيه عند 50% و80% و100%.</div></div>';
        // رسم يومي
        $h .= '<div class="p-card" style="padding:16px"><h3 style="margin:0 0 8px">الصرف اليومي</h3>' . $this->chart($o['daily']) . '</div>';
        // ميزات
        $h .= '<div class="p-card" style="padding:16px;overflow:auto"><h3 style="margin:0 0 8px">الصرف لكل ميزة</h3>' . $this->table(['المزوّد', 'الميزة', 'الصرف', 'النداءات'], array_map(fn ($f) => [self::e(CostGuard::label($f['provider'])), self::e($f['feature']), $usd($f['spend'], 3), (int) $f['calls']], $o['features']), 'لسه مفيش صرف متسجّل الشهر ده.') . '</div>';
        // عملاء
        $h .= '<div class="p-card" style="padding:16px;overflow:auto"><h3 style="margin:0 0 8px">أعلى 10 عملاء تكلفة</h3>' . $this->table(['العميل', 'التكلفة', 'النداءات'], array_map(fn ($t) => [self::e($t['email'] !== '' ? $t['email'] : ('#' . $t['tenant_id'])), $usd($t['spend'], 3), (int) $t['calls']], $o['top_tenants']), 'مفيش صرف منسوب لعملاء بعد.') . '</div>';
        // قيمة تسويق المنصة
        $h .= $this->valueHtml($v);
        // سجل الإيقاف
        $kinds = ['auto_stop' => '⛔ إيقاف تلقائي', 'manual_pause' => '⏸ إيقاف يدوي', 'manual_resume' => '▶ استئناف', 'alert' => '🔔 تنبيه'];
        $h .= '<div class="p-card" style="padding:16px;overflow:auto"><h3 style="margin:0 0 8px">سجل الإيقاف والتنبيهات</h3>' . $this->table(['الوقت (UTC)', 'المزوّد', 'الحدث', 'التفاصيل'], array_map(fn ($ev) => [self::e($ev['created_at']), self::e(CostGuard::label((string) $ev['provider'])), self::e($kinds[$ev['kind']] ?? $ev['kind']), self::e($ev['detail'])], $o['events']), 'مفيش أحداث لسه.') . '</div>';
        return $h . '</div>';
    }

    private function valueHtml(array $v): string
    {
        $m = fn ($x) => $x === null ? '<span style="color:#6b7280">غير معروف</span>' : self::usd($x, 3);
        $c = $v['counts'];
        $h = '<div class="p-card" style="padding:16px;overflow:auto"><h3 style="margin:0 0 4px">فحص القيمة: تسويق المنصة</h3><div style="color:#6b7280;margin-bottom:8px">عملاء محتملين ' . (int) ($c['leads'] ?? 0) . ' · رسايل اتبعتت ' . (int) ($c['sent'] ?? 0) . ' · فتح تقارير ' . (int) ($c['report_views'] ?? 0) . ' · ردود ' . (int) ($c['replies'] ?? 0) . ' · تسجيلات ' . ($c['signups'] === null ? 'غير معروف' : (int) $c['signups']) . '</div>';
        $rows = [];
        foreach (array_merge([['label' => 'الإجمالي', 'cost' => $v['total_cost']] + $v['total']], $v['groups']) as $g) {
            $rows[] = [self::e($g['label']), self::usd($g['cost'], 3), $m($g['per_lead']), $m($g['per_message']), $m($g['per_reply']), $m($g['per_signup'])];
        }
        $h .= $this->table(['الميزة', 'تكلفة الشهر', 'لكل عميل محتمل', 'لكل رسالة', 'لكل رد', 'لكل تسجيل'], $rows, '');
        if (!$v['conversion_known']) {
            $h .= '<div style="margin-top:8px;color:#d97706">لسه مفيش تسجيل منسوب للتسويق الشهر ده، فالتحويل لعميل غير معروف: التكلفة هنا ماينفعش تتقارن بإيراد.</div>';
        }
        return $h . '</div>';
    }

    /** @param string[] $head @param array<int,array<int,string|int>> $rows (الخلايا متهرّبة بالفعل) */
    private function table(array $head, array $rows, string $empty): string
    {
        if (!$rows) {
            return '<div style="color:#6b7280">' . self::e($empty) . '</div>';
        }
        $h = '<table style="width:100%;border-collapse:collapse"><thead><tr style="text-align:right">';
        foreach ($head as $c) {
            $h .= '<th>' . self::e($c) . '</th>';
        }
        $h .= '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $h .= '<tr style="border-top:1px solid rgba(128,128,128,.25)">';
            foreach ($r as $cell) {
                $h .= '<td>' . $cell . '</td>';
            }
            $h .= '</tr>';
        }
        return $h . '</tbody></table>';
    }

    private function chart(array $daily): string
    {
        if (!$daily) {
            return '<div style="color:#6b7280">لسه مفيش صرف يومي متسجّل.</div>';
        }
        $max = max($daily) ?: 1;
        $n = count($daily);
        $w = 700;
        $hh = 140;
        $bw = max(4, (int) floor($w / max(1, $n)) - 4);
        $svg = '<svg viewBox="0 0 ' . $w . ' ' . ($hh + 24) . '" style="width:100%;max-width:760px" role="img" aria-label="الصرف اليومي">';
        $i = 0;
        foreach ($daily as $d => $c) {
            $bh = (int) round(($c / $max) * $hh);
            $x = $i * ($bw + 4);
            $svg .= '<rect x="' . $x . '" y="' . ($hh - $bh) . '" width="' . $bw . '" height="' . max(1, $bh) . '" fill="#2563eb"><title>' . self::e($d . ': $' . number_format($c, 3)) . '</title></rect>';
            if ($n <= 16 || $i % 5 === 0) {
                $svg .= '<text x="' . ($x + $bw / 2) . '" y="' . ($hh + 14) . '" font-size="10" text-anchor="middle" fill="currentColor">' . self::e(substr((string) $d, 8, 2)) . '</text>';
            }
            $i++;
        }
        return $svg . '</svg><div style="color:#6b7280;font-size:13px">أعلى يوم: ' . self::usd($max, 3) . '</div>';
    }

    private function script(): string
    {
        return <<<'JS'
(function(){
  var root=document.getElementById('cost-root'); if(!root) return;
  var csrf=root.getAttribute('data-csrf')||'';
  var msg=document.getElementById('cost-msg');
  function post(url,body){
    body.csrf_token=csrf;
    return fetch(url,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf,'Accept':'application/json'},body:JSON.stringify(body)}).then(function(r){return r.json();});
  }
  root.addEventListener('click',function(ev){
    var b=ev.target.closest('[data-pause]');
    if(b){
      var p=b.getAttribute('data-pause'), pause=b.getAttribute('data-paused')==='1';
      if(pause && !window.confirm('تأكيد: إيقاف '+(p==='global'?'كل الخدمات المدفوعة':p)+' فورًا؟')) return;
      b.disabled=true;
      post('/api/admin/platform-cost/pause',{provider:p,paused:pause}).then(function(j){ if(j&&j.success){location.reload();} else {b.disabled=false; alert((j&&j.message)||'فشل');} }).catch(function(){b.disabled=false;alert('فشل الاتصال');});
      return;
    }
    if(ev.target.id==='cost-save-budgets'){
      var budgets={}; root.querySelectorAll('[data-budget]').forEach(function(i){budgets[i.getAttribute('data-budget')]=parseFloat(i.value);});
      post('/api/admin/platform-cost/budgets',{budgets:budgets}).then(function(j){ if(msg){msg.textContent=(j&&j.message)||(j&&j.success?'اتحفظ':'فشل'); } if(j&&j.success){setTimeout(function(){location.reload();},600);} }).catch(function(){ if(msg){msg.textContent='فشل الاتصال';} });
    }
  });
})();
JS;
    }
}
