<?php

/**
 * Tourfecto - «مهام النهاردة»: مهام CRM المستحقة اليوم + المتأخرة، مرتبة، مع إنجاز/تأجيل بضغطة.
 * مبني على crm_tasks الموجودة، وكل عملية كتابة بتتحقق من ملكية الحساب (user_id).
 */
class CrmTodayTasksService
{
    /** حالات مقفولة (الـschema في الإنتاج ممكن يكون done أو completed حسب أي migration اتطبق أول) */
    private const CLOSED = "('done','completed','cancelled')";

    private static $doneValue = null;

    /** قيمة "تمت" اللي العمود بيقبلها فعلًا */
    public static function doneValue(): string
    {
        if (self::$doneValue === null) {
            self::$doneValue = 'done';
            try {
                $col = Database::getInstance()->query("SHOW COLUMNS FROM crm_tasks LIKE 'status'");
                $type = (string) ($col[0]['Type'] ?? '');
                if ($type !== '' && stripos($type, "'done'") === false && stripos($type, "'completed'") !== false) {
                    self::$doneValue = 'completed';
                }
            } catch (Throwable $e) {
            }
        }
        return self::$doneValue;
    }

    /** @return array{overdue:array,today:array,counts:array} */
    public function listForToday(int $userId, ?int $assignedTo = null, ?DateTimeInterface $now = null): array
    {
        $now = $now ?: new DateTimeImmutable('now');
        $startOfDay = $now->format('Y-m-d') . ' 00:00:00';
        $endOfDay = $now->format('Y-m-d') . ' 23:59:59';
        $sql = "SELECT t.id, t.title, t.description, t.due_date, t.priority, t.status, t.related_type, t.related_id,
                       c.id AS contact_id, c.name AS contact_name, c.phone AS contact_phone, c.email AS contact_email
                FROM crm_tasks t
                LEFT JOIN crm_contacts c ON c.id = t.related_id AND c.user_id = t.user_id
                     AND t.related_type IN ('contact','crm_contacts')
                WHERE t.user_id = ? AND t.status NOT IN " . self::CLOSED . ' AND t.due_date IS NOT NULL AND t.due_date <= ?';
        $params = [$userId, $endOfDay];
        if ($assignedTo !== null) {
            $sql .= ' AND (t.assigned_to_user_id = ? OR t.assigned_to_user_id IS NULL)';
            $params[] = $assignedTo;
        }
        $sql .= " ORDER BY FIELD(t.priority,'urgent','high','medium','low'), t.due_date ASC, t.id ASC LIMIT 500";
        $rows = Database::getInstance()->query($sql, $params);

        $overdue = [];
        $today = [];
        foreach ($rows as $r) {
            $r['id'] = (int) $r['id'];
            $r['overdue'] = $r['due_date'] < $startOfDay;
            if ($r['overdue']) {
                $overdue[] = $r;
            } else {
                $today[] = $r;
            }
        }
        // المتأخر الأقدم الأول، وبعدها الأولوية داخل نفس اليوم
        usort($overdue, fn ($a, $b) => strcmp($a['due_date'], $b['due_date']) ?: ($a['id'] <=> $b['id']));
        return ['overdue' => $overdue, 'today' => $today, 'counts' => ['overdue' => count($overdue), 'today' => count($today)]];
    }

    public function complete(int $userId, int $taskId): array
    {
        $task = (new CrmTaskService())->findOwned($userId, $taskId);
        $task->setAttribute('status', self::doneValue());
        $task->setAttribute('completed_at', date('Y-m-d H:i:s'));
        $task->save();
        ActivityLog::record('crm', 'task.status_changed', [
            'user_id' => $userId, 'subject_type' => 'crm_tasks', 'subject_id' => $taskId, 'meta' => ['status' => 'done'],
        ]);
        return $task->toArray();
    }

    /**
     * تأجيل: $until = '1h' | '3h' | 'tomorrow' | 'next_week' أو تاريخ Y-m-d H:i (لازم في المستقبل).
     */
    public function snooze(int $userId, int $taskId, string $until, ?DateTimeInterface $now = null): array
    {
        $now = $now ? DateTimeImmutable::createFromInterface($now) : new DateTimeImmutable('now');
        $task = (new CrmTaskService())->findOwned($userId, $taskId);
        if (in_array($task->getAttribute('status'), ['done', 'completed', 'cancelled'], true)) {
            throw new Exception('المهمة مقفولة بالفعل', 422);
        }
        switch ($until) {
            case '1h':
                $due = $now->modify('+1 hour');
                break;
            case '3h':
                $due = $now->modify('+3 hours');
                break;
            case 'tomorrow':
                $due = $now->modify('tomorrow 09:00');
                break;
            case 'next_week':
                $due = $now->modify('+7 days 09:00');
                break;
            default:
                $d = DateTimeImmutable::createFromFormat('Y-m-d H:i', $until) ?: DateTimeImmutable::createFromFormat('Y-m-d', $until);
                if (!$d) {
                    throw new Exception('موعد التأجيل غير صحيح', 422);
                }
                if (strlen($until) === 10) {
                    $d = $d->setTime(9, 0);
                }
                if ($d <= $now) {
                    throw new Exception('موعد التأجيل لازم يكون في المستقبل', 422);
                }
                $due = $d;
        }
        $task->setAttribute('due_date', $due->format('Y-m-d H:i:s'));
        $task->save();
        ActivityLog::record('crm', 'task.snoozed', [
            'user_id' => $userId, 'subject_type' => 'crm_tasks', 'subject_id' => $taskId, 'meta' => ['until' => $due->format('c')],
        ]);
        return $task->toArray();
    }
}
