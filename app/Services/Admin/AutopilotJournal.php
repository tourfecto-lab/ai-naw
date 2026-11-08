<?php

/**
 * Tourfecto - سجل الطيار الآلي (إيه اللي المنصة صلّحته لوحدها)
 *
 * بيتخزن في system_settings (مفتاح autopilot_journal) عشان الدومينين اللي بيشاركوا نفس قاعدة البيانات يشوفوا نفس السجل
 * ومن غير ما نحتاج ملف migration يتطبق يدوي. آخر 3 أيام وحد أقصى 300 سطر.
 */
class AutopilotJournal
{
    private const KEY = 'autopilot_journal';
    private const MAX = 300;
    private const KEEP_SECONDS = 259200;

    private SystemSettingsService $store;

    public function __construct(?SystemSettingsService $store = null)
    {
        $this->store = $store ?: new SystemSettingsService();
    }

    private function load(): array
    {
        $rows = json_decode($this->store->get(self::KEY, ''), true);
        return is_array($rows) ? $rows : [];
    }

    /** @param string $kind queue_retry|queue_park|lock_release|cron_state|... */
    public function record(string $kind, string $text, int $n = 1): void
    {
        $rows = $this->load();
        $cut = time() - self::KEEP_SECONDS;
        $rows = array_values(array_filter($rows, fn ($r) => (int) ($r['t'] ?? 0) >= $cut));
        $rows[] = ['t' => time(), 'kind' => $kind, 'text' => mb_substr($text, 0, 300), 'n' => $n];
        $this->store->set(self::KEY, json_encode(array_slice($rows, -self::MAX), JSON_UNESCAPED_UNICODE));
    }

    /** السطور من آخر $hours ساعة */
    public function recent(int $hours = 24): array
    {
        $cut = time() - $hours * 3600;
        return array_values(array_filter($this->load(), fn ($r) => (int) ($r['t'] ?? 0) >= $cut));
    }
}
