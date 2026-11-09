<?php
/**
 * لوحة "نمو السيو": متابعة ترتيب الكلمات + ظهورك في إجابات الذكاء الاصطناعي (شهري) + اقتراحات الروابط الداخلية.
 * القراءة بس من بيانات محفوظة؛ مفيش أي زرار هنا بيصرف فلوس (القياس كله مجدول وتحت سقف الميزانية وحصة الباقة).
 */
final class SeoGrowthController extends Controller
{
    private function site(int $wid): ?array
    {
        if ($wid <= 0) return null;
        return $this->db->query('SELECT * FROM websites WHERE id = ? AND user_id = ?', [$wid, (int) $this->user['id']])[0] ?? null;
    }

    public function data(array $params = []): array
    {
        if (!$this->isAuthenticated()) return $this->error('Unauthorized', 401);
        $uid = (int) $this->user['id'];
        try {
            if (!$this->get('website_id')) {
                $sites = [];
                foreach ($this->db->query('SELECT * FROM websites WHERE user_id = ? ORDER BY id', [$uid]) as $w) $sites[] = ['id' => (int) $w['id'], 'label' => (string) ($w['main_url'] ?? $w['domain'] ?? ('#' . $w['id']))];
                return $this->success(['sites' => $sites]);
            }
            $wid = (int) $this->get('website_id');
            if (!$this->site($wid)) return $this->error('الموقع مش موجود', 404);
            return $this->success([
                'rank' => RankTrackerReport::forSite($this->db, $uid, $wid, (int) $this->get('market_id', 0)),
                'ai' => AiAnswerMonthlyCheck::summary($this->db, $uid, $wid),
                'links' => InternalLinkSuggester::forSite($this->db, $uid, $wid),
            ]);
        } catch (Throwable $e) {
            Logger::error('SeoGrowth data failed', ['user_id' => $uid, 'error' => $e->getMessage()]);
            return $this->error('تعذر تحميل البيانات دلوقتي. جرّب مرة تانية.', 503);
        }
    }

    public function linkStatus(array $params = []): array
    {
        if (!$this->isAuthenticated()) return $this->error('Unauthorized', 401);
        if ($err = $this->verifyCsrf()) return $err;
        $wid = (int) $this->get('website_id');
        if (!$this->site($wid)) return $this->error('الموقع مش موجود', 404);
        $ok = InternalLinkSuggester::setStatus($this->db, (int) $this->user['id'], $wid, (int) $this->get('id'), (string) $this->get('status'));
        return $ok ? $this->success(['saved' => true]) : $this->error('تعذر حفظ الحالة', 422);
    }

    public function index(array $params = []): array
    {
        if (!$this->isAuthenticated()) return $this->error('Unauthorized', 401);
        $csrf = htmlspecialchars(Csrf::token(), ENT_QUOTES, 'UTF-8');
        $body = '<section class="p-card" dir="rtl" id="sg-root" data-csrf="' . $csrf . '">' . self::HTML . '</section><script>' . self::JS . '</script>';
        echo $this->renderPanelPage('seo_expert', 'نمو السيو', 'ترتيب كلماتك، وظهورك في إجابات الذكاء الاصطناعي، وروابط داخلية مقترحة', $body);
        exit;
    }

    private const HTML = <<<'HTML'
<style>
#sg-root{line-height:1.7;padding:clamp(14px,3vw,26px)}#sg-root h3{margin:22px 0 6px}#sg-root .sg-muted{opacity:.75}
#sg-root table{width:100%;border-collapse:collapse}#sg-root th,#sg-root td{padding:8px 6px;text-align:right;border-bottom:1px solid rgba(128,128,128,.25);font-size:14px}
#sg-root .sg-up{color:#16a34a}#sg-root .sg-down{color:#dc2626}#sg-root .sg-note{padding:10px 12px;border:1px solid rgba(217,119,6,.5);border-radius:10px;margin:10px 0}
#sg-root .sg-empty{padding:14px;border:1px dashed rgba(128,128,128,.5);border-radius:10px}#sg-root svg{display:block}#sg-root button{cursor:pointer}
#sg-root .sg-cols{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px}#sg-root .sg-box{padding:12px;border:1px solid rgba(128,128,128,.3);border-radius:10px}
</style>
<label>الموقع <select id="sg-site" class="p-select"></select></label>
<p id="sg-msg" role="status" class="sg-muted"></p>
<div id="sg-body" hidden>
<h3>١. ترتيب كلماتك في جوجل</h3><p id="sg-rank-sum"></p><div id="sg-rank-plan" class="sg-muted"></div><div id="sg-rank-notice"></div>
<div class="sg-cols"><div class="sg-box"><b>أكتر كلمات اتحسنت</b><div id="sg-best"></div></div><div class="sg-box"><b>أكتر كلمات تراجعت</b><div id="sg-worst"></div></div></div>
<div id="sg-rank-table"></div><div id="sg-big"></div>
<h3>٢. ظهورك في إجابات الذكاء الاصطناعي (اختبار شهري)</h3><p id="sg-ai-sum"></p><div id="sg-ai-body"></div>
<h3>٣. روابط داخلية مقترحة بين مقالاتك ورحلاتك</h3><p class="sg-muted">اقتراحات بس: مفيش حاجة بتتعدل في موقعك. ضيف الرابط بنفسك لو شايفه مناسب، وراجع الأول إن الرابط مش موجود فعلًا.</p><div id="sg-links"></div>
</div>
HTML;

