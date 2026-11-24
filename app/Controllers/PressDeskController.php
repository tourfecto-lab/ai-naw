<?php

/**
 * مكتب الأخبار الصحفية:
 *  - صفحة المورّد (رابط سري، من غير تسجيل دخول): ينسخ كل خبر ويحمّل صورته ويعلّم "تم" ويحط رابط المنشور.
 *  - صفحة الأدمن (/admin/press): الرابط السري، التقدم، روابط المنشورات، والتحقق إن اللينك موجود وعليه rel=sponsored.
 * الحالة في system_settings (PressDesk) فمفيش migration. التحقق من الرابط بـ SafeHttp. الكتابة من المورّد: توكن + حد معدل.
 */
class PressDeskController extends Controller
{
    private function isAdmin(): bool
    {
        return in_array($this->user['role'] ?? '', ['admin', 'super_admin'], true);
    }

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function plainHeaders(): void
    {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
    }

    private static function articleText(array $a): string
    {
        return $a['title'] . "\n\n" . $a['lead'] . "\n\n" . implode("\n\n", (array) $a['body']) . "\n\n" . $a['note'] . "\n\n" . $a['url'];
    }

    private static function bodyText(array $a): string
    {
        return $a['lead'] . "\n\n" . implode("\n\n", (array) $a['body']) . "\n\n" . $a['note'];
    }

    // ================================================================ صفحة المورّد

    /** GET /press/{token} */
    public function show(array $params = []): array
    {
        self::plainHeaders();
        $token = (string) ($params['token'] ?? '');
        if (!PressDesk::validToken($token)) {
            http_response_code(404);
            echo '<!doctype html><meta charset="utf-8"><title>404</title><h1>Not found</h1>';
            exit;
        }
        $articles = PressDesk::articles();
        $states = PressDesk::states();
        $done = count(array_filter($states));
        $total = max(1, count($articles));
        $cards = '';
        foreach ($articles as $a) {
            $n = (int) $a['n'];
            $st = $states[$n] ?? null;
            $ar = $a['lang'] === 'ar';
            $body = '';
            foreach ((array) $a['body'] as $p) {
                $body .= '<p>' . self::e($p) . '</p>';
            }
            $img = '/assets/press/' . rawurlencode((string) $a['image']);
            $cards .= '<article class="card ' . ($st ? 'done' : '') . '" id="a' . $n . '" data-n="' . $n . '">'
                . '<div class="top"><span class="num">#' . sprintf('%02d', $n) . '</span><span class="lang">' . ($ar ? 'عربي' : 'English') . '</span>'
                . '<span class="badge" data-badge>' . ($st ? '✅ تم النشر' : '⏳ لسه') . '</span></div>'
                . '<div class="art" dir="' . ($ar ? 'rtl' : 'ltr') . '"><h2>' . self::e($a['title']) . '</h2><p class="lead">' . self::e($a['lead']) . '</p>' . $body
                . '<p class="note">' . self::e($a['note']) . '</p></div>'
                . '<div class="linkrow"><code>' . self::e($a['url']) . '</code></div>'
                . '<img class="pic" loading="lazy" src="' . self::e($img) . '" alt="' . self::e($a['alt']) . '">'
                . '<div class="btns"><button type="button" data-copy="full">📋 انسخ الخبر كامل (عنوان + نص + لينك)</button>'
                . '<button type="button" class="sec" data-copy="title">انسخ العنوان</button>'
                . '<button type="button" class="sec" data-copy="body">انسخ النص</button>'
                . '<button type="button" class="sec" data-copy="link">انسخ اللينك</button>'
                . '<a class="btn sec" href="' . self::e($img) . '" download="' . self::e($a['image']) . '">⬇️ حمّل الصورة</a></div>'
                . '<textarea hidden data-full>' . self::e(self::articleText($a)) . '</textarea>'
                . '<textarea hidden data-title>' . self::e($a['title']) . '</textarea>'
                . '<textarea hidden data-body>' . self::e(self::bodyText($a)) . '</textarea>'
                . '<textarea hidden data-link>' . self::e($a['url']) . '</textarea>'
                . '<div class="pub"><label>رابط الخبر بعد النشر / Published URL</label>'
                . '<div class="row"><input type="url" inputmode="url" dir="ltr" placeholder="https://..." value="' . self::e($st['url'] ?? '') . '" data-url>'
                . '<button type="button" class="ok" data-save>' . ($st ? 'تحديث الرابط' : '✔ تم النشر') . '</button>'
                . ($st ? '<button type="button" class="sec" data-clear>إلغاء التعليم</button>' : '<button type="button" class="sec" data-clear hidden>إلغاء التعليم</button>') . '</div>'
                . '<div class="msg" data-msg></div></div></article>';
        }
        $tok = self::e($token);
        echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow"><title>Tourfecto — الأخبار</title><style>' . self::css() . '</style></head><body><div class="wrap">'
            . '<header><img src="/assets/icons/icon-192.png" alt="" width="56" height="56"><div><h1>Tourfecto — 25 خبر للنشر</h1>'
            . '<p>لكل خبر: انسخ النص، حمّل الصورة، انشره، وبعدين حط رابط المنشور واضغط <b>تم النشر</b>. اللينك لازم يتنشر بـ <code>rel="sponsored"</code> وبدون أي تعديل على النص.</p>'
            . '<p dir="ltr" style="text-align:left">For each article: copy the text, download the image, publish it, then paste the published URL and press the green button. Keep the link as is with <code>rel="sponsored"</code>; do not edit the text.</p></div></header>'
            . '<div class="prog"><div class="bar"><i id="bar" style="width:' . round($done / $total * 100) . '%"></i></div><b id="count">' . $done . ' / ' . count($articles) . '</b></div>'
            . $cards . '</div><script>window.PRESS_TOKEN="' . $tok . '";' . self::js() . '</script></body></html>';
        exit;
    }

