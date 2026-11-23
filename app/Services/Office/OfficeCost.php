<?php

/**
 * المكتب: ضوابط التكلفة. الذكاء الاصطناعي مقفول افتراضيًا (office_ai_enabled = 0) والمكتب كله بيشتغل قواعد بس.
 * لما المالك يفتحه: كل نداء بيعدّي على CostGuard (مزوّد office_ai: ميزانية شهرية افتراضية 15$ من cost_budget_office_ai) + سقف يومي ناعم
 * (office_ai_daily_cap افتراضي 0.50$)، ومتخطّى بهدوء لو اتمنع. المكتب مابينادي أي API مدفوع تاني (مفيش Places ولا إعلانات ولا SMS).
 */
class OfficeCost
{
    public const PROVIDER = 'office_ai';
    public const DEFAULT_DAILY_CAP = 0.50;

    private static function settings(): SystemSettingsService
    {
        return new SystemSettingsService();
    }

    public static function aiEnabled(): bool
    {
        try {
            return trim(self::settings()->get('office_ai_enabled', '0')) === '1';
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function setAiEnabled(bool $on): void
    {
        self::settings()->set('office_ai_enabled', $on ? '1' : '0');
        if (class_exists('CostGuard')) {
            CostGuard::resetCache();
        }
    }

    /** Free-form conversation is separate from autonomous agents: explicitly opt in, never starts background cycles. */
    public static function chatEnabled(): bool
    {
        try {
            return trim((string) self::settings()->get('office_chat_ai_enabled', '0')) === '1';
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function setChatEnabled(bool $on): void
    {
        self::settings()->set('office_chat_ai_enabled', $on ? '1' : '0');
        if (class_exists('CostGuard')) {
            CostGuard::resetCache();
        }
    }

    public static function dailyCap(): float
    {
        try {
            $v = trim(self::settings()->get('office_ai_daily_cap', ''));
        } catch (Throwable $e) {
            $v = '';
        }
        return is_numeric($v) && (float) $v > 0 ? round((float) $v, 2) : self::DEFAULT_DAILY_CAP;
    }

    public static function spendToday(): float
    {
        return (float) OfficeStore::value('SELECT COALESCE(SUM(cost_usd),0) FROM cost_ledger WHERE provider = ? AND created_at >= ?', [self::PROVIDER, gmdate('Y-m-d 00:00:00', CostLedger::now())], 0.0);
    }

    public static function spendMonth(): float
    {
        return (float) (CostLedger::monthByProvider()[self::PROVIDER] ?? 0.0);
    }

    /** @return array{allowed:bool,reason:string} */
    public static function gate(float $estimate, bool $forChat = false): array
    {
        if ($forChat && !self::chatEnabled()) {
            return ['allowed' => false, 'reason' => 'المحادثة الذكية مقفولة: فعّلها من نافذة الموظف.'];
        }
        if (!$forChat && !self::aiEnabled()) {
            return ['allowed' => false, 'reason' => 'الذكاء الاصطناعي في المكتب مقفول (office_ai_enabled=0): الموظفين بيشتغلوا قواعد بس.'];
        }
        if (self::spendToday() + $estimate > self::dailyCap()) {
            return ['allowed' => false, 'reason' => 'وصلنا للسقف اليومي لذكاء المكتب (' . number_format(self::dailyCap(), 2) . '$).'];
        }
        foreach ([self::PROVIDER, 'gemini'] as $p) {
            $g = CostGuard::check($p, $estimate);
            if (empty($g['allowed'])) {
                return ['allowed' => false, 'reason' => (string) ($g['message'] ?? 'ميزانية الذكاء الاصطناعي خلصت')];
            }
        }
        return ['allowed' => true, 'reason' => ''];
    }

    /** لوحة التكلفة: AI النهارده/الشهر، البريد مقابل الميزانية، ومدفوعات تانية = 0 */
    public static function overview(): array
    {
        $mail = ['normal_day_used' => null, 'normal_day_budget' => null];
        try {
            if (class_exists('MailPolicy')) {
                $b = MailPolicy::budgets();
                $mail['normal_day_budget'] = (int) ($b['normal']['day'] ?? 0);
                $mail['normal_day_used'] = (int) OfficeStore::value("SELECT COUNT(*) FROM mail_log WHERE status = 'sent' AND created_at >= ?", [date('Y-m-d 00:00:00')]);
            }
        } catch (Throwable $e) {
        }
        return [
            'ai_enabled' => self::aiEnabled(), 'chat_enabled' => self::chatEnabled(),
            'ai_today' => round(self::spendToday(), 4), 'ai_daily_cap' => self::dailyCap(),
            'ai_month' => round(self::spendMonth(), 4), 'ai_month_budget' => (float) CostGuard::budget(self::PROVIDER),
            'emails_sent_today' => $mail['normal_day_used'], 'emails_day_budget' => $mail['normal_day_budget'],
            'other_paid_calls' => 0,
        ];
    }
}
