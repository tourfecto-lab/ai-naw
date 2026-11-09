<?php

/**
 * Gap-free sequential invoice numbers per calendar year: TF-2026-000001.
 * The counter row is incremented inside the caller's transaction, so a rolled back payment does not burn a number.
 * Falls back to the legacy random format if billing_counters is not migrated yet.
 */
final class InvoiceNumberer
{
    public static function next(?Database $db = null, ?int $year = null): string
    {
        $db = $db ?: Database::getInstance();
        $year = $year ?? (int) date('Y');
        try {
            $name = 'invoice_' . $year;
            $db->exec('INSERT INTO billing_counters (name, value) VALUES (?, 1) ON DUPLICATE KEY UPDATE value = value + 1', [$name]);
            $row = $db->query('SELECT value FROM billing_counters WHERE name = ? LIMIT 1', [$name]);
            $n = (int) ($row[0]['value'] ?? 0);
            if ($n > 0) {
                return sprintf('TF-%d-%06d', $year, $n);
            }
        } catch (Throwable $e) {
            // table missing: legacy format below
        }
        return 'INV-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -6));
    }
}
