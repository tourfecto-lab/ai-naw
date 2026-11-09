<?php

/**
 * Tourfecto - العقل الاستراتيجي: جاهزية الطيار الآلي للسيو (قراءة بس)
 *
 * تشغيل الطيار الآلي بيحتاج من صاحب الشركة تأكيد صحة بيانات الشركة واختيار ميزانية (عدد الفحوصات، وحد سعر الفحص،
 * وحدود المحفظة)، وبعدين تفعيل بعرض سعر. ده تأكيد منه هو، فالعقل مايعملوش بدالُه ولا يختار أرقام صرف.
 * الشغل هنا: يقول للعميل واقف عند أنهي خطوة بالظبط، وإيه اللي باقته بتسمح بيه، وتروح لأنهي صفحة. مفيش كتابة في أي جدول.
 *
 * الخطوات بالترتيب: profile (ملف الشركة مؤكد) ← configure (إعداد السيو) ← activate (تفعيل) ← on (شغال).
 */
final class BrainSeoReadiness
{
    private Database $db;
    /** @var callable|null للاختبارات: fn(): bool — هل الـ worker شغال */
    private $worker;
    /** @var callable|null للاختبارات: fn(int $uid, int $wid): ?array — ملف الشركة */
    private $profile;
    /** @var callable|null للاختبارات: fn(int $uid): array — حدود الباقة */
    private $limits;

    public function __construct(?Database $db = null, ?callable $worker = null, ?callable $profile = null, ?callable $limits = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->worker = $worker;
        $this->profile = $profile;
        $this->limits = $limits;
    }

    /** @return array<string,mixed> */
    public function check(int $uid, int $wid): array
    {
        $site = $this->db->query('SELECT id FROM websites WHERE id = ? AND user_id = ? LIMIT 1', [$wid, $uid])[0] ?? null;
        if (!$site) throw new InvalidArgumentException('Website not found');

        $profile = null;
        try {
            $profile = $this->profile ? call_user_func($this->profile, $uid, $wid) : (new BusinessHubService($this->db))->profile($uid, $wid);
        } catch (Throwable $e) {
            $profile = null;
        }
        $confirmed = is_array($profile) && !empty($profile['facts']) && empty($profile['needs_reconfirmation']);

        $cfg = null;
        try {
            $cfg = $this->db->query('SELECT status, policy_json FROM seo_expert_sites WHERE website_id = ? AND user_id = ? LIMIT 1', [$wid, $uid])[0] ?? null;
        } catch (Throwable $e) {
            $cfg = null;
        }
        $policy = $cfg ? (json_decode((string) $cfg['policy_json'], true) ?: []) : [];
        $status = $cfg ? (string) $cfg['status'] : null;
        $on = $cfg && $status === 'active' && !empty($policy['autopilot']);

        if ($on) $next = 'on';
        elseif (!$confirmed) $next = 'profile';
        elseif (!$cfg) $next = 'configure';
        else $next = 'activate';

        $limits = ['cycles' => null, 'pages' => null];
        try {
            $l = $this->limits ? call_user_func($this->limits, $uid) : SeoPlanLimits::forUser($uid, $this->db);
            $limits = ['cycles' => $l['cycles'] ?? null, 'pages' => $l['pages'] ?? null];
        } catch (Throwable $e) {
        }
        $worker = false;
        try {
            $worker = $this->worker ? (bool) call_user_func($this->worker) : SeoExpertService::worker();
        } catch (Throwable $e) {
        }

        return [
            'action' => 'seo_readiness', 'publishes' => false, 'ai_calls_max' => 0, 'read_only' => true,
            'next_step' => $next,
            'profile_confirmed' => $confirmed,
            'configured' => (bool) $cfg,
            'status' => $status,
            'autopilot_on' => $on,
            'plan_cycles_per_month' => $limits['cycles'],
            'plan_pages_per_check' => $limits['pages'],
            'worker_ready' => $worker,
            'review_url' => $next === 'profile' ? '/business-hub' : '/seo-expert',
            'will_draft' => 0, 'without_draft' => 0, 'ready_drafts' => 0, 'not_on_google' => 0,
        ];
    }
}
