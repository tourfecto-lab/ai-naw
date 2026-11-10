<?php

/**
 * قوالب المواقع الجاهزة: اختيار + معاينة + إنشاء موقع مسودة عبر WebsiteBuilderService.
 *  GET  /website-templates              صفحة الاختيار والمعاينة
 *  GET  /website-templates/kit/{id}     كيت البداية (تقويم مقالات، سوشيال، طلب تقييم) لموقع المستخدم
 *  GET  /api/site-templates             قائمة
 *  GET  /api/site-templates/{key}       معاينة (?lang=ar|en)
 *  POST /api/site-templates/create      {template, language} + CSRF
 */
class SiteTemplatesController extends Controller
{
    private function uiLang(): string
    {
        return (function_exists('current_lang') ? current_lang() : 'ar') === 'ar' ? 'ar' : 'en';
    }

    private function h($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    public function page(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            header('Location: /login');
            exit;
        }
        $ar = $this->uiLang() === 'ar';
        $suggest = null;
        try {
            $suggest = SiteTemplateCatalog::keyForBusinessType((new ActivationService())->businessType((int) $this->user['id']));
        } catch (Throwable $e) {
        }
        $want = (string) ($_GET['template'] ?? '');
        if (SiteTemplateCatalog::raw($want)) {
            $suggest = $want;
        }
        $cfg = json_encode(['lang' => $ar ? 'ar' : 'en', 'suggest' => $suggest, 'csrf' => class_exists('Csrf') ? Csrf::token() : ''], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $t = fn ($a, $e) => $ar ? $a : $e;
        $body = '<div id="tplApp"><p id="tplMsg" style="display:none;color:#b91c1c"></p>'
            . '<div id="tplGrid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px"></div>'
            . '<div id="tplPreview" class="p-card" style="display:none;margin-top:16px"></div></div>'
            . '<p style="margin-top:14px"><a href="/website-builder">' . $this->h($t('رجوع لمنشئ المواقع', 'Back to the site builder')) . '</a></p>';
        $js = <<<'JS'
(function(){
var CFG=window.__TPL, lang=CFG.lang, cur=null, tplLang=CFG.lang;
function esc(s){var d=document.createElement('div');d.textContent=s==null?'':String(s);return d.innerHTML}
function api(u,o){o=o||{};o.credentials='same-origin';o.headers=Object.assign({'Accept':'application/json','X-CSRF-Token':CFG.csrf},o.headers||{});return fetch(u,o).then(function(r){return r.json()})}
function T(a,e){return lang==='ar'?a:e}
function msg(t){var m=document.getElementById('tplMsg');m.textContent=t;m.style.display=t?'block':'none'}
function list(l){api('/api/site-templates?lang='+l).then(function(j){var g=document.getElementById('tplGrid');if(!j.success){msg(j.error||'Error');return}
g.innerHTML=j.data.templates.map(function(t){return '<button type="button" class="p-card" data-k="'+esc(t.key)+'" style="text-align:start;cursor:pointer;'+(t.key===CFG.suggest?'border:2px solid #2563eb':'')+'"><div style="font-size:28px">'+esc(t.icon)+'</div><b>'+esc(t.name)+'</b>'+(t.key===CFG.suggest?' <small>('+T('مقترح لك','Suggested')+')</small>':'')+'<div style="font-size:12.5px;opacity:.8;margin-top:4px">'+esc(t.summary)+'</div></button>'}).join('');
g.querySelectorAll('button').forEach(function(b){b.onclick=function(){openTpl(b.dataset.k)}});if(CFG.suggest&&!cur)openTpl(CFG.suggest)})}
function openTpl(k){cur=k;api('/api/site-templates/'+encodeURIComponent(k)+'?lang='+tplLang).then(function(j){if(!j.success){msg(j.error||'Error');return}var d=j.data,c=d.content,p=document.getElementById('tplPreview');
var items=(c.tours||c.rooms||[]).map(function(i){return '<li><b>'+esc(i.name)+'</b><br><small>'+esc(i.short_description)+'</small></li>'}).join('');
p.innerHTML='<h3>'+esc(d.icon)+' '+esc(d.name)+'</h3><label>'+T('لغة الموقع','Site language')+' <select id="tplLang"><option value="ar"'+(tplLang==='ar'?' selected':'')+'>العربية</option><option value="en"'+(tplLang==='en'?' selected':'')+'>English</option></select></label>'
+'<p style="margin-top:10px"><b>'+esc(c.hero_headline)+'</b><br>'+esc(c.hero_subtext)+'</p><p><small>'+d.pages.map(function(x){return esc(x.label)}).join(' • ')+'</small></p><ul>'+items+'</ul>'
+'<h4>'+T('تقويم المقالات','Blog calendar')+'</h4><ol>'+d.kit.blog_calendar.map(function(b){return '<li>'+esc(b.title)+'</li>'}).join('')+'</ol>'
+'<h4>'+T('أفكار سوشيال','Social post ideas')+'</h4><ul>'+d.kit.social_posts.map(function(s){return '<li>'+esc(s)+'</li>'}).join('')+'</ul>'
+'<h4>'+T('رسالة طلب تقييم','Review request')+'</h4><p>'+esc(d.kit.review_request)+'</p>'
+'<p style="background:#fffbeb;padding:8px;border-radius:8px">'+T('كل النصوص دي نموذجية وعليها علامة، ولازم تبدّلها بنصوصك قبل النشر. مفيش أسعار؛ حط السعر بنفسك.','All text is sample text marked as such and must be replaced before publishing. No prices are included; set your own.')+'</p>'
+'<button type="button" class="p-btn primary" id="tplUse">'+T('استخدم القالب ده','Use this template')+'</button>';
p.style.display='block';document.getElementById('tplLang').onchange=function(){tplLang=this.value;openTpl(k)};
document.getElementById('tplUse').onclick=function(){var b=this;b.disabled=true;msg('');api('/api/site-templates/create',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({template:k,language:tplLang,csrf_token:CFG.csrf})}).then(function(r){b.disabled=false;if(r.success){location.href='/website-builder'}else{msg(r.error||'Error')}}).catch(function(){b.disabled=false;msg('Error')})};
p.scrollIntoView({behavior:'smooth'})})}
list(lang)})();
JS;
        header('Content-Type: text/html; charset=utf-8');
        echo $this->renderPanelPage('website_builder', $t('قوالب مواقع جاهزة', 'Ready-made site templates'), $t('اختار قالب على حسب نشاطك، عاين، وابدأ منه.', 'Pick a template for your business, preview it and start from it.'), $body, 'window.__TPL=' . $cfg . ';' . $js);
        exit;
    }

