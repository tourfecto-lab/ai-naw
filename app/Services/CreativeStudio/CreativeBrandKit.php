<?php
/**
 * Brand kit per workspace (account owner): logo, two colours, font from a safe list, tone words, default CTA.
 * Injected into every generation prompt and used by CreativeTemplates for server-side overlays.
 * Works before the migration is applied (every read degrades to "no kit").
 */
class CreativeBrandKit
{
    public const LOGO_MAX_BYTES = 2097152;      // 2 MB upload
    public const LOGO_MAX_SIDE = 4096;
    public const LOGO_OUT_SIDE = 600;           // re-encoded size cap
    public const MAX_TONE_WORDS = 8;

    /** safe font list: only fonts that ship with the app (public_html/assets/fonts) so server rendering and preview match */
    public const FONTS = [
        'tajawal' => ['label' => 'Tajawal — سميك', 'file' => 'Tajawal-Bold.ttf', 'css' => "Tajawal, 'Segoe UI', sans-serif", 'prompt' => 'clean modern geometric sans-serif'],
        'tajawal_heavy' => ['label' => 'Tajawal — عريض جدًا', 'file' => 'Tajawal-ExtraBold.ttf', 'css' => "Tajawal, 'Segoe UI', sans-serif", 'prompt' => 'bold confident heavy sans-serif'],
    ];

    /** account owner (team members share the owner's kit) */
    public static function workspaceId(int $userId): int
    {
        try {
            $r = Database::getInstance()->query('SELECT owner_user_id FROM users WHERE id = ? LIMIT 1', [$userId]);
            $owner = (int) ($r[0]['owner_user_id'] ?? 0);
            return $owner > 0 ? $owner : $userId;
        } catch (Throwable $e) {
            return $userId;
        }
    }

    public static function defaults(): array
    {
        return ['logo_path' => null, 'primary_color' => '#0F4C81', 'secondary_color' => '#F5A623', 'font_key' => 'tajawal', 'tone_words' => '', 'default_cta' => '', 'saved' => false];
    }

