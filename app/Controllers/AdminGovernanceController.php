<?php

/**
 * Tourfecto - حوكمة الأدمن
 *
 *  GET  /admin/activity-log                          صفحة سجل نشاط الأدمن (audit.view)
 *  GET  /admin/role-review                           صفحة مراجعة أدوار الأدمن (team.view)
 *  GET  /api/admin/governance/activity               البحث والفلترة (audit.view)
 *  GET  /api/admin/governance/activity/export        تصدير CSV (audit.view)
 *  GET  /api/admin/governance/roles                  كل الأدمنز (team.view)
 *  POST /api/admin/governance/roles/{id}/demote      تنزيل لمدير: Super Admin + إعادة كتابة الباسورد + CSRF (team.manage)
 *
 * الصلاحيات في AdminAccess::requiredFor، والتنزيل بيتحقق تاني جوه AdminRoleReview::demote (الدور من القاعدة).
 */
class AdminGovernanceController extends Controller
{
    // ------------------------------------------------------------------ الصفحات

    /** GET /admin/activity-log */
    public function activityPage(array $params = []): array
    {
        header('Content-Type: text/html; charset=utf-8');
        echo $this->shell('سجل نشاط الأدمن', 'مين غيّر إيه ومتى ومن أنهي IP، مع القيمة قبل وبعد (من غير أي أسرار)', $this->activityBody());
        exit;
    }

    /** GET /admin/role-review */
    public function rolesPage(array $params = []): array
    {
        header('Content-Type: text/html; charset=utf-8');
        echo $this->shell('مراجعة أدوار الأدمن', 'كل حساب أدمن / Super Admin: أنشأه مين، آخر دخول، التحقق بخطوتين، وتنزيل بضغطة', $this->rolesBody());
        exit;
    }

    // ------------------------------------------------------------------ API

    /** GET /api/admin/governance/activity */
    public function activity(array $params = []): array
    {
        $r = AdminActivityLog::search($this->filters(), max(1, (int) $this->get('page', 1)), (int) $this->get('per', 30));
        foreach ($r['items'] as &$it) {
            foreach (['before_json' => 'before', 'after_json' => 'after', 'meta_json' => 'meta'] as $col => $key) {
                $it[$key] = $it[$col] !== null && $it[$col] !== '' ? (json_decode((string) $it[$col], true) ?? null) : null;
                unset($it[$col]);
            }
            unset($it['user_agent']);
        }
        unset($it);
        $r['actions'] = AdminActivityLog::LABELS;
        $r['actors'] = [];
        if (!$r['table_missing']) {
            $r['actors'] = Database::getInstance()->query(
                'SELECT actor_id AS id, MAX(actor_email) AS email FROM admin_activity_log WHERE actor_id IS NOT NULL GROUP BY actor_id ORDER BY email LIMIT 100'
            ) ?: [];
        }
        return $this->success($r);
    }

    /** GET /api/admin/governance/activity/export - CSV (حد أقصى 5000 صف) */
    public function activityExport(array $params = []): void
    {
        if (!AdminAccess::can($this->user ?? [], 'audit.view')) {
            http_response_code(403);
            echo 'forbidden';
            exit;
        }
        $rows = AdminActivityLog::exportRows($this->filters());
        AdminActivityLog::record($this->user ?? null, 'activity.exported', 'admin_activity_log', null, [], [], ['rows' => count($rows)]);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="admin-activity-' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['#', 'التاريخ (UTC)', 'المنفّذ', 'الدور', 'الإجراء', 'النوع', 'المعرّف', 'الهدف', 'قبل', 'بعد', 'تفاصيل', 'IP']);
        foreach ($rows as $r) {
            fputcsv($out, array_map([AdminActivityLog::class, 'csvCell'], [
                $r['id'], $r['created_at'], $r['actor_email'], $r['actor_role'], $r['action'], $r['target_type'], $r['target_id'],
                $r['target_label'], $r['before_json'], $r['after_json'], $r['meta_json'], $r['ip_address'],
            ]));
        }
        fclose($out);
        exit;
    }

    /** GET /api/admin/governance/roles */
    public function roles(array $params = []): array
    {
        $list = AdminRoleReview::admins();
        return $this->success([
            'admins' => $list,
            'without_2fa' => count(array_filter($list, fn ($a) => !$a['two_factor'])),
            'can_demote' => ($this->user['role'] ?? '') === 'super_admin',
            'me' => (int) ($this->user['id'] ?? 0),
            'log_available' => AdminActivityLog::tableExists(),
            'policy' => AdminTwoFactorPolicy::snapshot(),
        ]);
    }

