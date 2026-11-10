<?php

use PHPUnit\Framework\TestCase;

/**
 * Every newly added customer/admin screen must be fully in the viewer's language: Arabic UI has no long English UI
 * sentence, English UI has no Arabic letter (HTML text, attributes and the strings inside the page scripts).
 *
 * Each page is rendered in a child process (tests/Support/render_page_child.php) the way public_html/index.php serves it,
 * including the UI auto-translation output buffer, once with the Arabic UI and once with the English UI.
 */
final class UiLanguageConsistencyTest extends TestCase
{
    private Database $db;
    /** @var int[] */
    private array $users = [];

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
    }

    protected function tearDown(): void
    {
        foreach ($this->users as $uid) {
            $this->db->query('DELETE FROM users WHERE id = ?', [$uid]);
        }
        $this->users = [];
    }

    private function user(string $role): int
    {
        $id = (int) $this->db->query(
            "INSERT INTO users (email, password_hash, company_name, role, status, is_active, email_verified, language, created_at)
             VALUES (?, 'x', 'Lang Check Co', ?, 'active', 1, 1, 'ar', '2026-01-01 00:00:00')",
            ['lang-' . uniqid('', true) . '@test.local', $role]
        );
        $this->users[] = $id;
        return $id;
    }

    /** @return array<string, array{0:string,1:string,2:string,3:string}> controller, method, uri, role */
    public static function pages(): array
    {
        return [
            'email growth' => ['EmailMarketingController', 'showGrowthPage', '/email-marketing/growth', 'user'],
            'monthly report' => ['MonthlyReportController', 'show', '/monthly-report', 'user'],
            'pricing intel' => ['PricingIntelController', 'page', '/pricing-intel', 'user'],
            'content plus' => ['ContentPlusController', 'index', '/content-plus', 'user'],
            'availability' => ['TripAvailabilityController', 'page', '/availability', 'user'],
            'trips today' => ['TripAvailabilityController', 'todayPage', '/trips-today', 'user'],
            'creative kit' => ['CreativeStudioController', 'kitPage', '/creative-studio/kit', 'user'],
            'seo growth' => ['SeoGrowthController', 'index', '/seo-growth', 'user'],
            'crm import' => ['CrmExtrasController', 'importPage', '/crm/import', 'user'],
            'crm quotes' => ['CrmExtrasController', 'quotesPage', '/crm/quotes', 'user'],
            'crm today' => ['CrmExtrasController', 'todayPage', '/crm/today', 'user'],
            'agency hub' => ['AgencyHubController', 'page', '/agency/hub', 'user'],
            'billing extras (admin)' => ['BillingExtrasController', 'adminPage', '/admin/billing-extras', 'admin'],
            'activity log (admin)' => ['AdminGovernanceController', 'activityPage', '/admin/activity-log', 'admin'],
            'role review (admin)' => ['AdminGovernanceController', 'rolesPage', '/admin/role-review', 'admin'],
            'owner app' => ['OwnerAppController', 'page', '/app', 'user'],
            'business type' => ['ActivationController', 'showBusinessType', '/welcome/business-type', 'user'],
        ];
    }

    /**
     * @dataProvider pages
     */
    public function testPageIsFullyInTheViewerLanguage(string $controller, string $method, string $uri, string $role): void
    {
        $uid = $this->user($role);
        $ar = $this->render('ar', $controller, $method, $uid, $uri);
        $en = $this->render('en', $controller, $method, $uid, $uri);

        $this->assertNotSame('', trim($ar), "$controller::$method rendered nothing in Arabic");
        $this->assertNotSame('', trim($en), "$controller::$method rendered nothing in English");
        $this->assertSame([], self::arabicIn($en), "$controller::$method (English UI) still has Arabic text");
        $this->assertSame([], self::longLatinSentencesIn($ar), "$controller::$method (Arabic UI) still has English sentences");
    }

    /** The printable report follows the report language, whatever language the account UI uses. */
    public function testMonthlyReportPrintPageMatchesReportLanguageInBothUiLanguages(): void
    {
        $uid = $this->user('user');
        foreach (['ar', 'en'] as $ui) {
            $arabicReport = $this->render($ui, 'MonthlyReportController', 'printPage', $uid, '/monthly-report/print', 'lang=ar');
            $englishReport = $this->render($ui, 'MonthlyReportController', 'printPage', $uid, '/monthly-report/print', 'lang=en');

            $this->assertSame([], self::longLatinSentencesIn($arabicReport), "Arabic report under $ui UI has English sentences");
            $this->assertStringContainsString('تقريرك الشهري', $arabicReport);
            $this->assertSame([], self::arabicIn($englishReport), "English report under $ui UI has Arabic text (title/heading/body must agree)");
            $this->assertStringContainsString('Your monthly report', $englishReport);
        }
    }

    public function testMonthlyReportServiceRendersEachLanguageConsistently(): void
    {
        $svc = new MonthlyReportService();
        $uid = $this->user('user');
        $en = $svc->renderHtml($svc->build($uid, 'en'), true, 'https://example.test');
        $ar = $svc->renderHtml($svc->build($uid, 'ar'), true, 'https://example.test');
        $this->assertSame([], self::arabicIn($en));
        $this->assertSame([], self::longLatinSentencesIn($ar));
    }

    // ------------------------------------------------------------------ helpers

    private function render(string $lang, string $controller, string $method, int $uid, string $uri, string $query = ''): string
    {
        $script = dirname(__DIR__) . '/Support/render_page_child.php';
        $env = array_merge(getenv(), [
            'DB_HOST' => getenv('DB_HOST') ?: '127.0.0.1',
            'DB_NAME' => TOURFECTO_TEST_DB,
            'DB_USER' => getenv('DB_USER') ?: 'root',
            'DB_PASS' => getenv('DB_PASS') !== false ? getenv('DB_PASS') : '',
        ]);
        $cmd = [PHP_BINARY, $script, $lang, $controller, $method, (string) $uid, $uri];
        if ($query !== '') {
            $cmd[] = $query;
        }
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $this->assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($p);
        $this->assertStringNotContainsString('Fatal error', $out . $err, "$controller::$method crashed: " . substr($err, 0, 300));
        return $out;
    }

    /** UI strings of a rendered page: visible text, translatable attributes and the string literals inside scripts. */
    private static function uiStrings(string $html): array
    {
        $html = preg_replace('#<style\b.*?</style>#is', '', $html) ?? $html;
        $strings = [];
        if (preg_match_all('#<script\b[^>]*>(.*?)</script>#is', $html, $scripts)) {
            foreach ($scripts[1] as $js) {
                if (strlen($js) > 400000) {
                    continue; // shared vendor bundles, not this screen
                }
                if (preg_match_all('/(["\'`])((?:\\\\.|(?!\1).){3,500})\1/su', $js, $lit)) {
                    foreach ($lit[2] as $s) {
                        $strings[] = $s;
                    }
                }
            }
        }
        $markup = preg_replace('#<script\b.*?</script>#is', '', $html) ?? $html;
        if (preg_match_all('/>([^<>]{3,})</u', $markup, $text)) {
            foreach ($text[1] as $s) {
                $strings[] = $s;
            }
        }
        if (preg_match_all('/\b(?:placeholder|title|aria-label|alt)="([^"]{3,})"/u', $markup, $attrs)) {
            foreach ($attrs[1] as $s) {
                $strings[] = $s;
            }
        }
        $out = [];
        foreach ($strings as $s) {
            $s = trim(html_entity_decode((string) preg_replace('/\s+/u', ' ', $s), ENT_QUOTES, 'UTF-8'));
            if ($s !== '') {
                $out[$s] = true;
            }
        }
        return array_keys($out);
    }

    /** @return string[] */
    private static function arabicIn(string $html): array
    {
        return array_values(array_filter(self::uiStrings($html), static fn (string $s): bool => (bool) preg_match('/\p{Arabic}/u', $s)));
    }

    /**
     * Latin-only strings of 4+ words that read as an English sentence. Brand names, CSS/JS fragments, URLs and the
     * account's own company name are not sentences, so they are skipped.
     *
     * @return string[]
     */
    private static function longLatinSentencesIn(string $html): array
    {
        $found = [];
        foreach (self::uiStrings($html) as $s) {
            if (preg_match('/\p{Arabic}/u', $s) || preg_match('/[{};=<>\\\\()\/#@_|]|https?:|\.(js|css|php)\b|Lang Check Co|Tourfecto|AI Mission Control/', $s)) {
                continue;
            }
            if (preg_match_all('/\b[A-Za-z]{2,}\b/', $s) >= 4 && preg_match('/^[A-Za-z][A-Za-z ,.\'!?:;&+\-0-9%]+$/', $s)) {
                $found[] = $s;
            }
        }
        return $found;
    }
}
