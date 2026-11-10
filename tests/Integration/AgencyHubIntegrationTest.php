<?php
/**
 * Agency hub: health, branding validation, invoices (idempotent), bulk reports (idempotent), cross-tenant isolation, CSRF.
 * Needs migration 2026_11_09_000040_agency_hub.sql; skipped when the tables are missing.
 */
use PHPUnit\Framework\TestCase;

final class AgencyHubIntegrationTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static bool $checked = false;
    private const OWN = 998110, CL1 = 998111, CL2 = 998112, OWN_B = 998113, CL_B = 998114;
    private const AG = 998210, AG_B = 998211;
    private array $pushed = [];

    private function db(): ?PDO
    {
        if (!self::$checked) {
            self::$checked = true;
            try {
                $d = Database::getInstance();
                $p = new ReflectionProperty(Database::class, 'connection');
                $p->setAccessible(true);
                $c = $p->getValue($d);
                if ($c instanceof PDO && $c->query("SHOW TABLES LIKE 'agency_bulk_items'")->fetchAll() && $c->query("SHOW TABLES LIKE 'agency_invoices'")->fetchAll() && $c->query("SHOW TABLES LIKE 'agency_settings'")->fetchAll()) {
                    self::$pdo = $c;
                }
            } catch (Throwable $e) {
            }
        }
        return self::$pdo;
    }

    protected function setUp(): void
    {
        if (!$this->db()) {
            $this->markTestSkipped('agency hub tables missing');
        }
        $this->cleanup();
        foreach ([[self::OWN, 'hub-own'], [self::CL1, 'hub-c1'], [self::CL2, 'hub-c2'], [self::OWN_B, 'hub-ownb'], [self::CL_B, 'hub-cb']] as [$id, $n]) {
            self::$pdo->exec("INSERT INTO users (id, email, password, company_name, created_at) VALUES ($id, '$n@tourfecto.test', 'x', '$n', NOW())");
        }
        self::$pdo->exec("INSERT INTO agencies (id, owner_user_id, name, slug, status) VALUES (" . self::AG . ", " . self::OWN . ", 'Alpha', 'hub-alpha', 'active'), (" . self::AG_B . ", " . self::OWN_B . ", 'Beta', 'hub-beta', 'active')");
        self::$pdo->exec("INSERT INTO agency_clients (agency_id, client_user_id, status) VALUES (" . self::AG . ", " . self::CL1 . ", 'active'), (" . self::AG . ", " . self::CL2 . ", 'active'), (" . self::AG_B . ", " . self::CL_B . ", 'active')");
        self::$pdo->exec("INSERT INTO subscriptions (user_id, plan_name, status, price, currency, ai_credits, ai_credits_used) VALUES (" . self::CL1 . ", 'starter', 'active', 100, 'USD', 100, 95)");
        $this->pushed = [];
    }

    protected function tearDown(): void
    {
        if (self::$pdo) {
            $this->cleanup();
        }
        unset($_SESSION['user'], $_POST['csrf_token'], $_POST['kind'], $_SERVER['CONTENT_TYPE']);
    }

    private function cleanup(): void
    {
        $ids = '998110,998111,998112,998113,998114';
        foreach (['agency_bulk_items', 'agency_invoices', 'agency_settings', 'agency_branding', 'agency_clients'] as $t) {
            self::$pdo->exec("DELETE FROM $t WHERE agency_id IN (998210, 998211)");
        }
        self::$pdo->exec("DELETE FROM subscriptions WHERE user_id IN ($ids)");
        self::$pdo->exec('DELETE FROM agencies WHERE id IN (998210, 998211)');
        self::$pdo->exec("DELETE FROM users WHERE id IN ($ids)");
    }

    private function svc(): AgencyHubService
    {
        return new AgencyHubService(null, fn () => ['success' => true], function ($c, $p) {
            $this->pushed[] = $p;
        });
    }

    public function testHealthStatusesAndIsolation(): void
    {
        $h = $this->svc()->clientHealth(self::AG);
        $this->assertSame(2, $h['counts']['total']);
        $by = array_column($h['clients'], null, 'client_user_id');
        $codes = array_map(fn ($r) => $r['code'], $by[self::CL1]['reasons']);
        $this->assertContains('usage_high', $codes);
        $this->assertSame('red', $by[self::CL2]['health']);
        $this->assertTrue($by[self::CL2]['needs_attention']);
        $this->assertArrayNotHasKey(self::CL_B, $by);
    }

    public function testHealthEmptyAgency(): void
    {
        $h = $this->svc()->clientHealth(1);
        $this->assertSame(0, $h['counts']['total']);
        $this->assertSame([], $h['clients']);
    }

    public function testBrandingValidation(): void
    {
        $this->assertFalse(AgencyHubService::validateBranding(['logo_url' => 'http://x.com/a.png'])['ok']);
        $this->assertFalse(AgencyHubService::validateBranding(['color' => 'red'])['ok']);
        $this->assertFalse(AgencyHubService::validateBranding(['support_email' => 'nope'])['ok']);
        $ok = AgencyHubService::validateBranding(['logo_url' => 'https://x.com/a.png', 'color' => '#aabbcc', 'sender_name' => "Acme\r\nBcc: x"]);
        $this->assertTrue($ok['ok']);
        $this->assertStringNotContainsString("\n", $ok['value']['sender_name']);
    }

    public function testPreviewUsesBrandingWithoutSaving(): void
    {
        $r = $this->svc()->previewHtml(self::AG, ['logo_url' => 'https://x.com/a.png', 'color' => '#aabbcc', 'sender_name' => 'Acme']);
        $this->assertTrue($r['ok']);
        $this->assertStringContainsString('https://x.com/a.png', $r['html']);
        $this->assertStringContainsString('Alpha', $r['html']);
        $this->assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM agency_branding WHERE agency_id = ' . self::AG)->fetchColumn());
    }

    public function testInvoiceMarkupAndIdempotency(): void
    {
        $s = $this->svc();
        $this->assertTrue($s->saveMarkup(self::AG, 20)['ok']);
        $this->assertFalse($s->saveMarkup(self::AG, 900)['ok']);
        $link = (int) self::$pdo->query('SELECT id FROM agency_clients WHERE client_user_id = ' . self::CL1)->fetchColumn();
        $a = $s->issueInvoice(self::AG, $link, '2026-10');
        $this->assertTrue($a['ok']);
        $this->assertEquals(120.0, (float) $a['invoice']['total_amount']);
        $b = $s->issueInvoice(self::AG, $link, '2026-10');
        $this->assertTrue($b['already']);
        $this->assertSame(1, (int) self::$pdo->query('SELECT COUNT(*) FROM agency_invoices WHERE agency_id = ' . self::AG)->fetchColumn());
        $this->assertTrue($s->setInvoiceStatus(self::AG, (int) $a['invoice']['id'], 'paid')['ok']);
        $this->assertFalse($s->setInvoiceStatus(self::AG, (int) $a['invoice']['id'], 'void')['ok']);
        $this->assertNull($s->invoice(self::AG_B, (int) $a['invoice']['id']));
    }

    public function testInvoiceWithoutPricedSubscriptionRejected(): void
    {
        $link = (int) self::$pdo->query('SELECT id FROM agency_clients WHERE client_user_id = ' . self::CL2)->fetchColumn();
        $this->assertFalse($this->svc()->issueInvoice(self::AG, $link, '2026-10')['ok']);
    }

    public function testCrossTenantAccessDenied(): void
    {
        $s = $this->svc();
        $linkB = (int) self::$pdo->query('SELECT id FROM agency_clients WHERE client_user_id = ' . self::CL_B)->fetchColumn();
        $this->assertFalse($s->issueInvoice(self::AG, $linkB)['ok']);
        $this->assertNull($s->clientLink(self::AG, $linkB));
        $this->assertFalse($s->ownsAgency(self::OWN, self::AG_B));
        $this->assertTrue($s->ownsAgency(self::OWN, self::AG));
        $this->assertNull($s->bulkResultHtml(self::AG, self::CL_B, 'monthly_report', '2026-10'));
    }

    public function testBulkIsIdempotent(): void
    {
        $s = $this->svc();
        $this->assertSame(2, $s->enqueueBulk(self::AG, 'monthly_report', '2026-10')['queued']);
        $r2 = $s->enqueueBulk(self::AG, 'monthly_report', '2026-10');
        $this->assertSame(0, $r2['queued']);
        $this->assertSame(2, $r2['existing']);
        $this->assertCount(2, $this->pushed);
        $this->assertFalse($s->enqueueBulk(self::AG, 'bogus')['ok']);
        $this->assertSame('done', $s->processItem(self::AG, self::CL1, 'monthly_report', '2026-10')['status']);
        $this->assertSame('skipped', $s->processItem(self::AG, self::CL1, 'monthly_report', '2026-10')['status']);
        $this->assertNotNull($s->bulkResultHtml(self::AG, self::CL1, 'monthly_report', '2026-10'));
    }

    public function testBulkSkipsRemovedAndForeignClients(): void
    {
        $s = $this->svc();
        $s->enqueueBulk(self::AG, 'seo_summary', '2026-10');
        self::$pdo->exec('DELETE FROM agency_clients WHERE client_user_id = ' . self::CL2);
        $this->assertSame('skipped', $s->processItem(self::AG, self::CL2, 'seo_summary', '2026-10')['status']);
        $this->assertSame('skipped', $s->processItem(self::AG, self::CL_B, 'seo_summary', '2026-10')['status']);
    }

    public function testBulkEmptyState(): void
    {
        self::$pdo->exec('DELETE FROM agency_clients WHERE agency_id = ' . self::AG);
        $this->assertFalse($this->svc()->enqueueBulk(self::AG, 'monthly_report')['ok']);
    }

    public function testControllerRequiresCsrfAndOwnership(): void
    {
        $_SESSION['user'] = ['id' => self::OWN, 'role' => 'agency_owner', 'company_name' => 'T'];
        unset($_POST['csrf_token'], $_GET['csrf_token'], $_REQUEST['csrf_token'], $_SERVER['HTTP_X_CSRF_TOKEN']);
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $_POST['kind'] = 'monthly_report';
        $r = (new AgencyHubController())->bulkRun(['id' => self::AG]);
        $this->assertFalse($r['success'] ?? true);
        $this->assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM agency_bulk_items WHERE agency_id = ' . self::AG)->fetchColumn());

        $_POST['csrf_token'] = Csrf::token();
        $r2 = (new AgencyHubController())->bulkRun(['id' => self::AG_B]);
        $this->assertFalse($r2['success'] ?? true);
        $this->assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM agency_bulk_items WHERE agency_id = ' . self::AG_B)->fetchColumn());
        $h = (new AgencyHubController())->health(['id' => self::AG_B]);
        $this->assertFalse($h['success'] ?? true);
    }
}