    /** POST /api/admin/governance/2fa-policy {mode, grace_days} - Super Admin فقط */
    public function setPolicy(array $params = []): array
    {
        if ($deny = $this->verifyCsrf()) {
            return $deny;
        }
        $g = $this->get('grace_days');
        $r = AdminTwoFactorPolicy::setPolicy($this->user ?? [], (string) $this->get('mode', ''), ($g === null || $g === '') ? null : (int) $g);
        if (empty($r['ok'])) {
            return $this->error($r['error'] ?? 'تعذر الحفظ', (int) ($r['code'] ?? 400));
        }
        return $this->success(AdminTwoFactorPolicy::snapshot(), 'اتحفظت سياسة 2FA');
    }

    /** POST /api/admin/governance/roles/{id}/reset-2fa {password} */
    public function reset2fa(array $params = []): array
    {
        if ($deny = $this->verifyCsrf()) {
            return $deny;
        }
        $r = AdminTwoFactorPolicy::resetFor($this->user ?? [], (int) ($params['id'] ?? 0), (string) $this->get('password', ''));
        if (empty($r['ok'])) {
            return $this->error($r['error'] ?? 'تعذر إعادة الضبط', (int) ($r['code'] ?? 400));
        }
        return $this->success(['alerted' => !empty($r['alerted'])], 'اتلغى 2FA للحساب ده وهيحتاج يفعّله من جديد');
    }

    /** POST /api/admin/governance/roles/{id}/demote {password} */
    public function demote(array $params = []): array
    {
        if ($deny = $this->verifyCsrf()) {
            return $deny;
        }
        $id = (int) ($params['id'] ?? 0);
        $r = AdminRoleReview::demote($this->user ?? [], $id, (string) $this->get('password', ''));
        if (empty($r['ok'])) {
            return $this->error($r['error'] ?? 'تعذر التنزيل', (int) ($r['code'] ?? 400));
        }
        AdminRoleReview::scanQuietly(); // نحدّث لقطة الأدمنز (التنزيل مابيبعتش تنبيه)
        return $this->success(['id' => $id, 'role' => 'manager'], 'اتنزّل لمدير واتقفلت جلساته');
    }

    private function filters(): array
    {
        $f = [];
        foreach (['q', 'action', 'actor', 'target_type', 'from', 'to'] as $k) {
            $v = $this->get($k);
            if ($v === null && isset($_GET[$k])) {
                $v = $_GET[$k];
            }
            if ($v !== null && !is_array($v)) {
                $f[$k] = (string) $v;
            }
        }
        return $f;
    }

    // ------------------------------------------------------------------ HTML

