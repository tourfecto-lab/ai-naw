<?php
/**
 * "ظهورك في إجابات الذكاء الاصطناعي": اختبار شهري لعدد قليل من أسئلة بتشبه أسئلة المسافرين الحقيقية
 * (مولّدة من رحلات/وجهات الموقع نفسه، من غير اسم الشركة)، على المزودين المربوطين فعلًا، وتسجيل هل الاسم/الموقع اتذكر أو اتقتبس.
 * القواعد: مرة في الشهر لكل (موقع، مزوّد، سؤال) · من حصة الباقة فقط (مفيش خصم من المحفظة) · تحت سقف geo_monthly_budget_usd المشترك ·
 * الملخص أرقام فعلية من الاختبار بس، من غير أي ادعاء مخترع.
 */
final class AiAnswerMonthlyCheck
{
    public const MAX_QUESTIONS = 4;
    public const CEILING = 0.10;
    private const TEMPLATES = [
        'ar' => ['إيه أحسن شركة أحجز منها %s؟', 'فين أحجز %s بسعر كويس وأضمن إنها شركة موثوقة؟'],
        'en' => ['Which company is best to book %s with?', 'Where can I book %s at a fair price from a trustworthy operator?'],
        'de' => ['Bei welchem Anbieter kann ich %s am besten buchen?'],
        'fr' => ['Quelle agence est la meilleure pour réserver %s ?'],
        'es' => ['¿Con qué empresa es mejor reservar %s?'],
        'it' => ['Con quale agenzia conviene prenotare %s?'],
    ];
    private const SKIPPABLE = ['budget_exhausted', 'quota_reached', 'failed'];

    private Database $db;
    private ?array $providers;
    private $evidence;

    public function __construct(?Database $db = null, ?array $providers = null, $evidence = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->providers = $providers;
        $this->evidence = $evidence;
    }

    private function providers(): array
    {
        return array_values(array_filter($this->providers ?? [new OpenAiVisibilityProvider(), new GeminiVisibilityProvider(), new SonarVisibilityProvider(), new ClaudeVisibilityProvider()], fn($p) => $p->configured()));
    }

    public function brand(array $site, int $websiteId, int $userId): array
    {
        $name = '';
        try {
            $json = $this->db->query('SELECT facts_json FROM business_hub_profiles WHERE website_id = ? AND user_id = ?', [$websiteId, $userId])[0]['facts_json'] ?? '';
            $name = (string) (json_decode((string) $json, true)['business_name'] ?? '');
        } catch (Throwable $e) { /* optional */ }
        foreach (['brand_name', 'company_name', 'name', 'site_name'] as $c) if ($name === '' && !empty($site[$c])) $name = (string) $site[$c];
        $url = (string) ($site['main_url'] ?? $site['domain'] ?? '');
        $aliases = [];
        try {
            $j = $this->db->query('SELECT aliases_json FROM seo_ai_entities WHERE website_id = ? AND user_id = ?', [$websiteId, $userId])[0]['aliases_json'] ?? '[]';
            $aliases = json_decode((string) $j, true) ?: [];
        } catch (Throwable $e) { /* optional */ }
        return ['name' => $name, 'domain' => DataForSeoRankingSource::normalizeHost($url), 'aliases' => $aliases];
    }

    /** مواضيع من صفحات الرحلات في آخر زحف، ثم الكلمات المتابَعة. @return list<string> */
    public function topics(int $websiteId, int $userId, array $brandAliases, int $max = self::MAX_QUESTIONS): array
    {
        $cands = [];
        $crawl = $this->db->query('SELECT crawl_id FROM seo_crawl_pages WHERE website_id = ? AND user_id = ? ORDER BY checked_at DESC, id DESC LIMIT 1', [$websiteId, $userId])[0]['crawl_id'] ?? null;
        if ($crawl) {
            foreach ($this->db->query('SELECT url, title, h1_text FROM seo_crawl_pages WHERE website_id = ? AND user_id = ? AND crawl_id = ? AND status_code = 200 ORDER BY depth, id LIMIT 300', [$websiteId, $userId, $crawl]) as $p) {
                if (!InternalLinkSuggester::isTripUrl((string) $p['url'])) continue;
                $cands[] = (string) ($p['h1_text'] ?: $p['title']);
            }
        }
        foreach ($this->db->query("SELECT keyword FROM tracked_keywords WHERE website_id = ? AND user_id = ? AND keyword <> '' ORDER BY id LIMIT 20", [$websiteId, $userId]) ?: [] as $k) $cands[] = (string) $k['keyword'];
        $out = []; $seen = [];
        foreach ($cands as $c) {
            $c = trim(preg_split('/\s+[|\x{2013}\x{2014}\x{00B7}]\s+|\s-\s/u', trim($c))[0] ?? '');
            $n = AiVisibilityDetector::normalize($c);
            if (mb_strlen($c) < 4 || mb_strlen($c) > 80 || isset($seen[$n]) || preg_match('~https?://|www\.|@~i', $c)) continue;
            if (AiVisibilityDetector::firstMention($c, $brandAliases) !== null) continue;
            $seen[$n] = true; $out[] = $c;
            if (count($out) >= $max) break;
        }
        return $out;
    }

