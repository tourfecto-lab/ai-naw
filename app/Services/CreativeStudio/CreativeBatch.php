<?php
/**
 * Batch generation: up to N image variations in one confirmed request.
 * Each variation is a normal queued media item (own reservation / job / request key), the whole batch is priced by
 * one quote that the customer sees and confirms before anything starts, and it respects the hard monthly cap.
 */
class CreativeBatch
{
    public const DEFAULT_MAX = 4;

    public static function max(): int
    {
        $v = function_exists('env') ? (int) env('CREATIVE_BATCH_MAX', self::DEFAULT_MAX) : self::DEFAULT_MAX;
        return max(2, min(8, $v ?: self::DEFAULT_MAX));
    }

    /** cost estimate (no provider call, nothing charged) + cap status for $count variations */
    public static function quote(int $userId, array $options, int $count): array
    {
        $max = self::max();
        if ($count < 1 || $count > $max) {
            throw new InvalidArgumentException('Invalid batch size');
        }
        $q = CreativePricing::quote($userId, 'image', $options, $count, 8, false, $max);
        $cap = CreativeCostLog::monthlyCap($userId);
        $used = CreativeCostLog::monthlyUsed($userId);
        $q['max_batch'] = $max;
        $q['cap'] = ['cap' => $cap, 'used' => $used, 'remaining' => max(0, $cap - $used), 'within' => $cap <= 0 || $used + $count <= $cap];
        $q['ok'] = $q['ok'] && $q['cap']['within'];
        return $q;
    }

    /** @return MediaItem[] */
    public static function request(MediaGenerationService $service, int $userId, array $data, ?BrandProfile $brand, string $requestKey, string $quoteHash): array
    {
        $count = $data['count'] ?? 0;
        if (!is_int($count) || $count < 1 || $count > self::max()) {
            throw new InvalidArgumentException('Invalid count');
        }
        $pdo = Database::getInstance()->getConnection();
        // a retry of an already accepted batch (same request key) is answered by requestBatch itself, without new checks
        $s = $pdo->prepare('SELECT COUNT(*) FROM media_items WHERE user_id=? AND request_key=?');
        $s->execute([$userId, $requestKey . '_1']);
        if (!(int) $s->fetchColumn()) {
            // same rule as a single request: no new work while the previous requests are still running
            $s = $pdo->prepare("SELECT COUNT(*) FROM media_items WHERE user_id=? AND status='generating' AND (generation_stage IS NULL OR generation_stage<>'download_failed')");
            $s->execute([$userId]);
            if ((int) $s->fetchColumn() >= MediaGenerationService::MAX_ACTIVE) {
                throw new InvalidArgumentException('انتظر اكتمال أحد الطلبين الجاريين قبل إضافة طلب جديد.');
            }
            CreativeCostLog::assertWithinCap($userId, $count);
        }
        return $service->requestBatch($userId, 'image', $data, $brand, $requestKey, $quoteHash, self::max());
    }
}
