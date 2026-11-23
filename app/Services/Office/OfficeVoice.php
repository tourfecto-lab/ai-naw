<?php

/** تطبيع النص العربي (مصري عامي) لمطابقة نوايا الشات: تشكيل، همزات، تاء مربوطة، أرقام هندية/فارسية، تطويل، ترقيم. */
class OfficeText
{
    public static function normalize(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $s) ?? $s;
        $s = strtr($s, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و', '؟' => '?', '،' => ',',
        ]);
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }
}

/**
 * المكتب - الصوت. المستوى 1 (افتراضي، مجاني): Web Speech API في المتصفح بس (الصوت مابيترفعش لسيرفرنا ومابيتخزّنش؛ بيتخزّن النص بس كنص شات).
 * هنا الجزء السيرفر: تحويل الرد لنص منطوق مختصر (spoken_reply) + بوابة المستوى 2 المدفوع (office_voice_premium=0 افتراضيًا) عبر CostGuard مزوّد office_voice (سقف شهري 5$).
 * مفيش عميل TTS/STT جاهز في المنصة (VoiceAgent خاص بالمكالمات)، فالمستوى 2 بيستنى مزوّد: OfficeVoice::$premiumProvider.
 */
class OfficeVoice
{
    public const PROVIDER = 'office_voice';
    public const COST_PER_CHAR = 0.000016;
    public const MAX_SPOKEN = 320;

    /** @var callable|null fn(string $text, string $voice): ?string (مسار ملف/URL صوتي) */
    public static $premiumProvider = null;

    public static function spoken(string $reply): string
    {
        $t = preg_replace('~https?://\S+~u', 'الرابط', $reply) ?? $reply;
        $t = preg_replace('/[*_`#>|~\[\]{}]+/u', ' ', $t) ?? $t;
        $t = preg_replace('/^[\s•\-–—·]+/mu', '', $t) ?? $t;
        $t = preg_replace('/(\d)[,٬](\d{3})/u', '$1$2', $t) ?? $t;
        $t = str_replace(['%', '$', '#'], [' في المية', ' دولار', ' رقم '], $t);
        $t = preg_replace('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}\x{FE0F}]/u', '', $t) ?? $t;
        $t = trim(preg_replace('/\s*\R+\s*/u', '. ', $t) ?? $t);
        $t = trim(preg_replace('/\s+/u', ' ', $t) ?? $t);
        if (mb_strlen($t) > self::MAX_SPOKEN) {
            $cut = mb_substr($t, 0, self::MAX_SPOKEN);
            $p = max((int) mb_strrpos($cut, '.'), (int) mb_strrpos($cut, '؟'), (int) mb_strrpos($cut, '?'));
            $t = ($p > 80 ? mb_substr($cut, 0, $p + 1) : rtrim($cut, " ,.،") . '…') . ' والباقي مكتوب قدامك.';
        }
        return $t;
    }

