<?php

/**
 * المكتب: مسودات الذكاء الاصطناعي (رد على تذكرة/عميل مهتم). اختيارية 100%: الموظفين بيشتغلوا من غير ولا نداء AI،
 * والمسودة بتتطلب ضغطة من الأدمن. بتعدّي على CostGuard (وبتتخطّى لو ميزانية AI خلصت أو المزوّد موقوف) والتكلفة بتتسجّل في CostLedger
 * تحت feature = office_draft (GeminiClient هو اللي بيسجّل الاستهلاك الفعلي).
 */
class OfficeAi
{
    /** @var callable|null للاختبارات: fn(string $prompt): ?string */
    public static $generator = null;

    public const EST_COST = 0.01;

    /**
     * نداء AI واحد مركزي لكل المكتب (مسودات، شات، اجتماعات): مقفول افتراضيًا، وبيعدّي على OfficeCost::gate (CostGuard + سقف يومي)،
     * والتكلفة التقديرية بتتسجّل تحت مزوّد office_ai في CostLedger.
     * @return array{skipped:bool,reason:string,text:string}
     */
    public static function call(string $prompt, string $feature): array
    {
        $gate = OfficeCost::gate(self::EST_COST, in_array($feature, ['office_chat', 'office_meeting'], true));
        if (!$gate['allowed']) {
            return ['skipped' => true, 'reason' => $gate['reason'], 'text' => ''];
        }
        try {
            $text = self::$generator
                ? (self::$generator)($prompt)
                : CostLedger::withContext(['feature' => $feature], static function () use ($prompt, $feature) {
                    $r = AiText::generate($prompt, [
                        'task' => $feature,
                        'maxOutputTokens' => $feature === 'office_meeting' ? 2400 : ($feature === 'office_chat' ? 1300 : 500),
                        'temperature' => $feature === 'office_meeting' ? 0.45 : ($feature === 'office_chat' ? 0.65 : 0.5),
                    ]);
                    return !empty($r['success']) ? (string) $r['data'] : null;
                });
        } catch (Throwable $e) {
            $text = null;
        }
        $text = trim((string) $text);
        if ($text !== '') {
            CostLedger::record(OfficeCost::PROVIDER, $feature, self::EST_COST, 1);
        }
        return ['skipped' => false, 'reason' => '', 'text' => $text];
    }

    /**
     * @return array{ok:bool,skipped?:bool,message:string,draft?:string}
     */
    public static function draft(int $taskId, int $actorId): array
    {
        $t = OfficeTaskEngine::get($taskId);
        if (!$t || empty($t['ai_hint']['kind'])) {
            return ['ok' => false, 'message' => 'المهمة دي مفيهاش مسودة AI'];
        }
        $prompt = self::prompt($t);
        if ($prompt === null) {
            return ['ok' => false, 'message' => 'مفيش بيانات كفاية لكتابة مسودة'];
        }
        $call = self::call($prompt, 'office_draft');
        if ($call['skipped']) {
            OfficeTaskEngine::log($taskId, $actorId, 'ai_skipped', $call['reason']);
            return ['ok' => false, 'skipped' => true, 'message' => 'اتخطّينا المسودة: ' . $call['reason']];
        }
        $text = $call['text'];
        $text = trim((string) $text);
        if ($text === '') {
            OfficeTaskEngine::log($taskId, $actorId, 'ai_failed', 'المزوّد ماردّش');
            return ['ok' => false, 'message' => 'الذكاء الاصطناعي ماردّش دلوقتي، جرّب بعدين أو اكتب الرد بنفسك'];
        }
        $text = mb_substr($text, 0, 3000);
        Database::getInstance()->query('UPDATE office_tasks SET ai_draft = ?, updated_at = NOW() WHERE id = ?', [$text, $taskId]);
        OfficeTaskEngine::log($taskId, $actorId, 'ai_draft', 'اتكتبت مسودة (مراجعتك قبل أي إرسال)');
        return ['ok' => true, 'message' => 'المسودة جاهزة. راجعها وانسخها: المكتب مابيبعتش أي رد لوحده.', 'draft' => $text];
    }

    /** @param array<string,mixed> $t */
    private static function prompt(array $t): ?string
    {
        $hint = $t['ai_hint'];
        if (($hint['kind'] ?? '') === 'ticket_reply') {
            $tk = OfficeStore::one('SELECT subject, category FROM support_tickets WHERE id = ?', [(int) ($hint['ticket_id'] ?? 0)]);
            $msg = OfficeStore::one("SELECT body FROM support_ticket_messages WHERE ticket_id = ? AND author_type = 'customer' ORDER BY id DESC LIMIT 1", [(int) ($hint['ticket_id'] ?? 0)]);
            if (!$tk || !$msg) {
                return null;
            }
            return 'اكتب رد قصير ودود بالعربي المصري من فريق دعم Tourfecto على رسالة العميل دي. لا تعد بأي حاجة غير مؤكدة ولا تخترع مميزات. '
                . 'الموضوع: ' . mb_substr((string) $tk['subject'], 0, 150) . "\nرسالة العميل: " . mb_substr((string) $msg['body'], 0, 1200);
        }
        if (($hint['kind'] ?? '') === 'lead_reply') {
            $l = OfficeStore::one('SELECT company, category, city, status FROM platform_leads WHERE id = ?', [(int) ($hint['lead_id'] ?? 0)]);
            if (!$l) {
                return null;
            }
            return 'اكتب رسالة متابعة قصيرة (3 جمل) بالعربي لشركة سياحة ردّت على عرض Tourfecto. الشركة: ' . mb_substr((string) $l['company'], 0, 100)
                . ' | النشاط: ' . mb_substr((string) $l['category'], 0, 80) . ' | المدينة: ' . mb_substr((string) $l['city'], 0, 60) . '. من غير وعود بأرقام، واقترح مكالمة قصيرة.';
        }
        return null;
    }
}
