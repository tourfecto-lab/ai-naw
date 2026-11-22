<?php

/** المحاسب: اشتراكات متأخرة، فواتير معلقة/فاشلة، وتكلفة المنصة مقابل الميزانية. قراءة فقط (مفيش تحصيل ولا استرداد من المكتب). */
class OfficeAccountant extends OfficeEmployee
{
    /** @var callable|null للاختبارات: يرجّع نفس شكل CostReport::overview() */
    public static $costProvider = null;

    public function generate(): array
    {
        $out = [];
        $due = OfficeStore::rows(
            "SELECT s.id, s.user_id, s.price, s.currency, s.current_period_end, COALESCE(NULLIF(u.company_name,''), u.email) AS label
               FROM subscriptions s JOIN users u ON u.id = s.user_id
              WHERE s.status = 'past_due' AND u.deleted_at IS NULL ORDER BY s.current_period_end ASC LIMIT 20"
        );
        foreach ($due as $s) {
            $out[] = [
                'key' => 'past-due:' . (int) $s['id'] . ':' . $this->bucket('week'),
                'title' => 'اشتراك ' . mb_substr((string) $s['label'], 0, 60) . ' متأخر في الدفع',
                'why' => 'الاشتراك في فترة السماح (past_due). لو الدفع ما اتصلحش هيتوقف تلقائيًا، والتواصل المبكر بيحافظ على العميل.',
                'evidence' => ['العميل' => (string) $s['label'], 'المبلغ' => trim((string) $s['price'] . ' ' . (string) $s['currency']), 'آخر فترة' => (string) ($s['current_period_end'] ?? '-')],
                'action' => null,
                'link' => '/admin/billing-ops',
                'priority' => 1,
                'due_hours' => 48,
            ];
        }

        $unpaid = OfficeStore::rows(
            "SELECT id, user_id, invoice_number, amount, currency, due_date FROM invoices
              WHERE status = 'pending' AND due_date IS NOT NULL AND due_date < DATE_SUB(CURDATE(), INTERVAL 3 DAY) ORDER BY due_date ASC LIMIT 30"
        );
        if ($unpaid) {
            $sum = 0.0;
            foreach ($unpaid as $i) {
                $sum += (float) $i['amount'];
            }
            $out[] = [
                'key' => 'unpaid-invoices:' . $this->bucket('week'),
                'title' => count($unpaid) . ' فاتورة معلقة عدّى ميعادها بأكتر من 3 أيام',
                'why' => 'إجمالي المعلق ' . number_format($sum, 2) . ' (بعملات مختلفة ممكن). الأقدم: ' . (string) $unpaid[0]['invoice_number'] . '.',
                'evidence' => ['العدد' => count($unpaid), 'أقدم فاتورة' => (string) $unpaid[0]['invoice_number'], 'ميعادها' => (string) $unpaid[0]['due_date']],
                'action' => null,
                'link' => '/admin/billing-ops',
                'priority' => 2,
                'due_hours' => 72,
            ];
        }

        $failed = (int) OfficeStore::value("SELECT COUNT(*) FROM invoices WHERE status = 'failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)");
        if ($failed > 0) {
            $out[] = [
                'key' => 'failed-invoices:' . $this->bucket('week'),
                'title' => $failed . ' عملية دفع فشلت آخر 7 أيام',
                'why' => 'كل دفعة فاشلة عميل ممكن يضيع. راجع السبب (كارت، بوابة، عملة) وكلّم أصحابها.',
                'evidence' => ['فاشلة آخر 7 أيام' => $failed],
                'action' => null,
                'link' => '/admin/billing-ops',
                'priority' => $failed >= 3 ? 1 : 2,
                'due_hours' => 48,
            ];
        }

        $cost = $this->cost();
        if ($cost) {
            $budget = (float) ($cost['global']['budget'] ?? 0);
            $pct = $cost['global']['pct'] ?? null;
            $projected = (float) ($cost['projected'] ?? 0);
            $stopped = $cost['stopped_providers'] ?? [];
            if (($pct !== null && $pct >= 80) || ($budget > 0 && $projected > $budget) || $stopped) {
                $out[] = [
                    'key' => 'cost-vs-budget:' . $this->bucket('week'),
                    'title' => 'تكلفة المنصة ' . ($pct !== null ? $pct . '% من' : 'قريبة من') . ' ميزانية الشهر',
                    'why' => 'المصروف الشهر ده ' . number_format((float) ($cost['total'] ?? 0), 2) . '$ والتوقع لآخر الشهر ' . number_format($projected, 2) . '$ مقابل ميزانية ' . number_format($budget, 2) . '$.'
                        . ($stopped ? ' موقوف: ' . implode('، ', $stopped) . '.' : ''),
                    'evidence' => ['المصروف' => (float) ($cost['total'] ?? 0), 'التوقع' => $projected, 'الميزانية' => $budget],
                    'action' => null,
                    'link' => '/admin/platform-cost',
                    'priority' => ($pct !== null && $pct >= 95) || $stopped ? 1 : 2,
                    'due_hours' => 48,
                ];
            }
        }
        return $out;
    }

    private function cost(): ?array
    {
        try {
            if (self::$costProvider) {
                return (self::$costProvider)();
            }
            if (!class_exists('CostReport') || !class_exists('CostLedger') || !CostLedger::tablesReady()) {
                return null;
            }
            return (new CostReport())->overview();
        } catch (Throwable $e) {
            return null;
        }
    }
}
