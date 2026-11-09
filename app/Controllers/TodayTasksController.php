<?php

/**
 * Tourfecto - كارت «إيه اللي أعمله النهاردة» في لوحة العميل
 *  GET  /api/today-tasks          أهم 3 مهام
 *  POST /api/today-tasks/snooze   تأجيل مهمة لبكرة (key)
 *  POST /api/today-tasks/done     تم (key)
 */
class TodayTasksController extends Controller
{
    public function index(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        return $this->success((new TodayTasksService())->forUser((int) $this->user['id']));
    }

    public function snooze(array $params = []): array
    {
        return $this->mark('snooze');
    }

    public function done(array $params = []): array
    {
        return $this->mark('done');
    }

    private function mark(string $action): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        if ($csrf = $this->verifyCsrf()) {
            return $csrf;
        }
        $key = (string) $this->get('key', '');
        if (!TodayTasksService::validKey($key)) {
            return $this->error('مهمة غير معروفة', 422);
        }
        $svc = new TodayTasksService();
        $uid = (int) $this->user['id'];
        $ok = $action === 'snooze' ? $svc->snooze($uid, $key) : $svc->done($uid, $key);
        return $ok ? $this->success(['key' => $key]) : $this->error('تعذر الحفظ - جرّب تاني', 500);
    }
}