    public static function premiumEnabled(): bool
    {
        try {
            return trim((new SystemSettingsService())->get('office_voice_premium', '0')) === '1';
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function estimate(string $text): float
    {
        return round(mb_strlen($text) * self::COST_PER_CHAR, 6);
    }

    /** @return array{allowed:bool,reason:string,estimate:float} */
    public static function premiumGate(string $text): array
    {
        $est = self::estimate($text);
        if (!self::premiumEnabled()) {
            return ['allowed' => false, 'reason' => 'الصوت المتقدّم مقفول (office_voice_premium=0): استخدم صوت المتصفح المجاني.', 'estimate' => $est];
        }
        $g = CostGuard::check(self::PROVIDER, $est);
        if (empty($g['allowed'])) {
            return ['allowed' => false, 'reason' => (string) ($g['message'] ?? 'سقف الصوت الشهري خلص'), 'estimate' => $est];
        }
        return ['allowed' => true, 'reason' => '', 'estimate' => $est];
    }

    /** @return array{ok:bool,message:string,audio?:string,estimate:float} */
    public static function premiumSpeak(string $text, string $voice = 'ar-EG'): array
    {
        $text = mb_substr(trim($text), 0, 600);
        $g = self::premiumGate($text);
        if (!$g['allowed']) {
            return ['ok' => false, 'message' => $g['reason'], 'estimate' => $g['estimate']];
        }
        if (!self::$premiumProvider) {
            return ['ok' => false, 'message' => 'مفيش مزوّد صوت متقدّم متظبّط على المنصة. صوت المتصفح شغّال.', 'estimate' => $g['estimate']];
        }
        $audio = (self::$premiumProvider)($text, $voice);
        if (!$audio) {
            return ['ok' => false, 'message' => 'المزوّد ماردّش', 'estimate' => $g['estimate']];
        }
        CostLedger::record(self::PROVIDER, 'office_tts', $g['estimate'], mb_strlen($text));
        return ['ok' => true, 'message' => 'تم', 'audio' => (string) $audio, 'estimate' => $g['estimate']];
    }
}

/** سياسات المالك الدائمة (ذاكرة سكرتيرته) وبتتطبّق على الإجراءات الخارجية: مثلًا "متبعتش إيميلات الجمعة" و"الحد اليومي 20". */
class OfficePolicies
{
    /** @return string[] */
    public static function all(): array
    {
        return OfficeAgentMemory::recent('secretary', 30, 'policy');
    }

    public static function add(string $text): bool
    {
        $text = trim(mb_substr($text, 0, 300));
        return $text !== '' && OfficeAgentMemory::add('secretary', 'policy', $text);
    }

    /** يمنع الإجراءات الخارجية يوم الجمعة لو فيه سياسة بكده. @return ?string سبب المنع */
    public static function blocksOutbound(?int $now = null): ?string
    {
        $now = $now ?? OfficeStore::now();
        foreach (self::all() as $p) {
            $n = OfficeText::normalize($p);
            if (preg_match('/متبعت|ممنوع|بلاش|وقف/u', $n) && preg_match('/(ايميل|رسايل|رسائل|تواصل)/u', $n) && preg_match('/جمعه/u', $n) && (int) date('w', $now) === 5) {
                return 'سياسة المالك: مفيش رسايل أو إيميلات يوم الجمعة.';
            }
        }
        return null;
    }

    /** الحد اليومي المطلوب من المالك للدفعات (أصغر قيمة) أو null */
    public static function dailyLimit(): ?int
    {
        $lim = null;
        foreach (self::all() as $p) {
            if (preg_match('/(الحد اليومي|حد يومي|دفعه|دفعة)\D{0,10}(\d{1,4})/u', OfficeText::normalize($p), $m)) {
                $lim = $lim === null ? (int) $m[2] : min($lim, (int) $m[2]);
            }
        }
        return $lim;
    }
}

/** سكرتيرة المالك: ملخص الصباح، التذكيرات، وتوجيه الطلبات للموظفين. */
class OfficeSecretaryDesk
{
    /** @return array{text:string,spoken:string,decisions:int} */
    public static function briefing(): array
    {
        $since = date('Y-m-d H:i:s', OfficeStore::now() - 12 * 3600);
        $users = (int) OfficeStore::value("SELECT COUNT(*) FROM users WHERE role NOT IN ('admin','super_admin') AND created_at >= ?", [$since]);
        $trials = (int) OfficeStore::value('SELECT COUNT(*) FROM subscriptions WHERE trial_ends_at IS NOT NULL AND created_at >= ?', [$since]);
        $paid = (int) OfficeStore::value("SELECT COUNT(*) FROM subscriptions WHERE status = 'active' AND COALESCE(price,0) > 0 AND created_at >= ?", [$since]);
        $in = (float) OfficeStore::value("SELECT COALESCE(SUM(amount),0) FROM invoices WHERE status = 'paid' AND paid_at >= ?", [$since]);
        $pending = (float) OfficeStore::value("SELECT COALESCE(SUM(amount),0) FROM invoices WHERE status = 'pending'");
        $tickets = OfficeDevQueue::shippedSince(43200);
        $high = (int) OfficeStore::value("SELECT COUNT(*) FROM office_dev_tickets WHERE status IN ('new','triaged','in_progress') AND severity IN ('critical','high')");
        $m = OfficeReport::morning();
        $due = OfficeStore::rows("SELECT title FROM office_tasks WHERE employee_key = 'secretary' AND status = 'new' AND due_at IS NOT NULL AND due_at <= ? ORDER BY due_at LIMIT 5", [date('Y-m-d 23:59:59', OfficeStore::now())]);
        $lines = ['صباح الخير يا فندم. ملخص آخر 12 ساعة:'];
        $lines[] = "• ناس جديدة: {$users} تسجيل، {$trials} تجربة، {$paid} اشتراك مدفوع.";
        $lines[] = '• الفلوس: دخل ' . number_format($in, 2) . '، ومعلق ' . number_format($pending, 2) . '.';
        $lines[] = '• الهندسة: ' . count($tickets) . ' تغيير اتشحن، و' . $high . ' مشكلة كبيرة مفتوحة.';
        $d = $m['decisions'];
        $lines[] = '• قرارات مستنياك (' . count($d) . ($m['decisions_total'] > count($d) ? ' من ' . $m['decisions_total'] : '') . '):';
        foreach ($d as $x) {
            $lines[] = '   - ' . $x['title'] . ' (' . $x['employee'] . ')';
        }
        if ($due) {
            $lines[] = '• تذكيرات النهارده: ' . implode('، ', array_column($due, 'title')) . '.';
        }
        $text = implode("\n", $lines);
        return ['text' => $text, 'spoken' => OfficeVoice::spoken($text), 'decisions' => count($d)];
    }

    /** يلاقي موظف من اسمه أو كلمة من وظيفته. */
    public static function findEmployee(string $q): ?string
    {
        $n = OfficeText::normalize($q);
        $alias = ['سيو' => 'seo', 'seo' => 'seo', 'مبيعات' => 'sales', 'دعم' => 'support', 'خدمه العملاء' => 'support', 'محاسب' => 'accountant', 'محتوي' => 'content', 'محتوى' => 'content', 'سوشيال' => 'social', 'اعلانات' => 'ads', 'حجوزات' => 'bookings', 'امان' => 'security', 'جوده' => 'qa_lead', 'مهندس' => 'eng_manager', 'نمو' => 'growth_head', 'موارد' => 'hr'];
        foreach (OfficeStaff::all() as $k => $e) {
            if (mb_strpos($n, OfficeText::normalize($e['name'])) !== false) {
                return $k;
            }
        }
        foreach ($alias as $w => $k) {
            if (mb_strpos($n, OfficeText::normalize($w)) !== false) {
                return $k;
            }
        }
        return null;
    }

    public static function remind(string $text, ?int $dueTs = null): int
    {
        $now = date('Y-m-d H:i:s', OfficeStore::now());
        $due = date('Y-m-d H:i:s', $dueTs ?? strtotime(date('Y-m-d', OfficeStore::now() + 86400) . ' 09:00:00'));
        return (int) Database::getInstance()->query(
            'INSERT IGNORE INTO office_tasks (employee_key, dedupe_key, title, why, evidence, status, priority, due_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
            ['secretary', mb_substr('secretary|remind:' . sha1($text . $due), 0, 190), mb_substr('ذكّرني: ' . $text, 0, 255), 'تذكير طلبه المالك', json_encode(['items' => ['من' => 'المالك']], JSON_UNESCAPED_UNICODE), 'new', 2, $due, $now, $now]
        );
    }

    /** يوجّه طلب المالك لموظف: مهمة عاجلة باسم المالك. */
    public static function dispatch(string $employee, string $text, int $actorId): int
    {
        $now = date('Y-m-d H:i:s', OfficeStore::now());
        $id = (int) Database::getInstance()->query(
            'INSERT IGNORE INTO office_tasks (employee_key, dedupe_key, title, why, evidence, status, priority, due_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$employee, mb_substr($employee . '|owner-req:' . sha1($text . date('Y-m-d', OfficeStore::now())), 0, 190), mb_substr('طلب من المالك: ' . $text, 0, 255), 'المالك طلب ده عن طريق السكرتيرة. هتلاقيه في تقرير الصباح لما يتقفل.', json_encode(['items' => ['من' => 'المالك']], JSON_UNESCAPED_UNICODE), 'new', 1, date('Y-m-d H:i:s', OfficeStore::now() + 86400), $now, $now]
        );
        if ($id > 0) {
            OfficeTaskEngine::log($id, $actorId, 'created', 'طلب مالك عبر السكرتيرة');
        }
        return $id;
    }
}