    public function questions(array $topics, string $language, ?int $monthIndex = null): array
    {
        $lang = strtolower(explode('-', $language)[0]);
        $tpl = self::TEMPLATES[$lang] ?? self::TEMPLATES['en'];
        $m = $monthIndex ?? (int) gmdate('n');
        $qs = [];
        foreach (array_values($topics) as $i => $t) $qs[] = sprintf($tpl[($m + $i) % count($tpl)], $t);
        return $qs;
    }

    private function spentThisMonth(): float
    {
        $pdo = $this->db->getConnection();
        $a = 0.0;
        try { $a = (float) $pdo->query("SELECT COALESCE(SUM(IF(cost IS NULL,reserved_cost,cost)),0) FROM seo_ai_calls WHERE created_at>=DATE_FORMAT(UTC_TIMESTAMP(),'%Y-%m-01')")->fetchColumn(); } catch (Throwable $e) { /* table not created yet */ }
        $b = (float) $pdo->query("SELECT COALESCE(SUM(IF(cost IS NULL,reserved_cost,cost)),0) FROM seo_ai_answer_checks WHERE checked_at>=DATE_FORMAT(UTC_TIMESTAMP(),'%Y-%m-01') AND status IN ('pending','complete')")->fetchColumn();
        return $a + $b;
    }

    /** @return array{state:string,checked:int,skipped:int,failed:int,reason:?string} */
    public function run(int $userId, int $websiteId): array
    {
        SeoGrowthSchema::ensureSchema($this->db);
        $res = ['state' => 'not_measured', 'checked' => 0, 'skipped' => 0, 'failed' => 0, 'reason' => null];
        $active = $this->providers();
        if (!$active) return ['reason' => 'no_provider_configured'] + $res;
        $cap = (float) (new SystemSettingsService())->get('geo_monthly_budget_usd', '0');
        if (!is_finite($cap) || $cap <= 0) return ['reason' => 'budget_not_configured'] + $res;
        $site = $this->db->query('SELECT * FROM websites WHERE id = ? AND user_id = ?', [$websiteId, $userId])[0] ?? null;
        if (!$site) return ['reason' => 'website_not_found'] + $res;
        $brand = $this->brand($site, $websiteId, $userId);
        if ($brand['domain'] === '') return ['reason' => 'invalid_site_url'] + $res;
        $aliases = AiVisibilityDetector::aliases($brand['name'], $brand['aliases'], $brand['domain']);
        $topics = $this->topics($websiteId, $userId, $aliases);
        if (!$topics) return ['reason' => 'no_topics'] + $res;
        $market = (new SeoMarketService($this->db))->resolve($websiteId, $userId, 0);
        $questions = $this->questions($topics, (string) $market['language_code']);
        $competitors = $this->db->query('SELECT competitor_name name, competitor_domain domain FROM competitors WHERE website_id = ? AND user_id = ? AND is_active = 1 LIMIT 30', [$websiteId, $userId]) ?: [];
        $evidence = $this->evidence ?? new AiVisibilityEvidence();
        $month = gmdate('Y-m');
        foreach ($active as $provider) {
            foreach ($questions as $q) {
                $hash = hash('sha256', AiVisibilityDetector::normalize($q));
                $id = $this->claim($websiteId, $userId, $month, $provider->name(), $hash, $q);
                if ($id === null) { $res['skipped']++; continue; }
                // الحجز المعلّق اتحسب في spentThisMonth، فبنخصمه قبل ما نقارن
                if (round($this->spentThisMonth(), 6) > round($cap, 6)) {
                    $this->finish($id, 'budget_exhausted', null, null, 0.0);
                    return ['state' => 'budget_exhausted', 'reason' => 'budget_exhausted'] + $res;
                }
                $note = 'AI answer monthly check website:' . $websiteId . ' ' . $provider->name() . ' ' . $month . ' ' . substr($hash, 0, 12);
                if (!PlanUsage::consume($userId, 'ai_visibility', $note)) {
                    $this->finish($id, 'quota_reached', null, null, 0.0);
                    return ['state' => 'quota_reached', 'reason' => 'quota_reached'] + $res;
                }
                $r = $provider->ask($q, $market);
                $analysis = null;
                try {
                    if (!empty($r['available'])) {
                        [$urls] = $evidence->resolveCitations($r['cited_urls'] ?? []);
                        $analysis = AiVisibilityDetector::analyze((string) $r['answer'], $urls, $brand, $competitors);
                    }
                } catch (Throwable $e) { error_log('[AiAnswerMonthlyCheck] ' . $e->getMessage()); $analysis = null; }
                if ($analysis === null) {
                    $this->db->exec("DELETE FROM plan_usage_events WHERE user_id = ? AND feature = 'ai_visibility' AND note = ?", [$userId, $note]);
                    $this->finish($id, 'failed', null, null, 0.0);
                    $res['failed']++;
                    continue;
                }
                $cost = isset($r['cost']) && is_numeric($r['cost']) && $r['cost'] >= 0 ? (float) $r['cost'] : self::CEILING;
                $this->finish($id, 'complete', $analysis, (string) $r['answer'], $cost);
                $res['checked']++;
            }
        }
        $res['state'] = $res['checked'] ? 'measured_sample' : ($res['failed'] ? 'unavailable' : 'already_checked');
        return $res;
    }

