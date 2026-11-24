<?php

/**
 * مكتب الأخبار الصحفية (مقال واحد + 5 صور ينزلوا على 25 موقع):
 *  - صفحة المورّد (رابط سري، من غير تسجيل دخول): ينسخ الخبر (بلينك مخصوص لكل موقع)، يحمّل الصور، ولكل موقع يحط اسمه ورابط المنشور ويعلّم "تم".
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
        $c = PressDesk::content();
        $states = PressDesk::states();
        $done = count(array_filter($states));

        // مكان كل صورة جوه الخبر (after = بعد أنهي فقرة، 0 = الغلاف تحت العنوان)
        $images = (array) ($c['images'] ?? []);
        $hints = [];
        foreach ($images as $im) {
            $hints[(int) ($im['after'] ?? 0)][] = (string) ($im['caption'] ?? '');
        }
        $hint = static function (array $caps): string {
            $o = '';
            foreach ($caps as $cap) {
                $o .= '<p class="imghint">🖼️ ' . htmlspecialchars($cap, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
            }
            return $o;
        };
        $body = isset($hints[0]) ? $hint($hints[0]) : '';
        foreach ((array) $c['body'] as $i => $p) {
            $body .= '<p>' . PressDesk::render((string) $p, 0, true) . '</p>';
            if (isset($hints[$i + 1])) {
                $body .= $hint($hints[$i + 1]);
            }
        }
        $imgs = '';
        foreach ($images as $k => $im) {
            $src = '/assets/press/' . rawurlencode((string) $im['file']);
            $imgs .= '<figure><img loading="lazy" src="' . self::e($src) . '" alt="' . self::e($im['alt']) . '"><figcaption>' . self::e($im['caption']) . '<br>'
                . '<span class="alt">وصف الصورة (alt): ' . self::e($im['alt']) . '</span><br>'
                . '<a class="btn sec" href="' . self::e($src) . '" download="tourfecto-' . ($k + 1) . '.png">⬇️ حمّل الصورة ' . ($k + 1) . '</a></figcaption></figure>';
        }

        $slots = '';
        for ($n = 1; $n <= PressDesk::COUNT; $n++) {
            $st = $states[$n] ?? null;
            $site = (string) ($st['site'] ?? '') !== '' ? (string) $st['site'] : PressDesk::defaultSite($n);
            $slots .= '<div class="slot ' . ($st ? 'done' : '') . '" data-n="' . $n . '"><div class="top"><span class="num">#' . sprintf('%02d', $n) . '</span>'
                . '<input class="site" data-site placeholder="اسم الموقع" value="' . self::e($site) . '"><span class="badge" data-badge>' . ($st ? '✅ تم' : '⏳ لسه') . '</span></div>'
                . '<div class="row"><button type="button" data-copy>📋 انسخ الخبر بلينكاته (للصق في محرر الموقع)</button><button type="button" class="sec" data-copyhtml>انسخ كود HTML</button><button type="button" class="sec" data-copytext>انسخ كنص عادي</button></div>'
                . '<details><summary>عرض كود HTML (الخبر بلينكاته وصوره) لو النسخ مش شغّال</summary>'
                . '<p class="muted">افتح وضع <b>HTML / Source / الكود</b> في محرر الموقع والصق الكود ده. اللينكات جواه <code>&lt;a href&gt;</code> جاهزة.</p>'
                . '<textarea class="code" readonly dir="ltr" rows="8" onclick="this.select()">' . self::e(PressDesk::fullHtml($n)) . '</textarea>'
                . '<a class="btn sec" target="_blank" rel="noopener" href="/press/' . self::e($token) . '/code/' . $n . '">افتح الكود في صفحة لوحده</a></details>'
                . '<div class="row"><input type="url" inputmode="url" dir="ltr" placeholder="رابط الخبر بعد النشر https://..." value="' . self::e($st['url'] ?? '') . '" data-url>'
                . '<button type="button" class="ok" data-save>' . ($st ? 'تحديث' : '✔ تم النشر') . '</button><button type="button" class="sec" data-clear' . ($st ? '' : ' hidden') . '>إلغاء</button></div>'
                . '<div class="msg" data-msg></div></div>';
        }

        $data = json_encode([
            'title' => $c['title'], 'lead' => $c['lead'], 'body' => $c['body'], 'note' => $c['note'],
            'domain' => PressDesk::DOMAIN, 'token' => $token, 'images' => $images,
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow"><title>Tourfecto — خبر للنشر</title><style>' . self::css() . '</style></head><body><div class="wrap">'
            . '<header><img src="/assets/icons/icon-192.png" alt="" width="56" height="56"><div><h1>Tourfecto — خبر واحد للنشر على 25 موقع</h1>'
            . '<ol><li>اضغط <b>انسخ الخبر بلينكاته</b> في خانة الموقع، والصق في محرر الموقع: اللينكات جوه الكلام جاهزة، مش محتاج تضيف أي لينك.</li><li>حط الصور الخمسة في أماكنها المكتوبة تحت.</li>'
            . '<li>لو محرر الموقع بيشيل اللينكات، استخدم <b>انسخ كود HTML</b>. ومحتاجين اللينكات تتنشر بـ <code>rel="sponsored"</code> وبدون تعديل على النص.</li><li>بعد النشر حط اسم الموقع ورابط الخبر واضغط <b>تم النشر</b>.</li></ol></div></header>'
            . '<div class="prog"><div class="bar"><i id="bar" style="width:' . round($done / PressDesk::COUNT * 100) . '%"></i></div><b id="count">' . $done . ' / ' . PressDesk::COUNT . '</b></div>'
            . '<section class="card"><h2>الخبر</h2><div class="art"><h3>' . self::e($c['title']) . '</h3><p class="lead">' . PressDesk::render((string) $c['lead'], 0, true) . '</p>' . $body . '<p class="note">' . self::e($c['note']) . '</p></div>'
            . '<div class="row"><button type="button" id="copyTitle" class="sec">انسخ العنوان</button></div><p class="muted">دي معاينة. النسخة اللي بتتنسخ من كل خانة فيها لينكات مخصوصة للموقع ده.</p></section>'
            . '<section class="card"><h2>الصور الخمسة</h2><p>مكانها المقترح في الخبر مكتوب تحت كل صورة.</p><div class="gallery">' . $imgs . '</div>'
            . '<a class="btn" href="/assets/press/tourfecto-press-images.zip" download>⬇️ حمّل الصور الخمسة (ملف واحد ZIP)</a></section>'
            . '<h2 class="h">المواقع (' . PressDesk::COUNT . ')</h2>' . $slots
            . '</div><script>var PRESS=' . $data . ';' . self::js() . '</script></body></html>';
        exit;
    }

    /** GET /press/{token}/code/{n}: كود HTML للخبر (للصق في وضع HTML/Source) كنص عادي، من غير أي تنسيق */
    public function code(array $params = []): array
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Robots-Tag: noindex, nofollow');
        $n = (int) ($params['n'] ?? 0);
        if (!PressDesk::validToken((string) ($params['token'] ?? '')) || !PressDesk::validSlot($n)) {
            http_response_code(404);
            echo 'Not found';
            exit;
        }
        echo PressDesk::fullHtml($n);
        exit;
    }

    /** POST /press/{token}/save  {n, url, site} (أو {n, clear:true}) */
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
        $r = PressDesk::save($n, (string) $this->get('url', ''), (string) $this->get('site', ''));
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
        for ($n = 1; $n <= PressDesk::COUNT; $n++) {
            $st = $states[$n] ?? null;
            $v = is_array($st['verified'] ?? null) ? $st['verified'] : null;
            $vtxt = '<span class="muted">—</span>';
            if ($v) {
                if (empty($v['reachable'])) {
                    $vtxt = '<span class="bad">❌ الرابط مش بيفتح (' . self::e($v['error'] ?? $v['http'] ?? '') . ')</span>';
                } else {
                    $vtxt = ($v['has_link'] ? '<span class="ok">✅ ' . (int) ($v['links'] ?? 1) . ' لينك في الصفحة</span>' : '<span class="bad">❌ اللينكات مش في الصفحة</span>')
                        . ' · ' . ($v['has_link'] ? ($v['sponsored'] ? '<span class="ok">كلها sponsored/nofollow ✅</span>' : '<span class="warn">' . (int) ($v['links_sponsored'] ?? 0) . ' من ' . (int) ($v['links'] ?? 1) . ' بس عليهم rel=sponsored ⚠️</span>') : '')
                        . ($v['noindex'] ? ' · <span class="bad">noindex ❌</span>' : ' · <span class="ok">قابل للفهرسة ✅</span>')
                        . '<div class="muted">' . self::e($v['checked_at'] ?? '') . '</div>';
                }
            }
            $site = (string) ($st['site'] ?? '') !== '' ? (string) $st['site'] : PressDesk::defaultSite($n);
            $rows .= '<tr data-n="' . $n . '"><td>' . sprintf('%02d', $n) . '</td><td>' . self::e($site) . '</td>'
                . '<td>' . ($st ? '<span class="ok">✅ منشور</span><div class="muted">' . self::e($st['at']) . '</div>' : '<span class="muted">⏳ لسه</span>') . '</td>'
                . '<td dir="ltr" style="text-align:left">' . ($st ? '<a href="' . self::e($st['url']) . '" target="_blank" rel="noopener noreferrer nofollow">' . self::e(mb_strimwidth((string) $st['url'], 0, 60, '…')) . '</a>' : '') . '</td>'
                . '<td>' . $vtxt . '</td>'
                . '<td>' . ($st ? '<button class="btn" data-verify="' . $n . '">تحقق</button> <button class="btn ghost" data-clear="' . $n . '">إلغاء</button>' : '') . '</td></tr>';
        }
        $csrf = Csrf::token();
        $body = '<style>' . self::adminCss() . '</style><div class="pd"><section class="box"><h3>رابط المورّد (سري)</h3>'
            . '<p>ابعت الرابط ده للمورّد. بيفتح بدون تسجيل دخول، وفيه الخبر الواحد والصور الخمسة و25 خانة للمواقع.</p>'
            . '<div class="linkbox"><input id="pdLink" readonly dir="ltr" value="' . self::e($vendorUrl) . '"><button class="btn" id="pdCopy">انسخ</button>'
            . '<a class="btn ghost" target="_blank" rel="noopener" href="' . self::e($vendorUrl) . '">افتح</a>'
            . '<button class="btn bad" id="pdRegen">رابط جديد (يبطّل القديم)</button></div></section>'
            . '<section class="box"><h3>التقدم: <span id="pdDone">' . $done . '</span> / ' . PressDesk::COUNT . '</h3><div class="bar"><i style="width:' . round($done / PressDesk::COUNT * 100) . '%"></i></div>'
            . '<p class="muted">"تحقق" بيفتح الصفحة المنشورة ويشوف إن لينك الخانة موجود (utm_content رقم الخانة)، عليه rel=sponsored أو nofollow، والصفحة مش noindex.</p>'
            . '<button class="btn" id="pdVerifyAll">تحقق من كل المنشور</button> <span id="pdMsg" class="muted"></span>'
            . '<div class="scroll"><table><thead><tr><th>#</th><th>الموقع</th><th>الحالة</th><th>رابط المنشور</th><th>التحقق</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div></section></div>';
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
        if (!PressDesk::validSlot($n)) {
            return $this->error('رقم خانة غلط', 422);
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
            . 'header{display:flex;gap:14px;align-items:flex-start;background:#14365a;color:#fff;border-radius:14px;padding:16px 18px}header h1{margin:0 0 6px;font-size:21px}header ol{margin:4px 0;padding-inline-start:22px;font-size:14px;color:#dbe6f2}header code{background:#0a1a2e;color:#ddb255;padding:1px 6px;border-radius:5px}'
            . '.prog{position:sticky;top:0;z-index:5;background:#f3f5f9;padding:10px 0;display:flex;align-items:center;gap:12px}.bar{flex:1;background:#dfe5ee;border-radius:99px;height:12px;overflow:hidden}.bar i{display:block;height:100%;background:#16a34a;transition:width .3s}'
            . '.card{background:#fff;border-radius:14px;padding:16px 18px;margin:16px 0;box-shadow:0 2px 10px rgba(0,0,0,.07)}.card h2{margin:0 0 8px}.art h3{margin:6px 0;font-size:21px}.art .lead{font-weight:bold;color:#33415c}.art .note{color:#6b7280;font-size:13px}.imghint{color:#0f766e;font-size:13px;background:#e6f6f4;border-radius:8px;padding:2px 10px}'
            . '.gallery{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px;margin:10px 0}figure{margin:0;background:#f3f5f9;border-radius:10px;padding:8px}figure img{width:100%;border-radius:8px}figcaption{font-size:13px}.alt{color:#6b7280}'
            . 'h2.h{margin:22px 4px 4px}.slot{background:#fff;border-radius:14px;padding:12px 16px;margin:10px 0;box-shadow:0 1px 6px rgba(0,0,0,.06);border:2px solid transparent}.slot.done{border-color:#16a34a}'
            . '.top{display:flex;gap:8px;align-items:center;margin-bottom:6px}.num{background:#14365a;color:#ddb255;border-radius:99px;padding:2px 12px;font-weight:bold}.site{flex:1;min-width:120px;padding:8px;border:1px solid #c5cfdd;border-radius:10px;font:inherit}.badge{font-weight:bold;white-space:nowrap}'
            . '.lnk{display:block;direction:ltr;text-align:left;word-break:break-all;background:#eef2f7;border-radius:8px;padding:6px 10px;font-size:12px;margin:6px 0}'
            . 'button,.btn{font:inherit;cursor:pointer;border:0;border-radius:10px;padding:10px 14px;background:#0f766e;color:#fff;text-decoration:none;display:inline-block}button.sec,.btn.sec{background:#e7edf5;color:#14365a}button.ok{background:#16a34a}'
            . '.row{display:flex;gap:8px;flex-wrap:wrap;margin-top:8px}.row input{flex:1;min-width:200px;padding:10px;border:1px solid #c5cfdd;border-radius:10px;font:inherit}.muted{color:#6b7280;font-size:13px}.code{width:100%;box-sizing:border-box;font-family:monospace;font-size:12px;border:1px solid #c5cfdd;border-radius:10px;padding:8px;margin:6px 0}details{margin-top:8px}summary{cursor:pointer;color:#0f766e;font-weight:bold}.msg{min-height:18px;margin-top:4px;font-size:14px}.msg.err{color:#b91c1c}.msg.good{color:#15803d}';
    }

    private static function js(): string
    {
        return <<<'JS'
(function(){
var T=PRESS.token;
function copy(text,btn){
  var done=function(){var o=btn.textContent;btn.textContent='✅ اتنسخ';setTimeout(function(){btn.textContent=o},1400)};
  function fallback(){var t=document.createElement('textarea');t.value=text;t.style.position='fixed';t.style.opacity='0';document.body.appendChild(t);t.select();try{document.execCommand('copy');done()}catch(e){alert('انسخ يدوي')}document.body.removeChild(t)}
  if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(text).then(done,fallback)}else{fallback()}
}
var RX=/\[\[(.+?)\|(\/[^\]\s]*)\]\]/g;
function esc(t){return t.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;')}
function url(n,path){return PRESS.domain+path+(path.indexOf('?')<0?'?':'&')+'utm_source=news&utm_medium=pr&utm_campaign=launch&utm_content='+('0'+n).slice(-2)}
function rend(t,n,html){var s=html?esc(t):t;return s.replace(RX,function(m,a,p){var u=url(n,p);return html?'<a href="'+esc(u)+'" rel="sponsored noopener">'+a+'</a>':a+' ('+u+')'})}
function fullHtml(n){
  var at={};(PRESS.images||[]).forEach(function(im){(at[im.after||0]=at[im.after||0]||[]).push(im)});
  function fig(list){return (list||[]).map(function(im){return '<p><img src="'+PRESS.domain+'/assets/press/'+encodeURIComponent(im.file)+'" alt="'+esc(im.alt)+'" style="max-width:100%;height:auto"></p>'}).join('')}
  var h='<h2>'+esc(PRESS.title)+'</h2>'+fig(at[0])+'<p><strong>'+rend(PRESS.lead,n,true)+'</strong></p>';
  PRESS.body.forEach(function(p,i){h+='<p>'+rend(p,n,true)+'</p>'+fig(at[i+1])});
  return h+'<p>'+esc(PRESS.note)+'</p>'}
function fullText(n){var a=[PRESS.title,rend(PRESS.lead,n,false)];PRESS.body.forEach(function(p){a.push(rend(p,n,false))});a.push(PRESS.note);return a.join('\n\n')}
function copyRich(html,plain,btn){
  var done=function(){var o=btn.textContent;btn.textContent='✅ اتنسخ (بلينكاته)';setTimeout(function(){btn.textContent=o},1800)};
  function fallback(){var d=document.createElement('div');d.contentEditable='true';d.style.cssText='position:fixed;left:-9999px;top:0;white-space:pre-wrap';d.innerHTML=html;document.body.appendChild(d);var r=document.createRange();r.selectNodeContents(d);var sel=window.getSelection();sel.removeAllRanges();sel.addRange(r);var ok=false;try{ok=document.execCommand('copy')}catch(e){}sel.removeAllRanges();document.body.removeChild(d);if(ok){done()}else{copy(plain,btn)}}
  if(window.ClipboardItem&&navigator.clipboard&&navigator.clipboard.write&&window.isSecureContext){
    try{navigator.clipboard.write([new ClipboardItem({'text/html':new Blob([html],{type:'text/html'}),'text/plain':new Blob([plain],{type:'text/plain'})})]).then(done,fallback)}catch(e){fallback()}
  }else{fallback()}
}
function api(body){return fetch('/press/'+T+'/save',{method:'POST',headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},body:JSON.stringify(body)}).then(function(r){return r.json()})}
function refresh(d){if(!d)return;document.getElementById('count').textContent=d.done+' / '+d.total;document.getElementById('bar').style.width=Math.round(d.done/d.total*100)+'%'}
document.getElementById('copyTitle').onclick=function(){copy(PRESS.title,this)};
document.addEventListener('click',function(ev){
  var b=ev.target.closest('button');if(!b)return;var slot=b.closest('.slot');if(!slot)return;var n=parseInt(slot.dataset.n,10);var msg=slot.querySelector('[data-msg]');
  if(b.hasAttribute('data-copy')){copyRich(fullHtml(n),fullText(n),b);return}
  if(b.hasAttribute('data-copyhtml')){copy(fullHtml(n),b);return}
  if(b.hasAttribute('data-copytext')){copy(fullText(n),b);return}
  if(b.hasAttribute('data-save')){
    var url=slot.querySelector('[data-url]').value,site=slot.querySelector('[data-site]').value;b.disabled=true;msg.className='msg';msg.textContent='جاري الحفظ…';
    api({n:n,url:url,site:site}).then(function(r){b.disabled=false;
      if(r.success){slot.classList.add('done');slot.querySelector('[data-badge]').textContent='✅ تم';b.textContent='تحديث';slot.querySelector('[data-clear]').hidden=false;msg.className='msg good';msg.textContent='اتسجّل. شكرًا!';refresh(r.data)}
      else{msg.className='msg err';msg.textContent=r.error||'تعذر الحفظ'}
    }).catch(function(){b.disabled=false;msg.className='msg err';msg.textContent='مشكلة اتصال، جرّب تاني'});return}
  if(b.hasAttribute('data-clear')){
    if(!confirm('إلغاء تعليم الخانة دي؟'))return;
    api({n:n,clear:true}).then(function(r){if(r.success){slot.classList.remove('done');slot.querySelector('[data-badge]').textContent='⏳ لسه';slot.querySelector('[data-url]').value='';slot.querySelector('[data-save]').textContent='✔ تم النشر';b.hidden=true;msg.textContent='';refresh(r.data)}})}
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
  if(b.dataset.clear){if(!confirm('إلغاء تعليم الخانة؟'))return;await post('/api/admin/press/clear',{n:parseInt(b.dataset.clear,10)});location.reload()}
  if(b.id==='pdVerifyAll'){b.disabled=true;var rows=document.querySelectorAll('[data-verify]');for(var i=0;i<rows.length;i++){await verify(parseInt(rows[i].dataset.verify,10))}location.reload()}
});
})();
JS;
    }
}