    /** POST /press/{token}/save  {n, url} (أو {n, clear:true}) */
    public function save(array $params = []): array
    {
        $token = (string) ($params['token'] ?? '');
        if (!PressDesk::validToken($token)) {
            return $this->error('غير موجود', 404);
        }
        try {
            $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0');
            if (!(new RateLimiter())->check('press:' . $ip, 'press_save', 60, 60)) {
                return $this->error('محاولات كتير، استنى دقيقة وجرّب تاني', 429);
            }
        } catch (Throwable $e) {
            // لو الحد مش متاح مانوقفش الشغل
        }
        $n = (int) $this->get('n', 0);
        if ((bool) $this->get('clear', false)) {
            PressDesk::clear($n);
            return $this->success(['done' => PressDesk::doneCount(), 'total' => PressDesk::COUNT]);
        }
        $r = PressDesk::save($n, (string) $this->get('url', ''));
        if (empty($r['ok'])) {
            return $this->error((string) ($r['error'] ?? 'تعذر الحفظ'), 422);
        }
        return $this->success(['done' => PressDesk::doneCount(), 'total' => PressDesk::COUNT], 'تم');
    }

    // ================================================================ صفحة الأدمن

    /** GET /admin/press */
    public function adminPage(array $params = []): array
    {
        if (!$this->isAdmin()) {
            http_response_code(403);
            echo 'Forbidden';
            exit;
        }
        $token = PressDesk::ensureToken();
        $base = rtrim(defined('APP_URL') && APP_URL ? (string) APP_URL : ((isset($_SERVER['HTTP_HOST']) ? 'https://' . $_SERVER['HTTP_HOST'] : 'https://tourfecto.pro')), '/');
        $vendorUrl = $base . '/press/' . $token;
        $states = PressDesk::states();
        $done = count(array_filter($states));
        $rows = '';
        foreach (PressDesk::articles() as $a) {
            $n = (int) $a['n'];
            $st = $states[$n] ?? null;
            $v = is_array($st['verified'] ?? null) ? $st['verified'] : null;
            $vtxt = '<span class="muted">—</span>';
            if ($v) {
                if (empty($v['reachable'])) {
                    $vtxt = '<span class="bad">❌ الرابط مش بيفتح (' . self::e($v['error'] ?? $v['http'] ?? '') . ')</span>';
                } else {
                    $vtxt = ($v['has_link'] ? '<span class="ok">✅ اللينك موجود</span>' : '<span class="bad">❌ اللينك مش في الصفحة</span>')
                        . ' · ' . ($v['has_link'] ? ($v['sponsored'] ? '<span class="ok">sponsored/nofollow ✅</span>' : '<span class="warn">من غير rel=sponsored ⚠️</span>') : '')
                        . ($v['noindex'] ? ' · <span class="bad">noindex ❌</span>' : ' · <span class="ok">قابل للفهرسة ✅</span>')
                        . '<div class="muted">' . self::e($v['checked_at'] ?? '') . '</div>';
                }
            }
            $rows .= '<tr data-n="' . $n . '"><td>' . sprintf('%02d', $n) . '</td><td>' . ($a['lang'] === 'ar' ? 'ع' : 'EN') . '</td>'
                . '<td>' . self::e($a['title']) . '</td>'
                . '<td>' . ($st ? '<span class="ok">✅ منشور</span><div class="muted">' . self::e($st['at']) . '</div>' : '<span class="muted">⏳ لسه</span>') . '</td>'
                . '<td dir="ltr" style="text-align:left">' . ($st ? '<a href="' . self::e($st['url']) . '" target="_blank" rel="noopener noreferrer nofollow">' . self::e(mb_strimwidth((string) $st['url'], 0, 60, '…')) . '</a>' : '') . '</td>'
                . '<td>' . $vtxt . '</td>'
                . '<td>' . ($st ? '<button class="btn" data-verify="' . $n . '">تحقق</button> ' : '') . ($st ? '<button class="btn ghost" data-clear="' . $n . '">إلغاء</button>' : '') . '</td></tr>';
        }
        $csrf = Csrf::token();
        $body = '<style>' . self::adminCss() . '</style><div class="pd"><section class="box"><h3>رابط المورّد (سري)</h3>'
            . '<p>ابعت الرابط ده للمورّد. بيفتح بدون تسجيل دخول، وفيه الـ 25 خبر بنسخ وصور.</p>'
            . '<div class="linkbox"><input id="pdLink" readonly dir="ltr" value="' . self::e($vendorUrl) . '"><button class="btn" id="pdCopy">انسخ</button>'
            . '<a class="btn ghost" target="_blank" rel="noopener" href="' . self::e($vendorUrl) . '">افتح</a>'
            . '<button class="btn bad" id="pdRegen">رابط جديد (يبطّل القديم)</button></div></section>'
            . '<section class="box"><h3>التقدم: <span id="pdDone">' . $done . '</span> / ' . PressDesk::COUNT . '</h3><div class="bar"><i style="width:' . round($done / PressDesk::COUNT * 100) . '%"></i></div>'
            . '<p class="muted">"تحقق" بيفتح الصفحة المنشورة ويشوف إن لينك الخبر موجود، عليه rel=sponsored أو nofollow، والصفحة مش noindex.</p>'
            . '<button class="btn" id="pdVerifyAll">تحقق من كل المنشور</button> <span id="pdMsg" class="muted"></span>'
            . '<div class="scroll"><table><thead><tr><th>#</th><th>اللغة</th><th>العنوان</th><th>الحالة</th><th>رابط المنشور</th><th>التحقق</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div></section></div>';
        $js = 'window.PD_CSRF=' . json_encode($csrf) . ';' . self::adminJs();
        echo $this->renderPanelPage('press', 'الأخبار الصحفية', 'رابط المورّد وتقدّم النشر والتحقق من المنشورات', $body, $js);
        exit;
    }