    private const JS = <<<'JS'
(()=>{const root=document.getElementById('sg-root');if(!root)return;const $=id=>document.getElementById('sg-'+id);
const node=(t,x,c)=>{const n=document.createElement(t);if(x!==undefined)n.textContent=x;if(c)n.className=c;return n;};
const api=async(url,opt)=>{const o=Object.assign({credentials:'same-origin',headers:{'Accept':'application/json','X-CSRF-Token':root.dataset.csrf}},opt||{});const r=await fetch(url,o);const j=await r.json().catch(()=>({}));if(!j.success)throw new Error(j.error||'تعذر تنفيذ الطلب');return j.data;};
const empty=(d,t)=>{d.replaceChildren(node('div',t,'sg-empty'));};
function spark(series,w,h){const NS='http://www.w3.org/2000/svg',s=document.createElementNS(NS,'svg');s.setAttribute('viewBox','0 0 '+w+' '+h);s.setAttribute('width',w);s.setAttribute('height',h);s.setAttribute('role','img');
const pts=series.filter(p=>p.position!==null);if(pts.length<2){const t=document.createElementNS(NS,'text');t.setAttribute('x',4);t.setAttribute('y',h/2+4);t.setAttribute('font-size','11');t.textContent=pts.length?('مركز '+pts[0].position):'—';s.appendChild(t);return s;}
const max=Math.max(...pts.map(p=>p.position),10),min=Math.min(...pts.map(p=>p.position));const x=i=>4+i*(w-8)/(series.length-1),y=p=>4+((p-min)/Math.max(max-min,1))*(h-8);
let d='';series.forEach((p,i)=>{if(p.position===null)return;d+=(d?'L':'M')+x(i).toFixed(1)+' '+y(p.position).toFixed(1);});const path=document.createElementNS(NS,'path');path.setAttribute('d',d);path.setAttribute('fill','none');path.setAttribute('stroke','currentColor');path.setAttribute('stroke-width','2');s.appendChild(path);return s;}
function chg(r){if(r.state==='up')return node('span','▲ '+r.change,'sg-up');if(r.state==='down')return node('span','▼ '+Math.abs(r.change),'sg-down');if(r.state==='same')return node('span','ثابت');if(r.state==='entered')return node('span','دخلت أول 100','sg-up');if(r.state==='dropped')return node('span','خرجت من أول 100','sg-down');if(r.state==='new')return node('span','قياس جديد');return node('span','—');}
function movers(d,list,up){if(!list.length){empty(d,'مفيش حركة واضحة لسه.');return;}const ul=node('ul');list.forEach(m=>ul.append(node('li',m.keyword+' ('+(up?'+':'')+m.change+' مركز، دلوقتي '+(m.current??'—')+')')));d.replaceChildren(ul);}
function renderRank(r){$('rank-sum').textContent=r.summary_ar;$('rank-plan').textContent='باقتك: '+r.plan.used+' من '+r.plan.max_keywords+' كلمة، والفحص '+(r.plan.frequency==='daily'?'يوميًا':'أسبوعيًا')+'.'+(r.plan.over_limit>0?' عندك '+r.plan.over_limit+' كلمة زيادة عن الحد؛ مش هتتفحص.':'');
$('rank-notice').replaceChildren();if(r.budget_notice)$('rank-notice').append(node('div','آخر فحص اتأجل لأن ميزانية القياس الشهرية خلصت. مفيش مصاريف زيادة؛ هيكمل تلقائيًا في الشهر الجاي.','sg-note'));
movers($('best'),r.best_movers,true);movers($('worst'),r.worst_movers,false);const d=$('rank-table');$('big').replaceChildren();
if(!r.keywords.length){empty(d,'لسه مفيش كلمات متابَعة. ضيف كلماتك من صفحة الكلمات المفتاحية.');return;}
const t=node('table'),h=t.createTHead().insertRow();['الكلمة','الترتيب','عن الأسبوع اللي فات','الرسم (٩٠ يوم)'].forEach(x=>h.append(node('th',x)));const b=t.createTBody();
r.keywords.forEach(k=>{const tr=b.insertRow(),a=tr.insertCell();const btn=node('button',k.keyword);btn.type='button';btn.onclick=()=>{const big=$('big');big.replaceChildren(node('b','ترتيب «'+k.keyword+'» خلال ٩٠ يوم (الأعلى = مركز أفضل)'),spark(k.series,520,120));};a.append(btn);
tr.insertCell().textContent=k.current===null?(k.state==='not_measured'?'لسه ماتقاسش':'برة أول 100'):k.current;tr.insertCell().append(chg(k));tr.insertCell().append(spark(k.series,120,30));});d.replaceChildren(t);}
function renderAi(a){$('ai-sum').textContent=a.summary_ar;const d=$('ai-body');if(a.state!=='measured_sample'){d.replaceChildren();return;}const box=node('div');
const t=node('table'),h=t.createTHead().insertRow();['المساعد','إجابات','اسمك ظهر','موقعك اتذكر كمصدر'].forEach(x=>h.append(node('th',x)));const b=t.createTBody();a.providers.forEach(p=>{const tr=b.insertRow();[p.label,p.answers,p.mentioned,p.cited].forEach(v=>tr.insertCell().textContent=v);});box.append(t);
a.questions.forEach(q=>{const dv=node('div',undefined,'sg-box');dv.append(node('b',q.question));const ul=node('ul');q.results.forEach(r=>ul.append(node('li',r.provider+': '+(r.mentioned?'اسمك ظهر':'اسمك ماظهرش')+(r.cited?' · موقعك اتذكر':'')+(r.competitors.length?' · ظهر معاك: '+r.competitors.join('، '):''))));dv.append(ul);box.append(dv);});d.replaceChildren(box);}
function renderLinks(list,wid){const d=$('links');if(!list.length){empty(d,'مفيش اقتراحات دلوقتي. بتظهر بعد زحف الموقع لو فيه مقالات ورحلات بتتكلم عن نفس الوجهة.');return;}
const t=node('table'),h=t.createTHead().insertRow();['من صفحة','إلى صفحة','نص الرابط المقترح','السبب',''].forEach(x=>h.append(node('th',x)));const b=t.createTBody();
list.forEach(s=>{const tr=b.insertRow();[s.from_title,s.to_title,s.anchor_text,s.reason].forEach(v=>tr.insertCell().textContent=v);const c=tr.insertCell();
[['done','تم'],['dismissed','تجاهل']].forEach(([st,lb])=>{const bt=node('button',lb);bt.type='button';bt.onclick=async()=>{bt.disabled=true;try{await api('/api/seo/growth/link-status',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':root.dataset.csrf},body:JSON.stringify({website_id:wid,id:s.id,status:st})});tr.remove();}catch(e){$('msg').textContent=e.message;bt.disabled=false;}};c.append(bt);});if(s.status==='done')tr.style.opacity='.6';});d.replaceChildren(t);}
async function load(wid){$('msg').textContent='جارٍ التحميل…';$('body').hidden=true;try{const d=await api('/api/seo/growth?website_id='+wid);renderRank(d.rank);renderAi(d.ai);renderLinks(d.links,wid);$('msg').textContent='';$('body').hidden=false;}catch(e){$('msg').textContent=e.message;}}
(async()=>{try{const d=await api('/api/seo/growth');const sel=$('site');if(!d.sites.length){$('msg').textContent='ضيف موقع الأول عشان تتابع الترتيب.';return;}d.sites.forEach(s=>{const o=node('option',s.label);o.value=s.id;sel.append(o);});sel.onchange=()=>load(sel.value);load(sel.value);}catch(e){$('msg').textContent=e.message;}})();})();
JS;
}
