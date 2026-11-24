<?php

/** مهندس الجودة والمراقبة: بيحوّل فحوصات صحة المنصة اللي فشلت/محذّرة لمهام (أخطاء، كرونات، بريد، تحديثات قاعدة بيانات). */
class OfficeQaEngineer extends OfficeEmployee
{
    /** @var callable|null للاختبارات: يرجّع نفس شكل PlatformHealthService::report() */
    public static $healthProvider = null;

    public function resolvesStale(): bool
    {
        return true;
    }

    public function generate(): array
    {
        $report = $this->report();
        if (!$report) {
            return [];
        }
        $out = [];
        foreach ((array) ($report['sections'] ?? []) as $secKey => $sec) {
            foreach ((array) ($sec['checks'] ?? []) as $c) {
                $status = (string) ($c['status'] ?? '');
                if ($status !== 'fail' && $status !== 'warn') {
                    continue;
                }
                $fail = $status === 'fail';
                $action = null;
                if ($secKey === 'mail') {
                    $action = ['type' => 'mail_retry', 'payload' => ['limit' => 40]];
                } else {
                    $action = ['type' => 'health_recheck', 'payload' => ['section' => (string) $secKey, 'check' => (string) ($c['key'] ?? '')]];
                }
                $out[] = [
                    'key' => 'health:' . $secKey . ':' . ($c['key'] ?? 'x') . ':' . $this->bucket($fail ? 'day' : 'week'),
                    'title' => ($fail ? 'عطل: ' : 'تحذير: ') . mb_substr((string) ($c['label'] ?? $secKey), 0, 90),
                    'why' => mb_substr((string) ($c['message'] ?? ''), 0, 400) . (!empty($c['action']) ? ' — المطلوب: ' . mb_substr((string) $c['action'], 0, 240) : ''),
                    'evidence' => ['القسم' => (string) ($sec['title'] ?? $secKey), 'الفحص' => (string) ($c['key'] ?? ''), 'الحالة' => $status],
                    'action' => $action,
                    'link' => '/admin/health',
                    'priority' => $fail ? 1 : 2,
                    'due_hours' => $fail ? 4 : 48,
                ];
            }
        }
        return $out;
    }

    private function report(): ?array
    {
        try {
            if (self::$healthProvider) {
                return (self::$healthProvider)();
            }
            return class_exists('PlatformHealthService') ? (new PlatformHealthService())->report() : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}
