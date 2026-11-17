<?php

/**
 * Help center: searchable short articles (data files, no DB), the "?" side panel API and the support assistant.
 * Pages and article/search APIs are public (articles hold no customer data); the assistant needs a login + CSRF.
 */
class HelpCenterController extends Controller
{
    private function lang(): string
    {
        $l = (string) $this->get('lang', '');
        if ($l === 'ar' || $l === 'en') {
            return $l;
        }
        return class_exists('MarketingContent') && MarketingContent::lang() === 'en' ? 'en' : 'ar';
    }

    private function ip(): string
    {
        return function_exists('get_client_ip') ? get_client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    // ------------------------------------------------------------------ public pages

    /** GET /help/center */
    public function index(array $params = []): array
    {
        $lang = $this->lang();
        $ar = $lang === 'ar';
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $services = ['start' => ['البداية', 'Getting started'], 'bookings' => ['الرحلات والحجوزات', 'Trips and bookings'], 'crm' => ['العملاء والمتابعة', 'Customers'], 'email' => ['الإيميل', 'Email'],
            'automation' => ['الأتمتة', 'Automation'], 'reports' => ['التقارير', 'Reports'], 'studio' => ['الاستوديو', 'Studio'], 'social' => ['السوشيال', 'Social'], 'reputation' => ['التقييمات والسمعة', 'Reviews'],
            'seo' => ['السيو', 'SEO'], 'chat' => ['الشات والبوت', 'Chat and bot'], 'billing' => ['الباقات والفواتير', 'Plans and billing'], 'account' => ['الحساب والأمان', 'Account and security'], 'help' => ['الدعم', 'Support']];
        $groups = [];
        foreach (HelpCenter::listViews($lang) as $a) {
            $groups[$a['service']][] = $a;
        }
        $html = '';
        foreach ($services as $k => $names) {
            if (empty($groups[$k])) {
                continue;
            }
            $html .= '<h2 class="hc-h">' . $e($ar ? $names[0] : $names[1]) . '</h2><div class="hc-grid">';
            foreach ($groups[$k] as $a) {
                $html .= '<a class="side-card hc-item" data-hc-title="' . $e(mb_strtolower($a['title'] . ' ' . $a['tldr'])) . '" href="/help/center/' . $e($a['slug']) . '?lang=' . $lang . '"><div><b>' . $e($a['title']) . '</b><span>' . $e($a['tldr']) . '</span></div></a>';
            }
            $html .= '</div>';
        }
        $ph = $ar ? 'ابحث: ربط الموقع، عربون، فاتورة…' : 'Search: connect site, deposit, invoice…';
        $body = PublicLayout::hero($ar ? 'المساعدة' : 'Help', $ar ? 'مركز المساعدة' : 'Help center', $ar ? 'مقالات قصيرة بالخطوات لكل خدمة. لو ما لقيتش إجابتك افتح تذكرة.' : 'Short step-by-step articles for every service. If you cannot find your answer, open a ticket.')
            . '<section class="blk tight" style="padding-top:0"><div class="container-narrow">'
            . '<input id="hcSearch" type="search" placeholder="' . $e($ph) . '" style="width:100%;padding:14px 16px;border-radius:12px;border:1px solid rgba(128,128,128,.35);font:inherit;margin-bottom:18px">'
            . '<div id="hcResults"></div><div id="hcAll">' . $html . '</div>'
            . '<p style="margin-top:28px"><a class="cta-ghost" href="/support">' . $e($ar ? 'افتح تذكرة دعم' : 'Open a support ticket') . '</a> <a class="cta-ghost" href="/status">' . $e($ar ? 'حالة الخدمة' : 'Service status') . '</a></p>'
            . '</div></section>'
            . '<style>.hc-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin-bottom:10px}.hc-h{font-size:18px;margin:26px 0 10px}</style>'
            . '<script>(function(){var q=document.getElementById("hcSearch"),r=document.getElementById("hcResults"),all=document.getElementById("hcAll");var lang=' . json_encode($lang) . ';var t;'
            . 'function esc(s){return String(s).replace(/[&<>"\']/g,function(c){return {"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;","\'":"&#39;"}[c]})}'
            . 'q.addEventListener("input",function(){clearTimeout(t);var v=q.value.trim();if(v.length<2){r.innerHTML="";all.style.display="";return}t=setTimeout(function(){fetch("/api/help/search?lang="+lang+"&q="+encodeURIComponent(v)).then(function(x){return x.json()}).then(function(d){all.style.display="none";var l=(d.data&&d.data.results)||[];r.innerHTML=l.length?"<div class=\"hc-grid\">"+l.map(function(a){return "<a class=\"side-card\" href=\"/help/center/"+esc(a.slug)+"?lang="+lang+"\"><div><b>"+esc(a.title)+"</b><span>"+esc(a.tldr)+"</span></div></a>"}).join("")+"</div>":"<p>' . $e($ar ? 'مفيش مقال مطابق. جرّب كلمات تانية أو افتح تذكرة.' : 'No matching article. Try other words or open a ticket.') . '</p>"}).catch(function(){})},250)})})();</script>';
        header('Content-Type: text/html; charset=utf-8');
        echo PublicLayout::render(['title' => $ar ? 'مركز المساعدة' : 'Help center', 'description' => $ar ? 'مقالات مساعدة قصيرة لكل خدمات Tourfecto.' : 'Short help articles for every Tourfecto service.', 'path' => '/help/center', 'body' => $body]);
        exit;
    }

    /** GET /help/center/{slug} */
    public function article(array $params = []): array
    {
        $a = HelpCenter::find((string) ($params['slug'] ?? ''));
        $lang = $this->lang();
        $ar = $lang === 'ar';
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        if (!$a) {
            http_response_code(404);
            echo PublicLayout::render(['title' => $ar ? 'المقال مش موجود' : 'Article not found', 'path' => '/help/center', 'body' => PublicLayout::hero('', $ar ? 'المقال مش موجود' : 'Article not found', '<a class="cta-ghost" href="/help/center">' . $e($ar ? 'كل المقالات' : 'All articles') . '</a>')]);
            exit;
        }
        $v = HelpCenter::view($a, $lang);
        $steps = '<ol class="hc-steps">' . implode('', array_map(fn ($s) => '<li>' . $e($s) . '</li>', $v['steps'])) . '</ol>';
        $tips = $v['tips'] ? '<h3>' . $e($ar ? 'نصايح' : 'Tips') . '</h3><ul>' . implode('', array_map(fn ($s) => '<li>' . $e($s) . '</li>', $v['tips'])) . '</ul>' : '';
        $rel = '';
        foreach ($v['related'] as $r) {
            $rel .= '<li><a href="/help/center/' . $e($r['slug']) . '?lang=' . $lang . '">' . $e($r['title']) . '</a></li>';
        }
        $go = $v['screen'] ? '<p><a class="cta-ghost" href="' . $e($v['screen']) . '">' . $e($ar ? 'افتح الشاشة دي' : 'Open this screen') . '</a></p>' : '';
        $body = PublicLayout::hero($ar ? 'مركز المساعدة' : 'Help center', $v['title'], '')
            . '<section class="blk tight" style="padding-top:0"><div class="container-narrow">'
            . '<div style="padding:14px 16px;border-radius:12px;background:rgba(239,176,94,.12);margin-bottom:18px"><b>' . $e($ar ? 'في 60 ثانية: ' : 'In 60 seconds: ') . '</b>' . $e($v['tldr']) . '</div>'
            . '<h3>' . $e($ar ? 'الخطوات' : 'Steps') . '</h3>' . $steps . $tips . $go
            . ($rel ? '<h3>' . $e($ar ? 'مقالات مرتبطة' : 'Related') . '</h3><ul>' . $rel . '</ul>' : '')
            . '<p style="margin-top:24px"><a href="/help/center?lang=' . $lang . '">' . $e($ar ? '← كل المقالات' : '← All articles') . '</a> · <a href="/support">' . $e($ar ? 'لسه محتاج مساعدة؟ افتح تذكرة' : 'Still need help? Open a ticket') . '</a></p>'
            . '</div></section><style>.hc-steps{padding-inline-start:22px;line-height:2}</style>';
        header('Content-Type: text/html; charset=utf-8');
        echo PublicLayout::render(['title' => $v['title'], 'description' => $v['tldr'], 'path' => '/help/center/' . $v['slug'], 'body' => $body]);
        exit;
    }

    // ------------------------------------------------------------------ public JSON

    /** GET /api/help/search?q=&lang= */
    public function search(array $params = []): array
    {
        if ($e = $this->rateLimitGuard('ip', 'help_search', 60, 60)) {
            return $e;
        }
        $q = mb_substr(trim((string) $this->get('q', '')), 0, 120);
        return $this->success(['results' => mb_strlen($q) >= 2 ? HelpCenter::search($q, $this->lang()) : []]);
    }

    /** GET /api/help/article/{slug}?lang= */
    public function articleJson(array $params = []): array
    {
        if ($e = $this->rateLimitGuard('ip', 'help_article', 120, 60)) {
            return $e;
        }
        $a = HelpCenter::find((string) ($params['slug'] ?? ''));
        return $a ? $this->success(['article' => HelpCenter::view($a, $this->lang())]) : $this->error('المقال مش موجود', 404);
    }

    /** GET /api/help/context?path=/bookings&lang= : the article for a screen (the "?" button) */
    public function context(array $params = []): array
    {
        if ($e = $this->rateLimitGuard('ip', 'help_context', 120, 60)) {
            return $e;
        }
        $slug = HelpCenter::slugForPath((string) $this->get('path', ''));
        $a = $slug ? HelpCenter::find($slug) : null;
        return $this->success(['article' => $a ? HelpCenter::view($a, $this->lang()) : null]);
    }

    // ------------------------------------------------------------------ assistant (login + CSRF)

    /** POST /api/help/assistant {question, lang, history[]} */
    public function assistant(array $params = []): array
    {
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        $uid = (int) ($this->user['id'] ?? 0);
        if ($uid <= 0) {
            return $this->error('سجّل دخول الأول', 401);
        }
        $hist = [];
        $raw = $this->get('history', []);
        foreach (is_array($raw) ? array_slice($raw, -4) : [] as $h) {
            if (is_array($h)) {
                $hist[] = ['role' => ($h['role'] ?? '') === 'assistant' ? 'assistant' : 'user', 'text' => mb_substr((string) ($h['text'] ?? ''), 0, 400)];
            }
        }
        $r = SupportAssistant::ask($uid, $this->ip(), (string) $this->get('question', ''), $this->lang(), $hist);
        if (!$r['ok']) {
            return $this->error($r['error'] ?? 'تعذر الرد', ($r['code'] ?? '') === 'rate_limited' ? 429 : 422, ['code' => $r['code'] ?? '', 'ticket_url' => $r['ticket_url'] ?? '/support?new=1']);
        }
        return $this->success($r);
    }
}