    private function shell(string $title, string $sub, string $body): string
    {
        $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $s = htmlspecialchars($sub, ENT_QUOTES, 'UTF-8');
        $csrf = htmlspecialchars(class_exists('Csrf') ? Csrf::token() : '', ENT_QUOTES, 'UTF-8');
        return '<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="csrf-token" content="' . $csrf . '"><meta name="robots" content="noindex,nofollow"><title>' . $t . ' | Tourfecto</title>'
            . '<style>:root{--bg:#F4F5F8;--card:#fff;--ink:#0F1B2D;--mut:#5D687C;--line:#E3E6EC;--pri:#1F4FFF;--bad:#C62828;--ok:#1B8A4B;--warn:#B26A00}'
            . '@media(prefers-color-scheme:dark){:root{--bg:#0b1020;--card:#141b2e;--ink:#e8ecf3;--mut:#9aa4b8;--line:#263050;--pri:#6b8bff;--bad:#ff7a7a;--ok:#5fd08c;--warn:#f0b35a}}'
            . 'body{margin:0;background:var(--bg);color:var(--ink);font-family:Readex Pro,Segoe UI,Tahoma,sans-serif}.w{max-width:1200px;margin:0 auto;padding:20px 16px 60px}'
            . 'h1{font-size:22px;margin:6px 0}.sub{color:var(--mut);margin:0 0 18px;line-height:1.7}.nav a{color:var(--pri);text-decoration:none;margin-inline-end:14px;font-size:14px}'
            . '.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:14px;overflow-x:auto}table{border-collapse:collapse;width:100%;font-size:13.5px}'
            . 'th,td{padding:9px 10px;text-align:start;border-bottom:1px solid var(--line);vertical-align:top}th{color:var(--mut);font-weight:500;white-space:nowrap}'
            . 'input,select,button{font:inherit;padding:8px 10px;border:1px solid var(--line);border-radius:8px;background:var(--card);color:var(--ink)}'
            . 'button{cursor:pointer}button.p{background:var(--pri);color:#fff;border-color:var(--pri)}button.d{color:var(--bad);border-color:var(--bad)}button:disabled{opacity:.5;cursor:not-allowed}'
            . '.bar{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px}.pill{display:inline-block;padding:2px 9px;border-radius:99px;font-size:12px;border:1px solid var(--line)}'
            . '.ok{color:var(--ok)}.bad{color:var(--bad)}.warn{color:var(--warn)}.mono{font-family:ui-monospace,Consolas,monospace;font-size:12px;direction:ltr;unicode-bidi:plaintext}'
            . 'pre{margin:0;white-space:pre-wrap;word-break:break-word;font-size:12px;max-width:340px}.msg{padding:10px 12px;border-radius:8px;margin-bottom:12px;background:var(--card);border:1px solid var(--line)}'
            . '@media(max-width:640px){th,td{padding:7px 6px}}</style></head><body><div class="w">'
            . '<div class="nav"><a href="/admin">← لوحة الأدمن</a><a href="/admin/activity-log">سجل النشاط</a><a href="/admin/role-review">مراجعة الأدوار</a><a href="/admin/health">صحة المنصة</a></div>'
            . '<h1>' . $t . '</h1><p class="sub">' . $s . '</p>' . $body . '</div></body></html>';
    }

    private function activityBody(): string
    {
        return <<<'HTML'
<div id="msg"></div>
<div class="bar">
  <input id="q" placeholder="بحث: إيميل / إجراء / رقم / IP" size="26">
  <select id="action"><option value="">كل الإجراءات</option></select>
  <select id="actor"><option value="">كل المنفّذين</option></select>
  <label>من <input type="date" id="from"></label><label>إلى <input type="date" id="to"></label>
  <button class="p" id="go">بحث</button><button id="csv">تصدير CSV</button>
</div>
<div class="card"><table><thead><tr><th>الوقت (محلي)</th><th>المنفّذ</th><th>الإجراء</th><th>الهدف</th><th>قبل</th><th>بعد</th><th>تفاصيل</th><th>IP</th></tr></thead><tbody id="rows"></tbody></table></div>
<div class="bar" style="margin-top:12px"><button id="prev">السابق</button><span id="pg" class="sub" style="margin:0;align-self:center"></span><button id="next">التالي</button></div>
<script>
(function(){
  var page=1,per=30,total=0,filled=false;
  function $(i){return document.getElementById(i)}
  function td(t,cls){var c=document.createElement('td');if(cls)c.className=cls;if(t instanceof Node)c.appendChild(t);else c.textContent=t==null?'—':String(t);return c}
  function js(o){if(!o)return td('—');var p=document.createElement('pre');p.textContent=JSON.stringify(o,null,1);return td(p)}
  function utc(s){if(!s)return '—';var d=new Date(String(s).replace(' ','T')+'Z');return isNaN(d)?s:d.toLocaleString('ar-EG')}
  function qs(){var p=new URLSearchParams();['q','action','actor','from','to'].forEach(function(k){var v=$(k).value;if(v)p.set(k,v)});return p}
  function load(){
    var p=qs();p.set('page',page);p.set('per',per);
    fetch('/api/admin/governance/activity?'+p,{credentials:'same-origin',headers:{Accept:'application/json'}}).then(function(r){return r.json()}).then(function(r){
      if(!r.success){$('msg').innerHTML='';var m=document.createElement('div');m.className='msg bad';m.textContent=r.error||'تعذر التحميل';$('msg').appendChild(m);return}
      var d=r.data;total=d.total;
      if(d.table_missing){$('msg').innerHTML='<div class="msg warn">جدول السجل لسه ماتعملش على السيرفر: طبّق ملف 2026_11_09_000010_admin_activity_log.sql (أو زرار تحديثات قاعدة البيانات في صحة المنصة).</div>'}
      if(!filled){filled=true;Object.keys(d.actions).forEach(function(k){var o=document.createElement('option');o.value=k;o.textContent=d.actions[k];$('action').appendChild(o)});d.actors.forEach(function(a){var o=document.createElement('option');o.value=a.id;o.textContent=a.email||('#'+a.id);$('actor').appendChild(o)})}
      var tb=$('rows');tb.innerHTML='';
      d.items.forEach(function(it){var tr=document.createElement('tr');
        tr.appendChild(td(utc(it.created_at)));tr.appendChild(td((it.actor_email||'النظام')+(it.actor_role?' ('+it.actor_role+')':'')));
        tr.appendChild(td(it.label));tr.appendChild(td((it.target_label||'')+(it.target_id?' #'+it.target_id:'')||'—'));
        tr.appendChild(js(it.before));tr.appendChild(js(it.after));tr.appendChild(js(it.meta));tr.appendChild(td(it.ip_address,'mono'));tb.appendChild(tr)});
      if(!d.items.length){var tr=document.createElement('tr');var c=td('مفيش نتائج');c.colSpan=8;tr.appendChild(c);tb.appendChild(tr)}
      var pages=Math.max(1,Math.ceil(total/per));$('pg').textContent='صفحة '+page+' من '+pages+' · '+total+' سجل';$('prev').disabled=page<=1;$('next').disabled=page>=pages;
    });
  }
  $('go').onclick=function(){page=1;load()};$('prev').onclick=function(){page--;load()};$('next').onclick=function(){page++;load()};
  $('csv').onclick=function(){location.href='/api/admin/governance/activity/export?'+qs()};
  $('q').addEventListener('keydown',function(e){if(e.key==='Enter'){page=1;load()}});
  load();
})();
</script>
HTML;
    }