    private function claim(int $wid, int $uid, string $month, string $provider, string $hash, string $q): ?int
    {
        $pdo = $this->db->getConnection();
        $s = $pdo->prepare("INSERT IGNORE INTO seo_ai_answer_checks (website_id,user_id,month_key,provider,question_hash,question,status,reserved_cost,checked_at) VALUES (?,?,?,?,?,?, 'pending', ?, UTC_TIMESTAMP())");
        $s->execute([$wid, $uid, $month, $provider, $hash, mb_substr($q, 0, 500), self::CEILING]);
        if ($s->rowCount() === 1) return (int) $pdo->lastInsertId();
        // سبق وتوقف لسبب مؤقت (ميزانية/حصة/فشل): نعيد المحاولة، أما المكتمل أو المعلّق فمايتكررش
        $skippable = "'" . implode("','", self::SKIPPABLE) . "'";
        $s = $pdo->prepare("SELECT id FROM seo_ai_answer_checks WHERE website_id=? AND month_key=? AND provider=? AND question_hash=? AND status IN ($skippable)");
        $s->execute([$wid, $month, $provider, $hash]);
        $id = $s->fetchColumn();
        if (!$id) return null;
        $u = $pdo->prepare("UPDATE seo_ai_answer_checks SET status='pending', reserved_cost=?, checked_at=UTC_TIMESTAMP() WHERE id=? AND status IN ($skippable)");
        $u->execute([self::CEILING, $id]);
        return $u->rowCount() === 1 ? (int) $id : null;
    }

    private function finish(int $id, string $status, ?array $a, ?string $answer, float $cost): void
    {
        $this->db->exec('UPDATE seo_ai_answer_checks SET status=?, mentioned_brand=?, cited_domain=?, competitors_mentioned=?, cited_urls=?, answer_excerpt=?, cost=?, reserved_cost=0, checked_at=UTC_TIMESTAMP() WHERE id=?', [
            $status, $a ? (int) $a['mentioned_brand'] : null, $a ? (int) $a['cited_domain'] : null,
            $a ? json_encode($a['competitors_mentioned'], JSON_UNESCAPED_UNICODE) : null, $a ? json_encode($a['cited_urls'], JSON_UNESCAPED_UNICODE) : null,
            $answer === null ? null : mb_substr($answer, 0, 1500), $cost, $id]);
    }

    /** سطر صحة للكرون/الأدمن: حالة اختبارات الشهر الحالي */
    public static function healthLine(Database $db): string
    {
        try {
            SeoGrowthSchema::ensureSchema($db);
            $rows = $db->query('SELECT status, COUNT(*) n FROM seo_ai_answer_checks WHERE month_key = ? GROUP BY status', [gmdate('Y-m')]);
            $m = array_column($rows, 'n', 'status');
            return sprintf('ai_answer_checks (%s): complete=%d failed=%d budget_exhausted=%d quota_reached=%d', gmdate('Y-m'), $m['complete'] ?? 0, $m['failed'] ?? 0, $m['budget_exhausted'] ?? 0, $m['quota_reached'] ?? 0);
        } catch (Throwable $e) {
            return 'ai_answer_checks: unavailable';
        }
    }

