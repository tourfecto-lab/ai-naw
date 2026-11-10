<?php
require_once dirname(__DIR__) . '/SocialMedia/ArabicShaper.php';

/**
 * Ready templates rendered server-side with GD (no AI call, no cost): brand kit colours / font / logo + the user's text.
 * Arabic text is shaped with ArabicShaper (GD does not join letters by itself).
 * When GD/FreeType is missing the caller gets a clear message instead of a fatal error.
 */
class CreativeTemplates
{
    /** key => [label, width, height, kind, ratio label stored with the library item] */
    public const TEMPLATES = [
        'social_square' => ['label' => 'بوست سوشيال مربع', 'w' => 1080, 'h' => 1080, 'kind' => 'text', 'ratio' => '1:1', 'safe_top' => 0.16, 'safe_bottom' => 0.14],
        'story' => ['label' => 'ستوري / ريلز', 'w' => 1080, 'h' => 1920, 'kind' => 'text', 'ratio' => '9:16', 'safe_top' => 0.17, 'safe_bottom' => 0.22],
        'cover' => ['label' => 'غلاف فيسبوك', 'w' => 1640, 'h' => 624, 'kind' => 'text', 'ratio' => '16:9', 'safe_top' => 0.12, 'safe_bottom' => 0.10],
        'offer_banner' => ['label' => 'بانر عرض', 'w' => 1200, 'h' => 628, 'kind' => 'offer', 'ratio' => '16:9', 'safe_top' => 0.12, 'safe_bottom' => 0.10],
        'review_quote' => ['label' => 'كارت تقييم عميل', 'w' => 1080, 'h' => 1080, 'kind' => 'review', 'ratio' => '1:1', 'safe_top' => 0.12, 'safe_bottom' => 0.12],
    ];

    public static function available(): bool
    {
        return function_exists('imagettftext') && function_exists('imagecreatetruecolor') && function_exists('imagepng');
    }

    public static function unavailableMessage(): string
    {
        return 'القوالب الجاهزة محتاجة مكتبة GD مع FreeType على السيرفر، وهي مش متاحة حاليًا. تواصل مع الدعم.';
    }

    public static function catalog(): array
    {
        $out = [];
        foreach (self::TEMPLATES as $k => $t) {
            $out[] = ['key' => $k, 'label' => $t['label'], 'width' => $t['w'], 'height' => $t['h'], 'kind' => $t['kind']];
        }
        return $out;
    }

