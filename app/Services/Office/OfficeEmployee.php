<?php

/**
 * المكتب: الأساس لأي موظف. الموظف بيقرا بيانات المنصة (قراءة بس) ويرجّع "مهام مرشّحة" من غير ما يكتب أي حاجة:
 * الكتابة الوحيدة هي إن OfficeTaskEngine يسجّل المهمة. أي إجراء فعلي بيعدّي على OfficeActions (خدمات موجودة) بعد موافقة الأدمن.
 *
 * كل موظف لازم يشتغل بدون أي استدعاء ذكاء اصطناعي (قواعد بس). مسودات الـ AI اختيارية وبتتطلب ضغطة من الأدمن (OfficeAi).
 *
 * لإضافة موظف جديد: docs/ops/OFFICE_AR.md
 *
 * شكل المهمة المرشّحة (candidate):
 *   key       مفتاح منع التكرار (من غير اسم الموظف؛ المحرك بيضيفه). ضيف تاريخ/أسبوع لو المشكلة المفروض تتكرر.
 *   title     عنوان قصير بالعربي
 *   why       ليه المهمة دي (جملة بأرقام حقيقية)
 *   evidence  مصفوفة [تسمية => قيمة] أو روابط
 *   action    ['type' => اسم من OfficeActions::catalog(), 'payload' => []] أو null
 *   link      صفحة الأدمن اللي فيها الشغل
 *   priority  1 عاجل، 2 عادي، 3 ممكن يستنى
 *   due_hours المهلة بالساعات (اختياري)
 */
abstract class OfficeEmployee
{
    /** @var string */
    protected $key = '';

    public function __construct(string $key = '')
    {
        $this->key = $key;
    }

    /** @return array<int,array<string,mixed>> */
    abstract public function generate(): array;

    /**
     * true = المهام دي مبنية على حالة بتتفحص كل دورة (فحص صحة، عدّاد قاعدة): لو الحالة رجعت سليمة المحرك بيقفل المهمة المفتوحة لوحده
     * بدل ما تفضل متأخرة في اللوحة. مفتاح المهمة لازم ينتهي بـ ":" + تاريخ/أسبوع/شهر (bucket).
     */
    public function resolvesStale(): bool
    {
        return false;
    }

    protected function bucket(string $period): string
    {
        $now = OfficeStore::now();
        switch ($period) {
            case 'week':
                return date('o-\WW', $now);
            case 'month':
                return date('Y-m', $now);
            default:
                return date('Y-m-d', $now);
        }
    }

    /** عملاء حقيقيين: مش أدمن ولا حساب فرعي ولا محذوف */
    protected const CUSTOMER = "u.deleted_at IS NULL AND u.role NOT IN ('admin','super_admin') AND (u.owner_user_id IS NULL OR u.owner_user_id = 0)";

    protected function names(array $rows, string $col, int $max = 6): string
    {
        $out = [];
        foreach (array_slice($rows, 0, $max) as $r) {
            $v = trim((string) ($r[$col] ?? ''));
            if ($v !== '') {
                $out[] = $v;
            }
        }
        $more = count($rows) - count($out);
        return implode('، ', $out) . ($more > 0 ? ' وغيرهم' : '');
    }
}
