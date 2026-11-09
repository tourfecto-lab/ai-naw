<?php

/**
 * Tourfecto - CRM Extras: استيراد CSV بخطوات، «مهام النهاردة»، عروض الأسعار (رابط عام موقّع)، تايم لاين موحّد.
 * كل كتابة: تسجيل دخول + صلاحية + CSRF + عزل الحساب (tenant). الصفحة العامة /q/{token} بتتحقق بالتوقيع.
 */
class CrmExtrasController extends Controller
{
    private $permissionService;

    public function __construct()
    {
        parent::__construct();
        $this->permissionService = new CrmPermissionService();
    }

    private function uid(): int
    {
        return (int) ($this->user['id'] ?? 0);
    }

    private function tenantId(): int
    {
        return $this->permissionService->resolveTenantId($this->uid());
    }

    /** @return array|null رد خطأ لو مش مسموح */
    private function guardWrite(string $permission): ?array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        if ($csrf = $this->verifyCsrf()) {
            return $csrf;
        }
        if (!$this->permissionService->can($this->uid(), $permission)) {
            return $this->error('ليس لديك صلاحية كافية لتنفيذ هذا الإجراء (' . $permission . ')', 403);
        }
        return null;
    }

    private function fail(Throwable $e): array
    {
        $code = $e->getCode() >= 400 && $e->getCode() < 600 ? (int) $e->getCode() : 500;
        if ($e instanceof InvalidArgumentException) {
            $code = 422;
        }
        if ($code === 500) {
            if (class_exists('Logger')) {
                Logger::error('CrmExtras: ' . $e->getMessage());
            }
            return $this->error('حصل خطأ غير متوقع', 500);
        }
        return $this->error($e->getMessage(), $code);
    }

    // ---------------------------------------------------------------- استيراد CSV

    private function csvInput(): string
    {
        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
            if ((int) ($_FILES['file']['size'] ?? 0) > CrmCsvImportService::MAX_BYTES) {
                throw new InvalidArgumentException('الملف أكبر من الحد المسموح (2MB)');
            }
            return (string) file_get_contents($_FILES['file']['tmp_name']);
        }
        return (string) $this->get('csv_content', '');
    }

    private function mappingInput(): array
    {
        $m = $this->get('mapping', []);
        if (is_string($m)) {
            $m = json_decode($m, true);
        }
        return is_array($m) ? $m : [];
    }

    /** POST /api/crm/import/parse — يرجّع الأعمدة + مطابقة مقترحة + أول صفوف */
    public function importParse(array $params = []): array
    {
        if ($d = $this->guardWrite('create')) {
            return $d;
        }
        try {
            $p = (new CrmCsvImportService())->parse($this->csvInput());
            return $this->success([
                'headers' => $p['headers'],
                'suggested_mapping' => $p['suggested_mapping'],
                'total_rows' => count($p['rows']),
                'sample' => array_slice($p['rows'], 0, 5),
                'fields' => CrmCsvImportService::FIELDS,
            ]);
        } catch (Throwable $e) {
            return $this->fail($e);
        }
    }

    /** POST /api/crm/import/preview — يطبق المطابقة ويرجّع معاينة + مكرر + أخطاء لكل صف (بدون كتابة) */
    public function importPreview(array $params = []): array
    {
        if ($d = $this->guardWrite('create')) {
            return $d;
        }
        try {
            $svc = new CrmCsvImportService();
            $a = $svc->analyze($this->tenantId(), $svc->parse($this->csvInput()), $this->mappingInput());
            $problems = array_values(array_filter($a['rows'], fn ($r) => !$r['valid'] || $r['duplicate']));
            return $this->success([
                'total' => $a['total'], 'valid' => $a['valid'], 'invalid' => $a['invalid'], 'duplicates' => $a['duplicates'],
                'preview' => $a['preview'], 'problems' => array_slice($problems, 0, 200),
            ]);
        } catch (Throwable $e) {
            return $this->fail($e);
        }
    }

    /** POST /api/crm/import/errors — تقرير CSV بالصفوف الغلط/المكررة */
    public function importErrorReport(array $params = []): array
    {
        if ($d = $this->guardWrite('create')) {
            return $d;
        }
        try {
            $svc = new CrmCsvImportService();
            $a = $svc->analyze($this->tenantId(), $svc->parse($this->csvInput()), $this->mappingInput());
            return $this->success(['csv' => $svc->errorReportCsv($a)]);
        } catch (Throwable $e) {
            return $this->fail($e);
        }
    }

    /** POST /api/crm/import/commit — بيعيد التحليل على السيرفر (مش بيثق في صفوف العميل) ثم يستورد الصالح */
    public function importCommit(array $params = []): array
    {
        if ($d = $this->guardWrite('create')) {
            return $d;
        }
        try {
            $svc = new CrmCsvImportService();
            $tenant = $this->tenantId();
            $a = $svc->analyze($tenant, $svc->parse($this->csvInput()), $this->mappingInput());
            $skip = !in_array($this->get('skip_duplicates', true), [false, 0, '0', 'false'], true);
            $res = $svc->commit($tenant, $a, $skip);
            return $this->success($res, 'تم الاستيراد');
        } catch (Throwable $e) {
            return $this->fail($e);
        }
    }

    // ---------------------------------------------------------------- مهام النهاردة

    /** GET /api/crm/today */
    public function today(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        try {
            $mine = in_array($this->get('mine', ''), ['1', 1, true, 'true'], true) ? $this->uid() : null;
            return $this->success((new CrmTodayTasksService())->listForToday($this->tenantId(), $mine));
        } catch (Throwable $e) {
            return $this->fail($e);
        }
    }

    /** POST /api/crm/today/{id}/done */
    public function todayDone(array $params = []): array
    {
        if ($d = $this->guardWrite('edit')) {
            return $d;
        }
        try {
            return $this->success(['task' => (new CrmTodayTasksService())->complete($this->tenantId(), (int) ($params['id'] ?? 0))], 'تم');
        } catch (Throwable $e) {
            return $this->fail($e);
        }
    }

    /** POST /api/crm/today/{id}/snooze {until: 1h|3h|tomorrow|next_week|Y-m-d H:i} */
    public function todaySnooze(array $params = []): array
    {
        if ($d = $this->guardWrite('edit')) {
            return $d;
        }
        try {
            return $this->success(['task' => (new CrmTodayTasksService())->snooze($this->tenantId(), (int) ($params['id'] ?? 0), (string) $this->get('until', 'tomorrow'))], 'تم التأجيل');
        } catch (Throwable $e) {
            return $this->fail($e);
        }
    }

    // ---------------------------------------------------------------- عروض الأسعار + التايم لاين

    /** GET /api/crm/quotes?contact_id= */
    public function quotes(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        try {
            $cid = (int) $this->get('contact_id', 0);
            return $this->success(['quotes' => (new CrmQuoteService())->listForUser($this->tenantId(), $cid ?: null)]);
        } catch (Throwable $e) {
            return $this->fail($e);
        }
    }

    /** POST /api/crm/quotes {contact_id,title,items:[{description,qty,unit_price}],discount,currency,valid_until,notes,send_email} */
    public function createQuote(array $params = []): array
    {
        if ($d = $this->guardWrite('create')) {
            return $d;
        }
        try {
            $items = $this->get('items', []);
            if (is_string($items)) {
                $items = json_decode($items, true);
            }
            $data = $this->data;
            $data['items'] = $items;
            $svc = new CrmQuoteService();
            $q = $svc->create($this->tenantId(), $this->uid(), (int) $this->get('contact_id', 0), $data);
            $emailed = false;
            if (in_array($this->get('send_email', false), [true, 1, '1', 'true'], true)) {
                $emailed = $svc->emailToCustomer($this->tenantId(), (int) $q['id']);
            }
            return $this->success(['quote' => $q, 'emailed' => $emailed], 'تم إنشاء عرض السعر', 201);
        } catch (Throwable $e) {
            return $this->fail($e);
        }
    }

    /** GET /api/crm/contacts/{id}/timeline */
    public function timeline(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        try {
            return $this->success(['timeline' => (new CrmTimelineService())->forContact($this->tenantId(), (int) ($params['id'] ?? 0))]);
        } catch (Throwable $e) {
            return $this->fail($e);
        }
    }

    // ---------------------------------------------------------------- صفحة العميل العامة /q/{token}

    /** GET|POST /q/{token} */
    public function publicQuote(array $params = []): array
    {
        $token = (string) ($params['token'] ?? '');
        $svc = new CrmQuoteService();
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        $flash = null;

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if ($rl = $this->rateLimitGuard('ip', 'crm_quote_reply', 10, 600)) {
                http_response_code(429);
                echo 'محاولات كتير، حاول بعد شوية.';
                exit;
            }
            if (!class_exists('Csrf') || !Csrf::verify((string) ($_POST['csrf_token'] ?? ''))) {
                $flash = 'انتهت الجلسة، حدّث الصفحة وحاول تاني';
            } else {
                $ip = function_exists('get_client_ip') ? get_client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
                $r = $svc->respond(
                    $token,
                    (string) ($_POST['decision'] ?? ''),
                    (string) ($_POST['name'] ?? ''),
                    $ip,
                    (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
                    (string) ($_POST['note'] ?? '')
                );
                $flash = $r['ok'] ? 'تم تسجيل ردك، شكرًا لك' : ($r['error'] ?? 'تعذر تسجيل الرد');
            }
        }

        $q = $svc->publicView($token);
        if (!$q) {
            http_response_code(404);
            echo '<!doctype html><html lang="ar" dir="rtl"><meta charset="utf-8"><meta name="robots" content="noindex"><body style="font-family:Tahoma">الرابط غير صالح أو منتهي.</body></html>';
            exit;
        }
        echo CrmQuoteService::renderPublicPage($q, $flash, class_exists('Csrf') ? Csrf::token() : '');
        exit;
    }

    // ---------------------------------------------------------------- صفحات اللوحة

    private function tabs(string $active): string
    {
        $tabs = ['today' => ['مهام النهاردة', '/crm/today'], 'import' => ['استيراد جهات اتصال', '/crm/import'],
            'quotes' => ['عروض الأسعار', '/crm/quotes'], 'contacts' => ['جهات الاتصال', '/crm/contacts']];
        $h = '<div class="p-tabs" style="margin-bottom:18px;">';
        foreach ($tabs as $k => [$label, $url]) {
            $h .= '<a href="' . $url . '" class="p-tab' . ($k === $active ? ' active' : '') . '" style="text-decoration:none;">' . $label . '</a>';
        }
        return $h . '</div>';
    }

    private function page(string $tab, string $title, string $sub, string $body, string $script): array
    {
        header('Content-Type: text/html; charset=utf-8');
        echo $this->renderPanelPage('crm', $title, $sub, $this->tabs($tab) . $body, $script);
        exit;
    }

    public function todayPage(array $params = []): array
    {
        $body = '<div id="todayRoot" class="p-card" style="padding:16px">جاري التحميل...</div>';
        $js = <<<'JS'
(function(){function J(o){return {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(o)};}
var P=window.Panel,esc=P.esc,root=document.getElementById('todayRoot');
function row(t){var who=t.contact_name?'<a href="/crm/contacts/'+Number(t.contact_id)+'">'+esc(t.contact_name)+'</a>':'';
return '<tr><td>'+esc(t.title)+'<div class="p-cell-muted">'+who+'</div></td><td>'+esc(String(t.due_date||'').slice(0,16))+'</td><td>'+esc(t.priority)+'</td><td style="white-space:nowrap">'
+'<button class="p-btn xs" data-done="'+t.id+'">تم</button> '
+'<button class="p-btn xs" data-snz="'+t.id+'" data-u="3h">+3 ساعات</button> '
+'<button class="p-btn xs" data-snz="'+t.id+'" data-u="tomorrow">بكرة</button> '
+'<button class="p-btn xs" data-snz="'+t.id+'" data-u="next_week">الأسبوع الجاي</button></td></tr>';}
function tbl(title,list,cls){if(!list.length)return '';return '<h3 class="'+cls+'">'+title+' ('+list.length+')</h3><table class="p-table"><thead><tr><th>المهمة</th><th>الموعد</th><th>الأولوية</th><th></th></tr></thead><tbody>'+list.map(row).join('')+'</tbody></table>';}
async function load(){var r=await P.fetchJSON('/api/crm/today');if(!r.success){root.textContent=r.error||'تعذر التحميل';return;}
var d=r.data;root.innerHTML=(d.counts.overdue+d.counts.today)?tbl('متأخرة',d.overdue,'text-danger')+tbl('النهاردة',d.today,''):'<p>مفيش مهام مستحقة. يوم هادي!</p>';}
root.addEventListener('click',async function(e){var b=e.target.closest('button');if(!b)return;var id=b.dataset.done||b.dataset.snz;if(!id)return;
var res=b.dataset.done?await P.fetchJSON('/api/crm/today/'+id+'/done',J({})):await P.fetchJSON('/api/crm/today/'+id+'/snooze',J({until:b.dataset.u}));
if(!res.success)P.toast(res.error||'فشل','error');load();});load();})();
JS;
        return $this->page('today', 'مهام النهاردة', 'المتأخر والمستحق اليوم', $body, $js);
    }

    public function importPage(array $params = []): array
    {
        $body = '<div class="p-card" style="padding:16px"><p>اختار ملف CSV (UTF-8 أو Excel محفوظ CSV، لحد 2MB و2000 صف). الأعمدة العربي بتتعرف تلقائيًا.</p>'
            . '<input type="file" id="impFile" accept=".csv,text/csv,.txt"><div id="impMap" style="margin-top:14px"></div><div id="impOut" style="margin-top:14px"></div></div>';
        $js = <<<'JS'
(function(){function J(o){return {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(o)};}
var P=window.Panel,esc=P.esc,csv='',mapping={},out=document.getElementById('impOut'),mapEl=document.getElementById('impMap');
var LAB={name:'الاسم',email:'الإيميل',phone:'التليفون',country:'الدولة',language:'اللغة',notes:'ملاحظات'};
function body(extra){return Object.assign({csv_content:csv,mapping:mapping},extra||{});}
document.getElementById('impFile').addEventListener('change',function(e){var f=e.target.files[0];if(!f)return;
if(f.size>2097152){out.textContent='الملف أكبر من 2MB';return;}var rd=new FileReader();rd.onload=async function(){csv=rd.result;
var r=await P.fetchJSON('/api/crm/import/parse',J({csv_content:csv}));if(!r.success){out.textContent=r.error||'ملف غير صالح';return;}
var d=r.data;mapping=d.suggested_mapping;var h='<h3>مطابقة الأعمدة ('+d.total_rows+' صف)</h3>';
d.fields.forEach(function(f){h+='<label style="display:inline-block;margin:4px 12px 4px 0">'+LAB[f]+' <select data-f="'+f+'"><option value="">— تجاهل —</option>'+d.headers.map(function(x,i){return '<option value="'+i+'"'+(mapping[f]==i?' selected':'')+'>'+esc(x)+'</option>';}).join('')+'</select></label>';});
mapEl.innerHTML=h+'<div><button class="p-btn" id="impPrev">معاينة</button></div>';
mapEl.querySelectorAll('select').forEach(function(s){s.onchange=function(){if(s.value==='')delete mapping[s.dataset.f];else mapping[s.dataset.f]=Number(s.value);};});
document.getElementById('impPrev').onclick=preview;};rd.readAsText(f,'UTF-8');});
async function preview(){var r=await P.fetchJSON('/api/crm/import/preview',J(body()));if(!r.success){out.textContent=r.error;return;}var d=r.data;
var h='<p>صالح: <b>'+d.valid+'</b> — غلط: <b>'+d.invalid+'</b> — مكرر: <b>'+d.duplicates+'</b> من '+d.total+'</p><table class="p-table"><thead><tr><th>#</th><th>الاسم</th><th>الإيميل</th><th>التليفون</th><th>الحالة</th></tr></thead><tbody>';
d.preview.forEach(function(x){h+='<tr><td>'+x.row_number+'</td><td>'+esc(x.data.name)+'</td><td>'+esc(x.data.email)+'</td><td>'+esc(x.data.phone)+'</td><td>'+(x.errors.length?esc(x.errors.join('، ')):(x.duplicate?'مكرر':'تمام'))+'</td></tr>';});
h+='</tbody></table><label><input type="checkbox" id="impSkip" checked> تخطي المكرر</label> <button class="p-btn" id="impGo">استيراد '+d.valid+'</button> <button class="p-btn xs" id="impErr">تقرير الأخطاء CSV</button>';
out.innerHTML=h;document.getElementById('impGo').onclick=commit;document.getElementById('impErr').onclick=report;}
async function commit(){var r=await P.fetchJSON('/api/crm/import/commit',J(body({skip_duplicates:document.getElementById('impSkip').checked})));
out.innerHTML=r.success?'<p>تم استيراد <b>'+r.data.imported+'</b>، مكرر متخطى '+r.data.skipped_duplicates+'، أخطاء '+r.data.errors.length+'</p>':esc(r.error);}
async function report(){var r=await P.fetchJSON('/api/crm/import/errors',J(body()));if(!r.success)return;var a=document.createElement('a');a.href=URL.createObjectURL(new Blob([r.data.csv],{type:'text/csv;charset=utf-8'}));a.download='import-errors.csv';a.click();}
})();
JS;
        return $this->page('import', 'استيراد جهات الاتصال', 'CSV مع معاينة وكشف التكرار', $body, $js);
    }

    public function quotesPage(array $params = []): array
    {
        $body = '<div id="qRoot" class="p-card" style="padding:16px">جاري التحميل...</div>';
        $js = <<<'JS'
(function(){var P=window.Panel,esc=P.esc,root=document.getElementById('qRoot');
var ST={sent:'مرسل',accepted:'موافقة',declined:'مرفوض',expired:'منتهي',draft:'مسودة'};
P.fetchJSON('/api/crm/quotes').then(function(r){if(!r.success){root.textContent=r.error||'تعذر التحميل';return;}var q=r.data.quotes;
root.innerHTML=q.length?'<table class="p-table"><thead><tr><th>الرقم</th><th>العميل</th><th>العنوان</th><th>الإجمالي</th><th>الحالة</th><th>الرابط</th></tr></thead><tbody>'+q.map(function(x){return '<tr><td>'+esc(x.quote_number)+'</td><td>'+esc(x.contact_name||'')+'</td><td>'+esc(x.title)+'</td><td>'+esc(x.total)+' '+esc(x.currency)+'</td><td>'+esc(ST[x.status]||x.status)+'</td><td><a href="'+esc(x.public_url)+'" target="_blank" rel="noopener">فتح</a></td></tr>';}).join('')+'</tbody></table>':'<p>لسه مفيش عروض. أنشئ عرض من ملف العميل (POST /api/crm/quotes).</p>';});})();
JS;
        return $this->page('quotes', 'عروض الأسعار', 'عروض بتتقبل أو بتترفض أونلاين', $body, $js);
    }
}