    /** the kit row for the user's workspace, or null if none saved (or table not migrated yet) */
    public static function forUser(int $userId): ?array
    {
        try {
            $s = Database::getInstance()->getConnection()->prepare('SELECT * FROM creative_brand_kits WHERE user_id = ?');
            $s->execute([self::workspaceId($userId)]);
            $row = $s->fetch(PDO::FETCH_ASSOC);
            return $row ? self::normalize($row) : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function normalize(array $row): array
    {
        $d = self::defaults();
        foreach (['logo_path', 'primary_color', 'secondary_color', 'font_key', 'tone_words', 'default_cta'] as $k) {
            if (isset($row[$k]) && $row[$k] !== '') {
                $d[$k] = $row[$k];
            }
        }
        if (!isset(self::FONTS[$d['font_key']])) {
            $d['font_key'] = 'tajawal';
        }
        if (!self::validLogoName((string) $d['logo_path'])) {
            $d['logo_path'] = null;
        }
        $d['saved'] = true;
        return $d;
    }

    public static function validColor($v): bool
    {
        return is_string($v) && preg_match('/^#[0-9A-Fa-f]{6}$/D', $v) === 1;
    }

    /** letters, digits, spaces and a few punctuation marks only (words end up inside model prompts) */
    public static function cleanText(string $v, int $max): string
    {
        $v = preg_replace('/[^\p{L}\p{N} \-!%+&.]/u', '', $v);
        $v = trim(preg_replace('/\s+/u', ' ', (string) $v));
        return mb_substr($v, 0, $max);
    }

    public static function cleanTone(string $v): string
    {
        $parts = preg_split('/[,،;\n]+/u', $v) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $p = self::cleanText($p, 30);
            if ($p !== '' && !in_array(mb_strtolower($p), array_map('mb_strtolower', $out), true)) {
                $out[] = $p;
            }
            if (count($out) >= self::MAX_TONE_WORDS) {
                break;
            }
        }
        return implode(', ', $out);
    }

    /** @return array{ok:bool,kit?:array,error?:string} */
    public static function save(int $userId, array $in): array
    {
        $cur = self::forUser($userId) ?? self::defaults();
        $primary = strtoupper(trim((string) ($in['primary_color'] ?? $cur['primary_color'])));
        $secondary = strtoupper(trim((string) ($in['secondary_color'] ?? $cur['secondary_color'])));
        if (!self::validColor($primary) || !self::validColor($secondary)) {
            return ['ok' => false, 'error' => 'اللون لازم يكون بصيغة #RRGGBB.'];
        }
        $font = (string) ($in['font_key'] ?? $cur['font_key']);
        if (!isset(self::FONTS[$font])) {
            return ['ok' => false, 'error' => 'الخط غير مدعوم. اختار من القائمة.'];
        }
        $tone = self::cleanTone((string) ($in['tone_words'] ?? $cur['tone_words']));
        $cta = self::cleanText((string) ($in['default_cta'] ?? $cur['default_cta']), 60);
        $ws = self::workspaceId($userId);
        try {
            $pdo = Database::getInstance()->getConnection();
            $s = $pdo->prepare('INSERT INTO creative_brand_kits (user_id, primary_color, secondary_color, font_key, tone_words, default_cta, created_at, updated_at) VALUES (?,?,?,?,?,?,NOW(),NOW())
                ON DUPLICATE KEY UPDATE primary_color=VALUES(primary_color), secondary_color=VALUES(secondary_color), font_key=VALUES(font_key), tone_words=VALUES(tone_words), default_cta=VALUES(default_cta), updated_at=NOW()');
            $s->execute([$ws, $primary, $secondary, $font, $tone, $cta]);
        } catch (Throwable $e) {
            Logger::warning('Creative brand kit save failed', ['message' => substr($e->getMessage(), 0, 200)]);
            return ['ok' => false, 'error' => 'هوية العلامة لسه مش مفعّلة على السيرفر. تواصل مع الدعم.'];
        }
        return ['ok' => true, 'kit' => self::forUser($userId)];
    }

    // ------------------------------------------------------------------ logo

    public static function validLogoName(string $n): bool
    {
        return (bool) preg_match('/^logo_[1-9][0-9]*_[a-f0-9]{16}\.png$/D', $n);
    }

    public static function logoDirectory(): string
    {
        $dir = PrivateMedia::directory() . '/brand-kit';
        if (is_link($dir)) {
            throw new RuntimeException('Unsafe brand kit directory');
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Brand kit directory unavailable');
        }
        return $dir;
    }

    /** absolute file of the workspace logo, or null */
    public static function logoFile(int $userId): ?string
    {
        $kit = self::forUser($userId);
        if (!$kit || !$kit['logo_path']) {
            return null;
        }
        try {
            $dir = realpath(self::logoDirectory());
            $full = $dir ? realpath($dir . '/' . $kit['logo_path']) : false;
            return ($full && dirname($full) === $dir && is_file($full) && !is_link($full)) ? $full : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Validate (real image, png/jpg/webp only - SVG and anything else is refused), then RE-ENCODE to a clean PNG.
     * The uploaded bytes are never stored or served.
     * @return array{ok:bool,error?:string,kit?:array}
     */
    public static function saveLogo(int $userId, string $bytes): array
    {
        if ($bytes === '' || strlen($bytes) > self::LOGO_MAX_BYTES) {
            return ['ok' => false, 'error' => 'حجم اللوجو لازم يكون أقل من 2 ميجا.'];
        }
        if (!function_exists('imagecreatefromstring')) {
            return ['ok' => false, 'error' => 'رفع اللوجو يحتاج مكتبة GD على السيرفر.'];
        }
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info['mime'] ?? '', ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return ['ok' => false, 'error' => 'الملف لازم يكون صورة PNG أو JPG أو WebP (مش SVG).'];
        }
        if ($info[0] < 32 || $info[1] < 32 || $info[0] > self::LOGO_MAX_SIDE || $info[1] > self::LOGO_MAX_SIDE || $info[0] * $info[1] > 16000000) {
            return ['ok' => false, 'error' => 'مقاس اللوجو غير مناسب (من 32 لحد 4096 بكسل).'];
        }
        $src = @imagecreatefromstring($bytes);
        if (!$src) {
            return ['ok' => false, 'error' => 'تعذر قراءة الصورة.'];
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1.0, self::LOGO_OUT_SIDE / max($w, $h));
        $tw = max(1, (int) round($w * $scale));
        $th = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($tw, $th);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $w, $h);
        imagedestroy($src);
        ob_start();
        $ok = imagepng($dst, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($dst);
        if (!$ok || $png === '') {
            return ['ok' => false, 'error' => 'تعذر معالجة الصورة.'];
        }
        $ws = self::workspaceId($userId);
        try {
            $dir = self::logoDirectory();
            $name = 'logo_' . $ws . '_' . bin2hex(random_bytes(8)) . '.png';
            $tmp = $dir . '/' . $name . '.part';
            if (file_put_contents($tmp, $png, LOCK_EX) !== strlen($png) || !rename($tmp, $dir . '/' . $name)) {
                @unlink($tmp);
                throw new RuntimeException('write failed');
            }
            $old = self::forUser($userId)['logo_path'] ?? null;
            $pdo = Database::getInstance()->getConnection();
            $s = $pdo->prepare('INSERT INTO creative_brand_kits (user_id, logo_path, created_at, updated_at) VALUES (?,?,NOW(),NOW()) ON DUPLICATE KEY UPDATE logo_path=VALUES(logo_path), updated_at=NOW()');
            $s->execute([$ws, $name]);
            if ($old && self::validLogoName($old) && $old !== $name && is_file($dir . '/' . $old)) {
                @unlink($dir . '/' . $old);      // our own previous logo only, never generated media
            }
        } catch (Throwable $e) {
            Logger::warning('Creative brand kit logo save failed', ['message' => substr($e->getMessage(), 0, 200)]);
            return ['ok' => false, 'error' => 'تعذر حفظ اللوجو الآن.'];
        }
        return ['ok' => true, 'kit' => self::forUser($userId)];
    }

    public static function removeLogo(int $userId): void
    {
        $kit = self::forUser($userId);
        if (!$kit || !$kit['logo_path']) {
            return;
        }
        try {
            $file = self::logoFile($userId);
            Database::getInstance()->getConnection()->prepare('UPDATE creative_brand_kits SET logo_path=NULL, updated_at=NOW() WHERE user_id=?')->execute([self::workspaceId($userId)]);
            if ($file) {
                @unlink($file);
            }
        } catch (Throwable $e) {
            Logger::warning('Creative brand kit logo remove failed');
        }
    }

    // ------------------------------------------------------------------ prompt injection

    /** English brief appended to every image/video prompt ('' when no kit is saved) */
    public static function promptBrief(?array $kit): string
    {
        if (!$kit || empty($kit['saved'])) {
            return '';
        }
        $names = [];
        foreach (['primary_color', 'secondary_color'] as $k) {
            $n = BrandPromptBuilder::colorName((string) $kit[$k]);
            if ($n !== '' && !in_array($n, $names, true)) {
                $names[] = $n;
            }
        }
        $parts = [];
        if ($names) {
            $parts[] = 'Brand kit colors: ' . implode(' and ', $names) . ' (use as accents in props, wardrobe, light or environment, keeping natural realism).';
        }
        $parts[] = 'Typographic personality of the brand: ' . self::FONTS[$kit['font_key']]['prompt'] . ' (the image itself must contain no text).';
        if ($kit['tone_words'] !== '') {
            $parts[] = 'Brand tone: ' . $kit['tone_words'] . '.';
        }
        return implode(' ', $parts);
    }

    public static function briefFor(int $userId): string
    {
        return self::promptBrief(self::forUser($userId));
    }

    /** data for the UI + preview */
    public static function publicData(int $userId): array
    {
        $kit = self::forUser($userId) ?? self::defaults();
        return [
            'primary_color' => $kit['primary_color'], 'secondary_color' => $kit['secondary_color'], 'font_key' => $kit['font_key'],
            'tone_words' => $kit['tone_words'], 'default_cta' => $kit['default_cta'], 'has_logo' => (bool) $kit['logo_path'], 'saved' => $kit['saved'],
            'fonts' => array_map(fn ($f) => ['label' => $f['label'], 'css' => $f['css']], self::FONTS),
            'prompt_preview' => self::promptBrief($kit['saved'] ? $kit : null),
        ];
    }
}