    /** text inputs are plain text, bounded, no markup */
    public static function cleanInput(array $in, ?array $kit): array
    {
        $c = fn ($v, $n) => mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $v))), 0, $n);
        $cta = $c($in['cta'] ?? '', 60);
        if ($cta === '' && $kit) {
            $cta = (string) ($kit['default_cta'] ?? '');
        }
        $stars = (int) ($in['stars'] ?? 5);
        return [
            'headline' => $c($in['headline'] ?? '', 120),
            'subline' => $c($in['subline'] ?? '', 200),
            'cta' => $cta,
            'badge' => $c($in['badge'] ?? '', 30),
            'author' => $c($in['author'] ?? '', 60),
            'stars' => max(1, min(5, $stars)),
        ];
    }

    /**
     * @param string|null $bgFile absolute path of an already validated photo (owned library item), optional
     * @return string PNG bytes
     */
    public static function render(string $template, array $text, ?array $kit, ?string $bgFile = null, ?string $logoFile = null): string
    {
        if (!isset(self::TEMPLATES[$template])) {
            throw new InvalidArgumentException('Unknown template');
        }
        if (!self::available()) {
            throw new RuntimeException('GD unavailable');
        }
        $t = self::TEMPLATES[$template];
        $kit = $kit ?: CreativeBrandKit::defaults();
        $fontKey = isset(CreativeBrandKit::FONTS[$kit['font_key']]) ? $kit['font_key'] : 'tajawal';
        $font = dirname(__DIR__, 3) . '/public_html/assets/fonts/' . CreativeBrandKit::FONTS[$fontKey]['file'];
        if (!is_file($font)) {
            throw new RuntimeException('Font file missing');
        }
        $W = $t['w'];
        $H = $t['h'];
        $primary = self::rgb($kit['primary_color'], [15, 76, 129]);
        $secondary = self::rgb($kit['secondary_color'], [245, 166, 35]);
        $dark = self::mix($primary, [0, 0, 0], 0.6);
        $primary = self::mix($primary, [0, 0, 0], 0.15);

        $img = imagecreatetruecolor($W, $H);
        imagealphablending($img, true);
        // background: gradient primary -> dark
        for ($y = 0; $y < $H; $y++) {
            $c = self::mix($primary, $dark, $y / max(1, $H - 1));
            imageline($img, 0, $y, $W, $y, imagecolorallocate($img, $c[0], $c[1], $c[2]));
        }
        if ($bgFile && is_file($bgFile)) {
            $photo = @imagecreatefromstring((string) @file_get_contents($bgFile));
            if ($photo) {
                self::coverCopy($img, $photo, $W, $H);
                imagedestroy($photo);
                $veil = imagecolorallocatealpha($img, $dark[0], $dark[1], $dark[2], 50);   // readable text over any photo
                imagefilledrectangle($img, 0, 0, $W, $H, $veil);
            }
        }
        $white = imagecolorallocate($img, 255, 255, 255);   // gradient/veil are always dark enough for white text
        $accent = imagecolorallocate($img, $secondary[0], $secondary[1], $secondary[2]);

        // accent bar
        $barH = max(8, (int) round($H * 0.012));
        imagefilledrectangle($img, 0, $H - $barH, $W, $H, $accent);

        // logo capsule (top)
        $logoBottom = (int) round($H * $t['safe_top']);
        if ($logoFile && is_file($logoFile)) {
            $logo = @imagecreatefrompng($logoFile);
            if ($logo) {
                $logoBottom = max($logoBottom, self::drawLogo($img, $logo, $W, $H));
                imagedestroy($logo);
            }
        }

        $areaTop = max($logoBottom + (int) round($H * 0.02), (int) round($H * $t['safe_top']));
        $areaBottom = $H - (int) round($H * $t['safe_bottom']);
        $maxW = (int) round($W * 0.84);

        if ($t['kind'] === 'review') {
            self::reviewLayout($img, $font, $text, $W, $areaTop, $areaBottom, $maxW, $white, $accent);
        } else {
            self::textLayout($img, $font, $text, $t, $W, $H, $areaTop, $areaBottom, $maxW, $white, $accent, $secondary);
        }

        ob_start();
        $ok = imagepng($img, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($img);
        if (!$ok || $png === '') {
            throw new RuntimeException('Template encoding failed');
        }
        return $png;
    }

    private static function textLayout($img, string $font, array $text, array $t, int $W, int $H, int $top, int $bottom, int $maxW, int $white, int $accent, array $secondary): void
    {
        $head = $text['headline'] !== '' ? $text['headline'] : 'عنوان العرض هنا';
        $headSize = (int) round(min($W, $H * 1.4) * ($t['kind'] === 'offer' ? 0.085 : 0.078));
        [$hl, $hs] = self::fit($head, $font, $maxW, 3, $headSize, (int) round($headSize * 0.5));
        $subSize = (int) round($hs * 0.5);
        $sub = $text['subline'];
        [$sl, $ss] = $sub !== '' ? self::fit($sub, $font, $maxW, 3, $subSize, (int) round($subSize * 0.6)) : [[], $subSize];
        $ctaH = $text['cta'] !== '' ? (int) round($H * 0.085) : 0;
        $badgeH = $text['badge'] !== '' ? (int) round($H * 0.06) : 0;

        $lineGap = 1.25;
        $blockH = $badgeH + ($badgeH ? (int) round($H * 0.025) : 0)
            + (int) round(count($hl) * $hs * $lineGap)
            + ($sl ? (int) round($H * 0.02) + (int) round(count($sl) * $ss * $lineGap) : 0)
            + ($ctaH ? (int) round($H * 0.035) + $ctaH : 0);
        $y = $top + max(0, (int) round(($bottom - $top - $blockH) / 2));

        if ($badgeH) {
            $y = self::pill($img, $font, $text['badge'], $W, $y, $badgeH, $accent, self::readable($secondary)) + (int) round($H * 0.025);
        }
        $y = self::lines($img, $hl, $font, $hs, $W, $y, $white, true, $lineGap);
        if ($sl) {
            $y += (int) round($H * 0.02);
            $y = self::lines($img, $sl, $font, $ss, $W, $y, $white, false, $lineGap);
        }
        if ($ctaH) {
            $y += (int) round($H * 0.035);
            self::pill($img, $font, $text['cta'], $W, $y, $ctaH, $accent, self::readable($secondary));
        }
    }

    private static function reviewLayout($img, string $font, array $text, int $W, int $top, int $bottom, int $maxW, int $white, int $accent): void
    {
        $quote = $text['headline'] !== '' ? $text['headline'] : 'تجربة رائعة، أنصح بها بشدة.';
        $size = (int) round($W * 0.058);
        [$ql, $qs] = self::fit($quote, $font, $maxW, 7, $size, (int) round($size * 0.55));
        $gap = 1.4;
        $starSize = (int) round($W * 0.06);
        $blockH = (int) round($W * 0.12) + (int) round(count($ql) * $qs * $gap) + (int) round($W * 0.04) + $starSize + (int) round($W * 0.05) + (int) round($qs * 0.9);
        $y = $top + max(0, (int) round(($bottom - $top - $blockH) / 2));
        // big quote mark
        $mark = imagettfbbox((int) round($W * 0.2), 0, $font, '“');
        imagettftext($img, (int) round($W * 0.2), 0, (int) (($W - abs($mark[2] - $mark[0])) / 2), $y + (int) round($W * 0.16), $accent, $font, '“');
        $y += (int) round($W * 0.12);
        $y = self::lines($img, $ql, $font, $qs, $W, $y, $white, false, $gap);
        $y += (int) round($W * 0.04);
        // stars
        $total = 5;
        $gapStar = (int) round($starSize * 0.3);
        $rowW = $total * $starSize + ($total - 1) * $gapStar;
        $x = (int) (($W - $rowW) / 2);
        $dim = imagecolorallocatealpha($img, 255, 255, 255, 95);
        for ($i = 0; $i < $total; $i++) {
            self::star($img, $x + (int) ($starSize / 2) + $i * ($starSize + $gapStar), $y + (int) ($starSize / 2), (int) ($starSize / 2), $i < $text['stars'] ? $accent : $dim);
        }
        $y += $starSize + (int) round($W * 0.05);
        if ($text['author'] !== '') {
            $as = (int) round($qs * 0.7);
            [$al, $as] = self::fit('— ' . $text['author'], $font, $maxW, 1, $as, (int) round($as * 0.6));
            self::lines($img, $al, $font, $as, $W, $y, $white, false, 1.2);
        }
    }

    /** library item types per template (media_items.type enum) */
    private const LIBRARY_TYPE = ['social_square' => 'social_image', 'story' => 'story', 'cover' => 'facebook_cover', 'offer_banner' => 'marketing_image', 'review_quote' => 'instagram_post'];

    /** store a rendered template as a completed library item (free: no generation, nothing charged) */
    public static function saveToLibrary(int $userId, string $template, string $png, array $text): MediaItem
    {
        if (!isset(self::LIBRARY_TYPE[$template])) {
            throw new InvalidArgumentException('Unknown template');
        }
        $info = @getimagesizefromstring($png);
        if (!$info || ($info['mime'] ?? '') !== 'image/png') {
            throw new RuntimeException('Invalid template image');
        }
        $label = $text['headline'] !== '' ? $text['headline'] : self::TEMPLATES[$template]['label'];
        $item = new MediaItem([
            'user_id' => $userId, 'type' => self::LIBRARY_TYPE[$template], 'prompt' => mb_substr($label, 0, 500),
            'aspect_ratio' => self::TEMPLATES[$template]['ratio'], 'width' => $info[0], 'height' => $info[1],
            'status' => 'generating', 'generation_stage' => 'queued', 'usage_charged' => 1,
            'generation_meta' => json_encode(['source' => 'template', 'template' => $template, 'billing' => ['source' => 'free', 'amount' => 0, 'currency' => 'USD', 'key' => 'template', 'settled' => true]]),
        ]);
        GenerationLifecycle::save($item);
        $path = GeneratedMediaFiles::write((int) $item->getAttribute('id'), $png, 'png');
        $item->setAttribute('file_path', $path);
        $item->setAttribute('thumbnail_path', $path);
        $item->setAttribute('status', 'completed');
        $item->setAttribute('generation_stage', 'completed');
        GenerationLifecycle::save($item);
        return $item;
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{0:string[],1:int} wrapped lines + final font size */
    private static function fit(string $text, string $font, int $maxW, int $maxLines, int $size, int $minSize): array
    {
        $size = max($size, $minSize);
        for ($s = $size; $s >= $minSize; $s -= 2) {
            $lines = self::wrap($text, $font, $s, $maxW);
            if (count($lines) <= $maxLines) {
                return [$lines, $s];
            }
        }
        $lines = self::wrap($text, $font, $minSize, $maxW);
        if (count($lines) > $maxLines) {
            $lines = array_slice($lines, 0, $maxLines);
            $lines[$maxLines - 1] = rtrim(mb_substr($lines[$maxLines - 1], 0, max(1, mb_strlen($lines[$maxLines - 1]) - 1))) . '…';
        }
        return [$lines, $minSize];
    }

    private static function width(string $s, string $font, int $size): int
    {
        $b = imagettfbbox($size, 0, $font, ArabicShaper::line($s));
        return $b ? abs($b[2] - $b[0]) : 0;
    }

    private static function wrap(string $text, string $font, int $size, int $maxW): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $lines = [];
        $cur = '';
        foreach ($words as $w) {
            $try = $cur === '' ? $w : $cur . ' ' . $w;
            if ($cur !== '' && self::width($try, $font, $size) > $maxW) {
                $lines[] = $cur;
                $cur = $w;
            } else {
                $cur = $try;
            }
        }
        if ($cur !== '') {
            $lines[] = $cur;
        }
        return $lines ?: [''];
    }

    private static function lines($img, array $lines, string $font, int $size, int $W, int $y, int $color, bool $shadow, float $gap): int
    {
        $shadowC = imagecolorallocatealpha($img, 0, 0, 0, 90);
        foreach ($lines as $line) {
            $vis = ArabicShaper::line($line);
            $b = imagettfbbox($size, 0, $font, $vis);
            $x = (int) (($W - abs($b[2] - $b[0])) / 2) - $b[0];
            $base = $y + $size;
            if ($shadow) {
                imagettftext($img, $size, 0, $x + 2, $base + 3, $shadowC, $font, $vis);
            }
            imagettftext($img, $size, 0, $x, $base, $color, $font, $vis);
            $y += (int) round($size * $gap);
        }
        return $y;
    }

    /** filled capsule with centered text; returns its bottom y */
    private static function pill($img, string $font, string $text, int $W, int $y, int $h, int $bg, array $fg): int
    {
        $size = (int) round($h * 0.45);
        $vis = ArabicShaper::line(mb_substr($text, 0, 60));
        $b = imagettfbbox($size, 0, $font, $vis);
        $tw = abs($b[2] - $b[0]);
        $pw = min((int) round($W * 0.9), $tw + (int) round($h * 1.1));
        $x1 = (int) (($W - $pw) / 2);
        self::roundedRect($img, $x1, $y, $x1 + $pw, $y + $h, (int) ($h / 2), $bg);
        $col = imagecolorallocate($img, $fg[0], $fg[1], $fg[2]);
        imagettftext($img, $size, 0, (int) (($W - $tw) / 2) - $b[0], $y + (int) ($h / 2 + $size * 0.36), $col, $font, $vis);
        return $y + $h;
    }

    /** logo on a white capsule, top-right; returns the y below it */
    private static function drawLogo($img, $logo, int $W, int $H): int
    {
        $lw = imagesx($logo);
        $lh = imagesy($logo);
        $th = (int) round($H * 0.075);
        $tw = (int) round($lw * ($th / max(1, $lh)));
        if ($tw > (int) round($W * 0.28)) {
            $tw = (int) round($W * 0.28);
            $th = (int) round($lh * ($tw / max(1, $lw)));
        }
        $padX = (int) round($th * 0.4);
        $padY = (int) round($th * 0.3);
        $margin = (int) round($W * 0.04);
        $x = $W - $tw - 2 * $padX - $margin;
        $y = $margin;
        self::roundedRect($img, $x, $y, $x + $tw + 2 * $padX, $y + $th + 2 * $padY, (int) round(($th + 2 * $padY) * 0.28), imagecolorallocatealpha($img, 255, 255, 255, 10));
        imagealphablending($img, true);
        imagecopyresampled($img, $logo, $x + $padX, $y + $padY, 0, 0, $tw, $th, $lw, $lh);
        return $y + $th + 2 * $padY;
    }

    private static function coverCopy($dst, $src, int $W, int $H): void
    {
        $sw = imagesx($src);
        $sh = imagesy($src);
        $scale = max($W / $sw, $H / $sh);
        $cw = (int) round($W / $scale);
        $ch = (int) round($H / $scale);
        imagecopyresampled($dst, $src, 0, 0, (int) (($sw - $cw) / 2), (int) (($sh - $ch) / 2), $W, $H, $cw, $ch);
    }

    private static function star($img, int $cx, int $cy, int $r, int $color): void
    {
        $pts = [];
        for ($i = 0; $i < 10; $i++) {
            $rad = ($i % 2 === 0) ? $r : $r * 0.45;
            $a = -M_PI / 2 + $i * M_PI / 5;
            $pts[] = (int) round($cx + $rad * cos($a));
            $pts[] = (int) round($cy + $rad * sin($a));
        }
        imagefilledpolygon($img, $pts, $color);
    }

    private static function roundedRect($img, int $x1, int $y1, int $x2, int $y2, int $r, int $color): void
    {
        $r = max(1, min($r, (int) (($x2 - $x1) / 2), (int) (($y2 - $y1) / 2)));
        imagefilledrectangle($img, $x1 + $r, $y1, $x2 - $r, $y2, $color);
        imagefilledrectangle($img, $x1, $y1 + $r, $x2, $y2 - $r, $color);
        $d = $r * 2;
        foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy]) {
            imagefilledellipse($img, $cx, $cy, $d, $d, $color);
        }
    }

    public static function rgb(string $hex, array $fallback): array
    {
        return CreativeBrandKit::validColor($hex)
            ? [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))]
            : $fallback;
    }

    private static function mix(array $a, array $b, float $t): array
    {
        $t = max(0.0, min(1.0, $t));
        return [(int) round($a[0] + ($b[0] - $a[0]) * $t), (int) round($a[1] + ($b[1] - $a[1]) * $t), (int) round($a[2] + ($b[2] - $a[2]) * $t)];
    }

    /** white or near-black text, whichever reads better on $bg */
    public static function readable(array $bg): array
    {
        $lum = (0.2126 * $bg[0] + 0.7152 * $bg[1] + 0.0722 * $bg[2]) / 255;
        return $lum > 0.62 ? [20, 24, 32] : [255, 255, 255];
    }
}