    /** ملخص الشهر للعميل. أرقام فعلية فقط. */
    public static function summary(Database $db, int $userId, int $websiteId, ?string $month = null): array
    {
        SeoGrowthSchema::ensureSchema($db);
        $month ??= gmdate('Y-m');
        $rows = $db->query('SELECT provider, question, status, mentioned_brand, cited_domain, competitors_mentioned, checked_at FROM seo_ai_answer_checks WHERE website_id = ? AND user_id = ? AND month_key = ? ORDER BY id', [$websiteId, $userId, $month]);
        $done = array_values(array_filter($rows, fn($r) => $r['status'] === 'complete'));
        $labels = ['openai' => 'ChatGPT', 'gemini' => 'Gemini', 'perplexity' => 'Perplexity', 'claude' => 'Claude'];
        $mentioned = count(array_filter($done, fn($r) => (int) $r['mentioned_brand'] === 1));
        $cited = count(array_filter($done, fn($r) => (int) $r['cited_domain'] === 1));
        $per = [];
        foreach ($done as $r) {
            $p = $r['provider'];
            $per[$p] ??= ['provider' => $p, 'label' => $labels[$p] ?? $p, 'answers' => 0, 'mentioned' => 0, 'cited' => 0];
            $per[$p]['answers']++; $per[$p]['mentioned'] += (int) $r['mentioned_brand']; $per[$p]['cited'] += (int) $r['cited_domain'];
        }
        $blocked = null;
        foreach ($rows as $r) if (in_array($r['status'], ['budget_exhausted', 'quota_reached'], true)) $blocked = $r['status'];
        $questions = [];
        foreach ($done as $r) {
            $questions[$r['question']][] = ['provider' => $labels[$r['provider']] ?? $r['provider'], 'mentioned' => (int) $r['mentioned_brand'] === 1, 'cited' => (int) $r['cited_domain'] === 1,
                'competitors' => array_values(array_filter(array_map(fn($c) => $c['name'] ?? null, json_decode((string) $r['competitors_mentioned'], true) ?: [])))];
        }
        $out = ['month' => $month, 'state' => $done ? 'measured_sample' : ($rows ? 'incomplete' : 'not_measured'), 'answers' => count($done), 'mentioned' => $mentioned, 'cited' => $cited,
            'providers' => array_values($per), 'questions' => array_map(fn($q, $v) => ['question' => $q, 'results' => $v], array_keys($questions), array_values($questions)), 'blocked_reason' => $blocked];
        $out['summary_ar'] = self::summaryAr($out);
        return $out;
    }

    private static function summaryAr(array $s): string
    {
        if ($s['state'] === 'not_measured') return 'لسه ماتعملش اختبار الشهر ده. الاختبار بيتعمل تلقائيًا مرة في الشهر لو الموقع فيه رحلات أو كلمات متابَعة وحصة الباقة متاحة.';
        if ($s['state'] === 'incomplete') return $s['blocked_reason'] === 'budget_exhausted'
            ? 'الاختبار اتأجل لأن ميزانية القياس الشهرية خلصت؛ هيتكرر تلقائيًا لما تتجدد.'
            : ($s['blocked_reason'] === 'quota_reached' ? 'الاختبار وقف لأن حصة قياس الذكاء الاصطناعي في باقتك خلصت في الفترة دي.' : 'الاختبار ماكملش لسبب فني؛ هيتعاد تلقائيًا.');
        $t = 'سألنا ' . count($s['questions']) . ' أسئلة شبه أسئلة المسافرين على ' . count($s['providers']) . ' مساعد ذكاء اصطناعي (' . $s['answers'] . ' إجابة). ';
        $t .= $s['mentioned'] ? 'اسم شركتك ظهر في ' . $s['mentioned'] . ' من ' . $s['answers'] . ' إجابة' : 'اسم شركتك ماظهرش في أي إجابة';
        $t .= $s['cited'] ? '، وموقعك اتذكر كمصدر في ' . $s['cited'] . '.' : '، وموقعك ماتذكرش كمصدر.';
        return $t . ' ده اختبار على عينة صغيرة من الأسئلة مش تقييم نهائي، والإجابات بتتغير من وقت للتاني.';
    }
}
