<?php

/**
 * Tourfecto - العقل الاستراتيجي: ربط الرحلات بالمواقع (للحسابات اللي فيها أكتر من موقع)
 *
 * crm_products.website_id بيشاور على generated_websites (منشئ المواقع) مش websites، فمفيش ربط جاهز.
 * صاحب الحساب بيحدد الرحلة بتاعة أنهي موقع (ممكن أكتر من موقع). القاعدة:
 * - رحلة من غير ربط: بتتحسب لكل المواقع (زي ما كان قبل الميزة دي).
 * - رحلة مربوطة: بتتحسب للمواقع المربوطة بيها بس (حجوزاتها وتكاليفها وربحيتها وترويجها).
 * - لو الجدول مش متاح (السيرفر مارضيش DDL): مفيش استبعاد، والعقل شغال زي الأول.
 * كل حاجة مقيّدة بحساب المستخدم، والرحلة والموقع لازم يكونوا بتوعه.
 */
final class BrainTripSites
{
    private Database $db;
    private bool $ok;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->ok = BrainSchema::ensureTripSites($this->db);
    }

    public function available(): bool
    {
        return $this->ok;
    }

    /** @return int[] رحلات مربوطة بمواقع تانية بس (مش الموقع ده): بتتستبعد من أرقامه */
    public function excludedFor(int $uid, int $wid): array
    {
        if (!$this->ok) return [];
        try {
            $rows = $this->db->query('SELECT product_id FROM brain_trip_sites WHERE user_id = ? GROUP BY product_id HAVING SUM(website_id = ?) = 0', [$uid, $wid]) ?: [];
            return array_map(static fn ($r) => (int) $r['product_id'], $rows);
        } catch (Throwable $e) {
            return [];
        }
    }

    /** @return array<int,int[]> رقم الرحلة ← المواقع المربوطة بيها */
    public function mapping(int $uid): array
    {
        if (!$this->ok) return [];
        try {
            $out = [];
            foreach ($this->db->query('SELECT product_id, website_id FROM brain_trip_sites WHERE user_id = ?', [$uid]) ?: [] as $r) $out[(int) $r['product_id']][] = (int) $r['website_id'];
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }

    /** رحلات الحساب (النشطة) مع المواقع المربوطة بيها، لشاشة الربط */
    public function trips(int $uid): array
    {
        $map = $this->mapping($uid);
        $rows = $this->db->query('SELECT id, name FROM crm_products WHERE user_id = ? AND is_active = 1 ORDER BY name ASC LIMIT 100', [$uid]) ?: [];
        return array_map(static fn ($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'website_ids' => $map[(int) $r['id']] ?? []], $rows);
    }

    /**
     * يحدد مواقع الرحلة. قايمة فاضية = الرحلة لكل المواقع.
     * @param int[] $websiteIds
     */
    public function set(int $uid, int $productId, array $websiteIds): void
    {
        if (!$this->ok) throw new RuntimeException('unavailable');
        if (!$this->db->query('SELECT id FROM crm_products WHERE id = ? AND user_id = ? LIMIT 1', [$productId, $uid])) throw new InvalidArgumentException('Trip not found');
        $ids = array_values(array_unique(array_filter(array_map('intval', $websiteIds), static fn ($i) => $i > 0)));
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $own = $this->db->query("SELECT id FROM websites WHERE user_id = ? AND id IN ($in)", array_merge([$uid], $ids)) ?: [];
            if (count($own) !== count($ids)) throw new InvalidArgumentException('Website not found');
        }
        $this->db->query('DELETE FROM brain_trip_sites WHERE user_id = ? AND product_id = ?', [$uid, $productId]);
        foreach ($ids as $wid) {
            $this->db->query('INSERT INTO brain_trip_sites (user_id, product_id, website_id, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())', [$uid, $productId, $wid]);
        }
    }
}