    /** POST /api/admin/press/verify {n} */
    public function adminVerify(array $params = []): array
    {
        if (!$this->isAdmin()) {
            return $this->error('Forbidden', 403);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        $n = (int) $this->get('n', 0);
        if (!PressDesk::article($n)) {
            return $this->error('رقم خبر غلط', 422);
        }
        $r = PressDesk::verify($n);
        if (isset($r['ok']) && $r['ok'] === false) {
            return $this->error((string) $r['error'], 422);
        }
        return $this->success(['result' => $r]);
    }

    /** POST /api/admin/press/clear {n} */
    public function adminClear(array $params = []): array
    {
        if (!$this->isAdmin()) {
            return $this->error('Forbidden', 403);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        PressDesk::clear((int) $this->get('n', 0));
        return $this->success([]);
    }

    /** POST /api/admin/press/token (رابط جديد) */
    public function adminToken(array $params = []): array
    {
        if (!$this->isAdmin()) {
            return $this->error('Forbidden', 403);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        PressDesk::regenerateToken();
        return $this->success([]);
    }

    // ================================================================ CSS/JS

    private static function css(): string
    {
        return 'body{margin:0;background:#f3f5f9;color:#14213d;font-family:Tahoma,Arial,sans-serif;line-height:1.7}.wrap{max-width:820px;margin:0 auto;padding:14px}'
            . 'header{display:flex;gap:14px;align-items:flex-start;background:#14365a;color:#fff;border-radius:14px;padding:16px 18px}header h1{margin:0 0 6px;font-size:22px}header p{margin:4px 0;font-size:14px;color:#dbe6f2}header code{background:#0a1a2e;color:#ddb255;padding:1px 6px;border-radius:5px}'
            . '.prog{position:sticky;top:0;z-index:5;background:#f3f5f9;padding:10px 0;display:flex;align-items:center;gap:12px}.bar{flex:1;background:#dfe5ee;border-radius:99px;height:12px;overflow:hidden}.bar i{display:block;height:100%;background:#16a34a;transition:width .3s}'
            . '.card{background:#fff;border-radius:14px;padding:16px 18px;margin:16px 0;box-shadow:0 2px 10px rgba(0,0,0,.07);border:2px solid transparent}.card.done{border-color:#16a34a}'
            . '.top{display:flex;gap:8px;align-items:center;margin-bottom:6px}.num{background:#14365a;color:#ddb255;border-radius:99px;padding:2px 12px;font-weight:bold}.lang{background:#eef2f7;border-radius:99px;padding:2px 10px;font-size:13px}.badge{margin-inline-start:auto;font-weight:bold}'
            . '.art h2{margin:6px 0;font-size:20px}.art .lead{font-weight:bold;color:#33415c}.art .note{color:#6b7280;font-size:13px}.linkrow code{display:block;direction:ltr;text-align:left;word-break:break-all;background:#eef2f7;border-radius:8px;padding:8px 10px;font-size:12px}'
            . '.pic{width:100%;border-radius:10px;margin:10px 0}.btns{display:flex;flex-wrap:wrap;gap:8px;margin:8px 0}button,.btn{font:inherit;cursor:pointer;border:0;border-radius:10px;padding:10px 14px;background:#0f766e;color:#fff;text-decoration:none;display:inline-block}'
            . 'button.sec,.btn.sec{background:#e7edf5;color:#14365a}button.ok{background:#16a34a}.pub label{display:block;font-weight:bold;margin-top:10px}.row{display:flex;gap:8px;flex-wrap:wrap;margin-top:6px}.row input{flex:1;min-width:220px;padding:10px;border:1px solid #c5cfdd;border-radius:10px;font:inherit}'
            . '.msg{min-height:20px;margin-top:6px;font-size:14px}.msg.err{color:#b91c1c}.msg.good{color:#15803d}';
    }

    private static function js(): string
    {
        return <<<'JS'
(function(){
var T=window.PRESS_TOKEN;
function copy(text,btn){
  var done=function(){var o=btn.textContent;btn.textContent='✅ اتنسخ';setTimeout(function(){btn.textContent=o},1400)};
  if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(text).then(done,function(){fallback()})}else{fallback()}
  function fallback(){var t=document.createElement('textarea');t.value=text;t.style.position='fixed';t.style.opacity='0';document.body.appendChild(t);t.select();try{document.execCommand('copy');done()}catch(e){alert('انسخ يدوي')}document.body.removeChild(t)}
}
function api(body){return fetch('/press/'+T+'/save',{method:'POST',headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},body:JSON.stringify(body)}).then(function(r){return r.json()})}
function refresh(d){if(!d)return;document.getElementById('count').textContent=d.done+' / '+d.total;document.getElementById('bar').style.width=Math.round(d.done/d.total*100)+'%'}
document.addEventListener('click',function(ev){
  var b=ev.target.closest('button');if(!b)return;var card=b.closest('.card');if(!card)return;var n=parseInt(card.dataset.n,10);
  var msg=card.querySelector('[data-msg]');
  if(b.dataset.copy){var src=card.querySelector('[data-'+b.dataset.copy+']');copy(src.value,b);return}
  if(b.hasAttribute('data-save')){
    var url=card.querySelector('[data-url]').value;b.disabled=true;msg.className='msg';msg.textContent='جاري الحفظ…';
    api({n:n,url:url}).then(function(r){b.disabled=false;
      if(r.success){card.classList.add('done');card.querySelector('[data-badge]').textContent='✅ تم النشر';b.textContent='تحديث الرابط';card.querySelector('[data-clear]').hidden=false;msg.className='msg good';msg.textContent='اتسجّل. شكرًا!';refresh(r.data)}
      else{msg.className='msg err';msg.textContent=r.error||'تعذر الحفظ'}
    }).catch(function(){b.disabled=false;msg.className='msg err';msg.textContent='مشكلة اتصال، جرّب تاني'});return}
  if(b.hasAttribute('data-clear')){
    if(!confirm('إلغاء تعليم الخبر ده؟'))return;
    api({n:n,clear:true}).then(function(r){if(r.success){card.classList.remove('done');card.querySelector('[data-badge]').textContent='⏳ لسه';card.querySelector('[data-url]').value='';card.querySelector('[data-save]').textContent='✔ تم النشر';b.hidden=true;msg.textContent='';refresh(r.data)}})}
});
})();
JS;
    }

    private static function adminCss(): string
    {
        return '.pd .box{background:var(--panel-bg,#fff);border:1px solid rgba(128,128,128,.25);border-radius:14px;padding:16px;margin-bottom:16px}.pd .linkbox{display:flex;gap:8px;flex-wrap:wrap}.pd .linkbox input{flex:1;min-width:260px;padding:10px;border-radius:10px;border:1px solid rgba(128,128,128,.4);font:inherit;background:transparent;color:inherit}'
            . '.pd .btn{font:inherit;cursor:pointer;border:1px solid #0d9488;background:rgba(13,148,136,.15);color:inherit;border-radius:10px;padding:8px 14px;text-decoration:none}.pd .btn:hover{background:#0d9488;color:#fff}.pd .btn.bad{border-color:#b91c1c;background:rgba(185,28,28,.15)}.pd .btn.bad:hover{background:#b91c1c}.pd .btn.ghost{border-color:rgba(128,128,128,.5);background:transparent}'
            . '.pd .bar{height:12px;border-radius:99px;background:rgba(128,128,128,.25);overflow:hidden;margin:8px 0}.pd .bar i{display:block;height:100%;background:#16a34a}.pd .scroll{overflow:auto;margin-top:12px}.pd table{width:100%;border-collapse:collapse;font-size:14px}.pd th,.pd td{padding:8px;border-bottom:1px solid rgba(128,128,128,.25);text-align:right;vertical-align:top}'
            . '.pd .ok{color:#16a34a}.pd .bad{color:#ef4444}.pd .warn{color:#f59e0b}.pd .muted{opacity:.7;font-size:12px}';
    }

    private static function adminJs(): string
    {
        return <<<'JS'
(function(){
function post(url,body){body=body||{};return fetch(url,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':window.PD_CSRF,'X-Requested-With':'XMLHttpRequest'},body:JSON.stringify(body)}).then(function(r){return r.json()})}
var msg=document.getElementById('pdMsg');
document.getElementById('pdCopy').onclick=function(){var i=document.getElementById('pdLink');i.select();try{navigator.clipboard.writeText(i.value)}catch(e){document.execCommand('copy')}this.textContent='✅ اتنسخ'};
document.getElementById('pdRegen').onclick=function(){if(!confirm('الرابط القديم هيبطّل يشتغل. تكمّل؟'))return;post('/api/admin/press/token').then(function(){location.reload()})};
async function verify(n){msg.textContent='جاري فحص #'+n+'…';var r=await post('/api/admin/press/verify',{n:n});msg.textContent=r.success?'تم فحص #'+n:(r.error||'تعذر الفحص')}
document.addEventListener('click',async function(ev){
  var b=ev.target.closest('button');if(!b)return;
  if(b.dataset.verify){b.disabled=true;await verify(parseInt(b.dataset.verify,10));location.reload()}
  if(b.dataset.clear){if(!confirm('إلغاء تعليم الخبر؟'))return;await post('/api/admin/press/clear',{n:parseInt(b.dataset.clear,10)});location.reload()}
  if(b.id==='pdVerifyAll'){b.disabled=true;var rows=document.querySelectorAll('[data-verify]');for(var i=0;i<rows.length;i++){await verify(parseInt(rows[i].dataset.verify,10))}location.reload()}
});
})();
JS;
    }
}