    public function kitPage(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            header('Location: /login');
            exit;
        }
        $site = (new GeneratedWebsite())->find((int) ($params['id'] ?? 0));
        if (!$site || (int) $site->getAttribute('user_id') !== (int) $this->user['id']) {
            http_response_code(404);
            echo 'Not found';
            exit;
        }
        $kit = (array) ($site->getContent()['starter_kit'] ?? []);
        $ar = $this->uiLang() === 'ar';
        $li = fn (array $a) => '<ul>' . implode('', array_map(fn ($x) => '<li>' . $this->h(is_array($x) ? ($x['title'] ?? '') : $x) . '</li>', $a)) . '</ul>';
        $body = '<h3>' . ($ar ? 'تقويم المقالات' : 'Blog calendar') . '</h3>' . $li((array) ($kit['blog_calendar'] ?? []))
            . '<h3>' . ($ar ? 'أفكار سوشيال' : 'Social post ideas') . '</h3>' . $li((array) ($kit['social_posts'] ?? []))
            . '<h3>' . ($ar ? 'رسالة طلب تقييم' : 'Review request') . '</h3><p>' . $this->h($kit['review_request'] ?? '') . '</p>'
            . '<p><a href="/website-templates">' . ($ar ? 'القوالب' : 'Templates') . '</a></p>';
        header('Content-Type: text/html; charset=utf-8');
        echo $this->renderPanelPage('website_builder', $ar ? 'كيت البداية' : 'Starter kit', '', $body);
        exit;
    }

    public function listTemplates(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        return $this->success(['templates' => SiteTemplateCatalog::listAll((string) ($_GET['lang'] ?? 'ar'))]);
    }

    public function preview(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        $r = SiteTemplateCatalog::render((string) ($params['key'] ?? ''), (string) ($_GET['lang'] ?? 'ar'));
        return $r ? $this->success($r) : $this->error('Not found', 404);
    }

    public function create(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        $res = (new WebsiteBuilderService())->createFromTemplate((int) $this->user['id'], (string) $this->get('template'), SiteTemplateCatalog::normalizeLanguage((string) $this->get('language', 'ar')));
        return $res['success'] ? $this->success($res, 'OK', 201) : $this->error($res['error'], 402, $res);
    }
}
