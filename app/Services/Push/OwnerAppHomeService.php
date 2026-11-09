<?php

/**
 * Tourfecto - بيانات الصفحة الرئيسية لتطبيق المالك (/app): حجوزات النهاردة، عملاء محتملين جدد، غير المقروء، حالة الاشتراك، مهام النهاردة.
 * استعلامات خفيفة ومحدودة (LIMIT)، وأي جدول ناقص بيرجّع أصفار بدل ما الصفحة تقع.
 */
class OwnerAppHomeService
{
    public const LIST_LIMIT = 8;

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?: Database::getInstance();
    }

    public function forUser(int $userId): array
    {
        $owner = $this->scopeOf($userId);
        $out = [
            'bookings_today' => $this->bookingsToday($owner),
            'new_leads' => $this->newLeads($owner),
            'unread' => $this->unread($userId, $owner),
            'subscription' => $this->subscription($owner),
            'tasks' => $this->tasks($userId),
            'generated_at' => gmdate('c'),
        ];
        return $out;
    }

    private function bookingsToday(int $owner): array
    {
        $count = (int) ($this->row("SELECT COUNT(*) c FROM bookings WHERE user_id = ? AND start_date = CURDATE() AND status IN ('pending','confirmed')", [$owner])['c'] ?? 0);
        $pending = (int) ($this->row("SELECT COUNT(*) c FROM bookings WHERE user_id = ? AND status = 'pending' AND start_date >= CURDATE()", [$owner])['c'] ?? 0);
        $new24 = (int) ($this->row('SELECT COUNT(*) c FROM bookings WHERE user_id = ? AND created_at >= (NOW() - INTERVAL 1 DAY)', [$owner])['c'] ?? 0);
        $items = $this->rows(
            "SELECT id, booking_reference, customer_name, start_time, adults_count + children_count AS pax, status FROM bookings
              WHERE user_id = ? AND start_date = CURDATE() AND status IN ('pending','confirmed') ORDER BY start_time IS NULL, start_time ASC, id ASC LIMIT " . self::LIST_LIMIT,
            [$owner]
        );
        return [
            'count' => $count, 'pending_total' => $pending, 'new_24h' => $new24, 'url' => '/bookings',
            'items' => array_map(static fn ($r) => [
                'reference' => (string) $r['booking_reference'],
                'customer' => (string) $r['customer_name'],
                'time' => $r['start_time'] ? substr((string) $r['start_time'], 0, 5) : '',
                'pax' => (int) $r['pax'],
                'status' => (string) $r['status'],
            ], $items),
        ];
    }

    private function newLeads(int $owner): array
    {
        $join = 'FROM crm_leads l JOIN crm_contacts c ON c.id = l.contact_id WHERE c.user_id = ? AND l.status = \'new\'';
        $count = (int) ($this->row("SELECT COUNT(*) c $join", [$owner])['c'] ?? 0);
        $items = $this->rows("SELECT l.id, c.name, l.source, l.created_at $join ORDER BY l.id DESC LIMIT " . self::LIST_LIMIT, [$owner]);
        return [
            'count' => $count, 'url' => '/crm',
            'items' => array_map(static fn ($r) => [
                'id' => (int) $r['id'], 'name' => (string) $r['name'], 'source' => (string) ($r['source'] ?? ''), 'created_at' => (string) $r['created_at'],
            ], $items),
        ];
    }

    private function unread(int $userId, int $owner): array
    {
        $notif = (int) ($this->row('SELECT COUNT(*) c FROM notifications WHERE user_id = ? AND read_at IS NULL', [$userId])['c'] ?? 0);
        $chats = (int) ($this->row(
            "SELECT COUNT(*) c FROM ai_conversations c JOIN websites w ON w.id = c.website_id WHERE w.user_id = ? AND c.unread_count > 0 AND c.status IN ('open','pending')",
            [$owner]
        )['c'] ?? 0);
        return ['notifications' => $notif, 'chats' => $chats, 'total' => $notif + $chats, 'chat_url' => '/chat', 'notifications_url' => '/notifications'];
    }

    private function subscription(int $owner): array
    {
        try {
            $sub = class_exists('Subscription') ? Subscription::activeSubscriptionRow($owner) : null;
        } catch (Throwable $e) {
            $sub = null;
        }
        if (!$sub) {
            return ['status' => 'none', 'plan' => '', 'ends_at' => '', 'url' => '/plans'];
        }
        $ends = (string) (($sub['status'] ?? '') === 'trialing' ? ($sub['trial_ends_at'] ?? '') : ($sub['expiry_date'] ?? ''));
        return ['status' => (string) ($sub['status'] ?? ''), 'plan' => (string) ($sub['plan_name'] ?? ''), 'ends_at' => $ends, 'url' => '/subscription'];
    }

    private function tasks(int $userId): array
    {
        if (!class_exists('TodayTasksService')) {
            return ['tasks' => [], 'hidden' => 0, 'empty' => true];
        }
        try {
            return (new TodayTasksService($this->db))->forUser($userId);
        } catch (Throwable $e) {
            return ['tasks' => [], 'hidden' => 0, 'empty' => true];
        }
    }

    private function scopeOf(int $userId): int
    {
        $owner = (int) ($this->row('SELECT owner_user_id c FROM users WHERE id = ? LIMIT 1', [$userId])['c'] ?? 0);
        return $owner > 0 ? $owner : $userId;
    }

    private function row(string $sql, array $params): array
    {
        return $this->rows($sql, $params)[0] ?? [];
    }

    private function rows(string $sql, array $params): array
    {
        try {
            return $this->db->query($sql, $params);
        } catch (Throwable $e) {
            return [];
        }
    }
}
