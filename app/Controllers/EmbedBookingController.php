<?php

/**
 * Tourfecto - توفر الرحلة للعميل + ويدجت الحجز المضمّن (بدون تسجيل دخول)
 *
 *   GET /sites/{slug}/tours/{tourSlug}/availability?from=&to=   التواريخ المتاحة والمقاعد المتبقية (JSON، بدون بيانات داخلية)
 *   GET /embed/{slug}/tours/{tourSlug}                          صفحة الـ iframe: بتتحمّل بس من الدومينات المسموحة (frame-ancestors)
 * لا أسرار في الصفحة، ولا سكربت inline (CSP صارم)، والحجز نفسه بيتم على نفس endpoint الموقع.
 */
class EmbedBookingController extends Controller
{
    /** @return array{site:array,product:array}|null */
    private function resolve(string $slug, string $tourSlug): ?array
    {
        $site = $this->db->query("SELECT id, user_id, slug, status FROM generated_websites WHERE slug = ? AND status = 'published' LIMIT 1", [$slug])[0] ?? null;
        if (!$site) {
            return null;
        }
        $product = $this->db->query('SELECT id, name, price, currency FROM crm_products WHERE user_id = ? AND website_id = ? AND tour_slug = ? AND is_active = 1 LIMIT 1', [(int) $site['user_id'], (int) $site['id'], $tourSlug])[0] ?? null;
        return $product ? ['site' => $site, 'product' => $product] : null;
    }

    public function availability(array $params = []): array
    {
        if ($g = $this->rateLimitGuard('ip', 'site_availability', 120, 60)) {
            return $g;
        }
        $r = $this->resolve((string) ($params['slug'] ?? ''), (string) ($params['tourSlug'] ?? ''));
        if (!$r) {
            return $this->error('الرحلة غير متاحة', 404);
        }
        $from = (string) $this->get('from', date('Y-m-d'));
        $to = (string) $this->get('to', date('Y-m-d', strtotime('+90 days')));
        if (!InventoryService::isValidDate($from) || !InventoryService::isValidDate($to) || $to < $from || (strtotime($to) - strtotime($from)) / 86400 > 190) {
            return $this->error('فترة غير صالحة', 422);
        }
        if ($from < date('Y-m-d')) {
            $from = date('Y-m-d');
        }
        $dates = (new TripAvailabilityService($this->db))->publicDates((int) $r['site']['user_id'], (int) $r['product']['id'], $from, $to);
        return $this->success(['dates' => $dates]);
    }

    public function frame(array $params = []): array
    {
        $slug = (string) ($params['slug'] ?? '');
        $tour = (string) ($params['tourSlug'] ?? '');
        $r = $this->resolve($slug, $tour);
        $widget = $r ? (new TripAvailabilityService($this->db))->widgetSettings((int) $r['site']['user_id']) : ['enabled' => false, 'domains' => []];
        $ancestors = $r ? TripAvailabilityService::frameAncestors($widget) : "'none'";
        $lang = (string) $this->get('lang', 'ar') === 'en' ? 'en' : 'ar';

        if (!headers_sent()) {
            header_remove('X-Frame-Options');
            header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; form-action 'none'; base-uri 'none'; frame-ancestors " . $ancestors);
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
            header('Referrer-Policy: no-referrer');
        }
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        if (!$r || $ancestors === "'none'") {
            http_response_code($r ? 403 : 404);
            echo '<!doctype html><meta charset="utf-8"><title>Booking</title><p style="font:14px sans-serif;padding:12px">' . ($lang === 'en' ? 'Booking widget is not available.' : 'ويدجت الحجز غير متاح.') . '</p>';
            exit;
        }
        $base = '/sites/' . rawurlencode($slug) . '/tours/' . rawurlencode($tour);
        echo '<!doctype html><html lang="' . $lang . '" dir="' . ($lang === 'en' ? 'ltr' : 'rtl') . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $e($r['product']['name']) . '</title><link rel="stylesheet" href="/assets/css/tf-booking-frame.css"></head><body>'
            . '<div id="tfw" data-base="' . $e($base) . '" data-lang="' . $lang . '" data-name="' . $e($r['product']['name']) . '" data-price="' . $e($r['product']['price']) . '" data-currency="' . $e($r['product']['currency']) . '"></div>'
            . '<script src="/assets/js/tf-booking-frame.js"></script></body></html>';
        exit;
    }
}
