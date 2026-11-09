<?php

/** Admin financial ledger CSV (wallet movements or invoices). Amounts are exported from integer cents. */
final class LedgerExport
{
    public const MAX_ROWS = 50000;

    public static function csvSafe($v): string
    {
        $s = (string) $v;
        // spreadsheet formula injection guard for free-text cells
        return ($s !== '' && strpbrk($s[0], "=+-@\t\r") !== false) ? "'" . $s : $s;
    }

    public static function validDate(?string $d): ?string
    {
        $d = trim((string) $d);
        $o = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
        return ($o && $o->format('Y-m-d') === $d) ? $d : null;
    }

    /** @return string CSV (UTF-8 BOM) */
    public static function build(string $kind, ?string $from, ?string $to, ?Database $db = null): string
    {
        $db = $db ?: Database::getInstance();
        $from = self::validDate($from);
        $to = self::validDate($to);
        $out = fopen('php://temp', 'r+');
        if ($kind === 'invoices') {
            $where = ['1=1'];
            $args = [];
            if ($from) { $where[] = 'i.created_at >= ?'; $args[] = $from . ' 00:00:00'; }
            if ($to) { $where[] = 'i.created_at <= ?'; $args[] = $to . ' 23:59:59'; }
            $rows = $db->query('SELECT i.*, u.email FROM invoices i LEFT JOIN users u ON u.id = i.user_id WHERE ' . implode(' AND ', $where) . ' ORDER BY i.id ASC LIMIT ' . self::MAX_ROWS, $args);
            fputcsv($out, ['invoice_number', 'created_at', 'paid_at', 'user_id', 'email', 'plan', 'cycle', 'status', 'currency', 'net', 'tax_type', 'tax', 'gross', 'payment_method', 'transaction_id']);
            foreach ($rows as $r) {
                $gross = BillingMoney::toCents($r['amount']);
                $tax = !empty($r['tax_type']) ? BillingMoney::toCents($r['tax_amount'] ?? 0) : 0;
                fputcsv($out, [self::csvSafe($r['invoice_number']), $r['created_at'], $r['paid_at'], $r['user_id'], self::csvSafe($r['email'] ?? ''), self::csvSafe($r['plan_name']), $r['plan_type'],
                    $r['status'], $r['currency'], BillingMoney::format($gross - $tax), self::csvSafe($r['tax_type'] ?? ''), BillingMoney::format($tax), BillingMoney::format($gross),
                    self::csvSafe($r['payment_method'] ?? ''), self::csvSafe($r['transaction_id'] ?? '')]);
            }
        } else {
            $where = ['1=1'];
            $args = [];
            if ($from) { $where[] = 't.created_at >= ?'; $args[] = $from . ' 00:00:00'; }
            if ($to) { $where[] = 't.created_at <= ?'; $args[] = $to . ' 23:59:59'; }
            $rows = $db->query('SELECT t.*, u.email FROM wallet_transactions t LEFT JOIN users u ON u.id = t.user_id WHERE ' . implode(' AND ', $where) . ' ORDER BY t.id ASC LIMIT ' . self::MAX_ROWS, $args);
            fputcsv($out, ['id', 'created_at', 'user_id', 'email', 'type', 'status', 'amount', 'currency', 'plan', 'note', 'idempotency_key']);
            foreach ($rows as $r) {
                fputcsv($out, [$r['id'], $r['created_at'], $r['user_id'], self::csvSafe($r['email'] ?? ''), $r['type'], $r['status'], BillingMoney::format(BillingMoney::toCents($r['amount'])),
                    $r['currency'] ?? 'USD', self::csvSafe($r['related_subscription_plan'] ?? ''), self::csvSafe($r['reference_note'] ?? ''), self::csvSafe($r['idempotency_key'] ?? '')]);
            }
        }
        rewind($out);
        $csv = "\xEF\xBB\xBF" . stream_get_contents($out);
        fclose($out);
        return $csv;
    }
}