    private function rolesBody(): string
    {
        return <<<'HTML'
<div id="msg"></div>
<div class="card" id="pol" style="margin-bottom:14px"><b>سياسة التحقق بخطوتين للأدمن</b>
  <p class="sub" id="polsum" style="margin:6px 0 10px"></p>
  <div class="bar" id="polform" style="display:none"><select id="pmode"><option value="off">off — مقفول (زي دلوقتي)</option><option value="warn">warn — بانر تحذير</option><option value="enforce">enforce — إلزام</option></select>
  <label>فترة السماح (أيام) <input type="number" id="pgrace" min="0" max="90" style="width:80px"></label><button class="p" id="psave">حفظ السياسة</button></div></div>
<div class="card"><table><thead><tr><th>الحساب</th><th>الدور</th><th>اتعمل في</th><th>أنشأه / رقّاه</th><th>آخر دخول</th><th>2FA</th><th></th></tr></thead><tbody id="rows"></tbody></table></div>
<p class="sub" style="margin-top:12px">التنزيل لـ «مدير» (manager) بيشيل كل صلاحيات الأدمن ويقفل جلساته. متاح للـ Super Admin بس، بعد إعادة كتابة باسورد حسابك، ومينفعش لآخر Super Admin ولا للمالك الأساسي. كل محاولة بتتسجّل في سجل النشاط.</p>
<script>
(function(){
  var csrf=(document.querySelector('meta[name=csrf-token]')||{}).content||'';
  function $(i){return document.getElementById(i)}
  function td(t,cls){var c=document.createElement('td');if(cls)c.className=cls;if(t instanceof Node)c.appendChild(t);else c.textContent=t==null||t===''?'—':String(t);return c}
  function utc(s){if(!s)return 'ما دخلش';var d=new Date(String(s).replace(' ','T')+'Z');return isNaN(d)?s:d.toLocaleString('ar-EG')}
  function say(t,cls){$('msg').innerHTML='';var m=document.createElement('div');m.className='msg '+(cls||'');m.textContent=t;$('msg').appendChild(m)}
  function renderPolicy(d){
    var p=d.policy;if(!p)return;
    var names={off:'مقفولة (off)',warn:'تحذير فقط (warn)',enforce:'إلزامية (enforce)'};
    var t='الوضع الحالي: '+names[p.mode]+' · فترة السماح '+p.grace_days+' يوم';
    if(p.mode==='enforce'&&p.enforce_since)t+=' · بدأت '+p.enforce_since+(p.in_grace?' · لسه في فترة السماح لحد '+p.grace_ends:' · انتهت');
    t+=' · Super Admin مفعّل عليهم 2FA: '+p.super_admins_with_2fa+(p.can_enforce?'':' (لازم واحد على الأقل قبل الإلزام)');
    $('polsum').textContent=t;
    if(d.can_demote){$('polform').style.display='flex';$('pmode').value=p.mode;$('pgrace').value=p.grace_days}
  }
  $('psave').onclick=function(){
    fetch('/api/admin/governance/2fa-policy',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf,Accept:'application/json'},body:JSON.stringify({mode:$('pmode').value,grace_days:$('pgrace').value,csrf_token:csrf})})
      .then(function(r){return r.json()}).then(function(r){say(r.success?(r.message||'تم'):(r.error||'فشل'),r.success?'ok':'bad');load()}).catch(function(){say('تعذر الاتصال','bad')});
  };
  function load(){
    fetch('/api/admin/governance/roles',{credentials:'same-origin',headers:{Accept:'application/json'}}).then(function(r){return r.json()}).then(function(r){
      if(!r.success){say(r.error||'تعذر التحميل','bad');return}
      var d=r.data,tb=$('rows');tb.innerHTML='';renderPolicy(d);
      if(d.without_2fa)say(d.without_2fa+' أدمن من غير تحقق بخطوتين — فعّل 2FA أو نزّلهم.','warn');
      d.admins.forEach(function(a){
        var tr=document.createElement('tr');
        tr.appendChild(td(a.email+(a.name?' — '+a.name:'')+(a.is_primary_owner?' ★ المالك الأساسي':'')));
        tr.appendChild(td(a.role+(a.staff_role&&a.staff_role!=='admin'&&a.staff_role!=='owner'?' / '+a.staff_role:'')));
        tr.appendChild(td(utc(a.created_at)));tr.appendChild(td(a.created_by||'غير معروف'));tr.appendChild(td(utc(a.last_login)));
        var f=document.createElement('span');f.className=a.two_factor?'ok':'bad';f.textContent=a.two_factor?'مفعّل':'غير مفعّل';tr.appendChild(td(f));
        var act=document.createElement('td');
        if(d.can_demote&&!a.is_primary_owner&&a.id!==d.me){var b=document.createElement('button');b.className='d';b.textContent='نزّل لمدير';b.onclick=function(){demote(a,b)};act.appendChild(b)}
        if(d.can_demote&&a.two_factor&&a.id!==d.me){var rb=document.createElement('button');rb.textContent='صفّر 2FA';rb.style.marginInlineStart='6px';rb.onclick=function(){demote(a,rb,true)};act.appendChild(rb)}
        tr.appendChild(act);tb.appendChild(tr)});
    });
  }
  function demote(a,btn,reset){
    var bg=document.createElement('div');bg.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.5);display:grid;place-items:center;z-index:9';
    var box=document.createElement('div');box.className='card';box.style.cssText='max-width:380px;width:92%';
    var h=document.createElement('p');h.textContent=reset?('هتلغي 2FA لحساب '+a.email+' وهيتبعت تنبيه للمالك. اكتب باسورد حسابك أنت للتأكيد:'):('هتنزّل '+a.email+' لمدير وتقفل جلساته. اكتب باسورد حسابك أنت للتأكيد:');box.appendChild(h);
    var pw=document.createElement('input');pw.type='password';pw.autocomplete='current-password';pw.style.cssText='width:100%;box-sizing:border-box;margin-bottom:10px';box.appendChild(pw);
    var row=document.createElement('div');row.className='bar';var ok=document.createElement('button');ok.className='d';ok.textContent='نزّل';var no=document.createElement('button');no.textContent='إلغاء';row.appendChild(ok);row.appendChild(no);box.appendChild(row);bg.appendChild(box);document.body.appendChild(bg);pw.focus();
    no.onclick=function(){bg.remove()};
    ok.onclick=function(){
      if(!pw.value)return;ok.disabled=true;
      fetch('/api/admin/governance/roles/'+a.id+(reset?'/reset-2fa':'/demote'),{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf,Accept:'application/json'},body:JSON.stringify({password:pw.value,csrf_token:csrf})})
        .then(function(r){return r.json()}).then(function(r){bg.remove();say(r.success?(r.message||'تم'):(r.error||'فشل'),r.success?'ok':'bad');load()})
        .catch(function(){bg.remove();say('تعذر الاتصال','bad')});
    };
  }
  load();
})();
</script>
HTML;
    }
}
