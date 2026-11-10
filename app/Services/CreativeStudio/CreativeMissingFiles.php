<?php
/**
 * Completed library items whose file is not on THIS domain's disk (tourfecto.pro and tourfectoai.pro share one database
 * but not one disk). Lists them, shows what regenerating would cost, and lets the owner regenerate (confirmed quote) or
 * remove them (reversible: moves to the library trash). Nothing here touches any file on disk.
 */
class CreativeMissingFiles
{
    private const SCAN_LIMIT = 1000;

    /** @return array<int,array> */
    public static function listFor(int $userId, int $limit = 100): array
    {
        $out = [];
        try {
            $s = Database::getInstance()->getConnection()->prepare("SELECT id,type,prompt,file_path,generation_meta,aspect_ratio,created_at FROM media_items WHERE user_id=? AND status='completed' AND deleted_at IS NULL AND file_path IS NOT NULL AND file_path<>'' ORDER BY id DESC LIMIT " . self::SCAN_LIMIT);
            $s->execute([$userId]);
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $path = (string) $r['file_path'];
                if (!PrivateMedia::valid($path) || PrivateMedia::available($path)) {
                    continue;
                }
                $out[] = self::describe($r);
                if (count($out) >= $limit) {
                    break;
                }
            }
        } catch (Throwable $e) {
            Logger::warning('Creative missing files scan failed', ['message' => substr($e->getMessage(), 0, 200)]);
        }
        return $out;
    }

    private static function describe(array $r): array
    {
        $meta = json_decode((string) $r['generation_meta'], true);
        $meta = is_array($meta) ? $meta : [];
        $kind = $r['type'] === 'short_video' ? 'video' : 'image';
        $reason = self::blockReason($meta);
        return [
            'id' => (int) $r['id'], 'kind' => $kind, 'type' => $r['type'], 'prompt' => mb_substr((string) $r['prompt'], 0, 120),
            'created_at' => $r['created_at'], 'can_regenerate' => $reason === null, 'reason' => $reason,
        ];
    }

    /** edited / storyboard / reference-based items cannot be reproduced from a prompt alone */
    private static function blockReason(array $meta): ?string
    {
        if (!empty($meta['options']['reference_id']) || !empty($meta['parent_id']) || !empty($meta['parents'])) {
            return 'النسخة دي معتمدة على صورة أو فيديو تاني، فمينفعش نعيد توليدها لوحدها.';
        }
        if (!empty($meta['storyboard']) || !empty($meta['source'])) {
            return 'النسخة دي جزء من فيديو مجمّع، أعد إنشاء الفيديو من السكربت.';
        }
        return null;
    }

    public static function total(int $userId): int
    {
        return count(self::listFor($userId, 1000));
    }

    /** the owned, still-missing, regenerable row or an exception */
    private static function missingRow(int $userId, int $id): array
    {
        $row = PrivateMedia::owned($userId, $id);
        if ($row['status'] !== 'completed' || !PrivateMedia::valid((string) $row['file_path']) || PrivateMedia::available((string) $row['file_path'])) {
            throw new InvalidArgumentException('Asset file is not missing');
        }
        return $row;
    }

    private static function requestData(array $row): array
    {
        $meta = json_decode((string) $row['generation_meta'], true);
        $meta = is_array($meta) ? $meta : [];
        if (self::blockReason($meta) !== null) {
            throw new InvalidArgumentException('Asset cannot be regenerated');
        }
        $video = $row['type'] === 'short_video';
        return [
            'prompt' => (string) $row['prompt'], 'style' => (string) ($meta['style'] ?? ($video ? 'cinematic' : 'photo')),
            'type' => (string) $row['type'], 'platform' => (string) ($meta['platform'] ?? 'instagram_reels'),
            'options' => is_array($meta['options'] ?? null) ? $meta['options'] : [], 'duration_seconds' => (int) ($row['duration_seconds'] ?: 8), 'count' => 1,
        ];
    }

    /** cost of regenerating this item (a normal quote: plan quota first, then wallet) */
    public static function quote(int $userId, int $id): array
    {
        $row = self::missingRow($userId, $id);
        $d = self::requestData($row);
        $kind = $row['type'] === 'short_video' ? 'video' : 'image';
        return CreativePricing::quote($userId, $kind, $d['options'], 1, $d['duration_seconds']);
    }

    /**
     * Regenerate through the normal confirmed-quote path (reservation, queue, monthly cap, plan/wallet settlement).
     * The old row is moved to the trash only after the new request was accepted.
     */
    public static function regenerate(MediaGenerationService $service, int $userId, int $id, string $requestKey, string $quoteHash): MediaItem
    {
        $row = self::missingRow($userId, $id);
        $d = self::requestData($row);
        $kind = $row['type'] === 'short_video' ? 'video' : 'image';
        $brand = null;
        if (!empty($row['brand_profile_id'])) {
            $b = (new BrandProfile())->find((int) $row['brand_profile_id']);
            $brand = ($b && (int) $b->getAttribute('user_id') === $userId) ? $b : null;
        }
        $items = $service->requestBatch($userId, $kind, $d, $brand, $requestKey, $quoteHash);
        try {
            CreativeLibrary::update($userId, $id, ['action' => 'trash']);
        } catch (Throwable $e) {
            Logger::warning('Creative missing item not trashed after regeneration', ['id' => $id]);
        }
        return $items[0];
    }

    /** reversible removal (library trash); never deletes a file */
    public static function remove(int $userId, int $id): void
    {
        self::missingRow($userId, $id);
        CreativeLibrary::update($userId, $id, ['action' => 'trash']);
    }
}
