<?php

/**
 * المكتب: بيانات الداشبورد كلها في استدعاء واحد مخزّن 60 ثانية (ملف في storage/cache). أي كتابة (حالة/تنفيذ/تشغيل) بتمسح الكاش.
 * الاستعلامات المجمّعة: عدّادات المهام (استعلام واحد)، الحمل لكل موظف (GROUP BY)، اتجاه 14 يوم (GROUP BY)، وباقي الأجزاء من خدمات خفيفة.
 */
class OfficeDashboard
{
    public const TTL = 60;
    private static function file(): string
    {
        return dirname(__DIR__, 3) . '/storage/cache/office_dashboard.json';
    }

    public static function forget(): void
    {
        @unlink(self::file());
    }

    /** @return array<string,mixed> */
    public static function data(bool $fresh = false): array
    {
        $f = self::file();
        if (!$fresh && is_file($f) && filemtime($f) > OfficeStore::now() - self::TTL) {
            $c = json_decode((string) @file_get_contents($f), true);
            if (is_array($c)) {
                return $c + ['cached' => true];
            }
        }
        $d = self::build();
        if (!is_dir(dirname($f))) {
            @mkdir(dirname($f), 0755, true);
        }
        @file_put_contents($f, json_encode($d, JSON_UNESCAPED_UNICODE), LOCK_EX);
        return $d + ['cached' => false];
    }

    /** @return array<string,mixed> */
    public static function build(): array
    {
        $today = date('Y-m-d 00:00:00', OfficeStore::now());
        $nowS = date('Y-m-d H:i:s', OfficeStore::now());
        $t = OfficeStore::one(
            "SELECT SUM(status IN ('new','in_progress','waiting_approval')) AS open_n, SUM(status = 'done' AND completed_at >= ?) AS done_today,
                    SUM(status = 'waiting_approval') AS waiting, SUM(status IN ('new','in_progress','waiting_approval') AND due_at IS NOT NULL AND due_at < ?) AS overdue
               FROM office_tasks", [$today, $nowS]
        ) ?: [];
        $load = [];
        foreach (OfficeStore::rows("SELECT employee_key, SUM(status IN ('new','in_progress','waiting_approval')) AS open_n, SUM(status = 'waiting_approval') AS waiting FROM office_tasks GROUP BY employee_key") as $r) {
            $load[$r['employee_key']] = ['open' => (int) $r['open_n'], 'waiting' => (int) $r['waiting']];
        }
        $trend = [];
        for ($i = 13; $i >= 0; $i--) {
            $trend[date('Y-m-d', OfficeStore::now() - $i * 86400)] = ['done' => 0, 'created' => 0];
        }
        $since = date('Y-m-d 00:00:00', OfficeStore::now() - 13 * 86400);
        foreach (OfficeStore::rows("SELECT DATE(completed_at) d, COUNT(*) c FROM office_tasks WHERE status = 'done' AND completed_at >= ? GROUP BY DATE(completed_at)", [$since]) as $r) {
            if (isset($trend[$r['d']])) {
                $trend[$r['d']]['done'] = (int) $r['c'];
            }
        }
        foreach (OfficeStore::rows('SELECT DATE(created_at) d, COUNT(*) c FROM office_tasks WHERE created_at >= ? GROUP BY DATE(created_at)', [$since]) as $r) {
            if (isset($trend[$r['d']])) {
                $trend[$r['d']]['created'] = (int) $r['c'];
            }
        }
        $floor = OfficeReport::floor();
        foreach ($floor as &$e) {
            $e['load'] = $load[$e['key']] ?? ['open' => 0, 'waiting' => 0];
        }
        unset($e);
        $scores = OfficeReport::weeklyScores();
        $board = [];
        foreach ($floor as $e) {
            if ($scores[$e['key']]['score'] !== null) {
                $board[] = ['key' => $e['key'], 'name' => $e['name'], 'avatar' => $e['avatar'], 'title' => $e['title'], 'score' => $scores[$e['key']]['score'], 'done' => $scores[$e['key']]['done']];
            }
        }
        usort($board, static fn ($a, $b) => [$b['score'], $b['done']] <=> [$a['score'], $a['done']]);
        $cost = OfficeCost::overview();
        $qa = OfficeQaRunner::scorecard();
        $tickets = OfficeDevQueue::available() ? OfficeDevQueue::list('open', 60) : [];
        $alerts = [];
        foreach ($tickets as $tk) {
            if (in_array($tk['severity'], ['critical', 'high'], true)) {
                $alerts[] = ['level' => 'bad', 'text' => 'تذكرة هندسة ' . $tk['severity'] . ': ' . $tk['title'], 'go' => 'eng'];
            }
        }
        foreach ($qa as $c) {
            if ($c['score'] !== null && $c['score'] < $c['target']) {
                $alerts[] = ['level' => 'warn', 'text' => 'جودة ' . $c['label'] . ' ' . $c['score'] . '/100 تحت الهدف', 'go' => 'eng'];
            }
        }
        if ($cost['ai_month_budget'] > 0 && $cost['ai_month'] >= $cost['ai_month_budget'] * 0.8) {
            $alerts[] = ['level' => 'warn', 'text' => 'ذكاء المكتب وصل 80% من ميزانية الشهر'];
        }
        if ((int) ($t['overdue'] ?? 0) > 0) {
            $alerts[] = ['level' => 'warn', 'text' => (int) $t['overdue'] . ' مهمة عدّت مهلتها', 'go' => 'tasks|overdue'];
        }
        return [
            'available' => true,
            'tiles' => ['open' => (int) ($t['open_n'] ?? 0), 'done_today' => (int) ($t['done_today'] ?? 0), 'waiting' => (int) ($t['waiting'] ?? 0), 'overdue' => (int) ($t['overdue'] ?? 0)],
            'cost' => $cost,
            'floor' => $floor,
            'depts' => OfficeStaff::DEPTS,
            'trend' => $trend,
            'leaderboard' => array_slice($board, 0, 10),
            'alerts' => array_slice($alerts, 0, 8),
            'morning' => OfficeReport::morning(),
            'scores' => $scores,
            'qa' => $qa,
            'funnel' => OfficeFunnel::weekly(),
            'hr' => OfficeHrManager::workload(),
            'dev_tickets' => array_slice($tickets, 0, 30),
            'goals' => OfficeGoals::progress(),
            'agents' => ['paused' => OfficeAgentRuntime::paused(), 'disabled' => OfficeAgentRuntime::disabled(), 'recent' => OfficeAgentRuntime::available() ? OfficeAgentRuntime::log(10) : []],
            'generated_at' => $nowS,
        ];
    }
}
