<?php

use PHPUnit\Framework\TestCase;

/** كل قالب موقع جاهز: يتولّد من غير warnings، من غير حقول فاضية، من غير أسعار/تراخيص مخترعة، ومن غير صور خارجية. */
final class SiteTemplatesTest extends TestCase
{
    private array $savedSession = [];

    protected function setUp(): void
    {
        $this->savedSession = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->savedSession;
    }

    public static function combos(): array
    {
        $out = [];
        foreach (SiteTemplateCatalog::KEYS as $k) {
            foreach (['ar', 'en'] as $l) {
                $out["$k/$l"] = [$k, $l];
            }
        }
        return $out;
    }

    private static function strings($v, array &$out, string $path = ''): void
    {
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                self::strings($x, $out, $path . '/' . $k);
            }
        } elseif (is_string($v)) {
            $out[$path] = $v;
        }
    }

    /** @dataProvider combos */
    public function testRendersWithoutWarningsAndWithCompleteContent(string $key, string $lang): void
    {
        $warnings = [];
        set_error_handler(function ($no, $str) use (&$warnings) {
            $warnings[] = $str;
            return true;
        });
        try {
            $r = SiteTemplateCatalog::render($key, $lang);
            $json = json_encode($r['content'], JSON_UNESCAPED_UNICODE);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $warnings);
        $this->assertNotFalse($json);
        $c = $r['content'];

        foreach (['business_name', 'tagline', 'hero_headline', 'hero_subtext', 'about_title', 'about_text', 'cta_text', 'industry', 'language'] as $f) {
            $this->assertNotSame('', trim((string) ($c[$f] ?? '')), "$key/$lang empty $f");
        }
        $itemsKey = $c['industry'] === 'hotel' ? 'rooms' : 'tours';
        $this->assertCount(3, $c[$itemsKey]);
        $slugs = [];
        foreach ($c[$itemsKey] as $it) {
            $req = $itemsKey === 'rooms' ? ['name', 'slug', 'short_description', 'capacity', 'size'] : ['name', 'slug', 'short_description', 'duration', 'group_size'];
            foreach ($req as $f) {
                $this->assertNotSame('', trim((string) ($it[$f] ?? '')), "$key/$lang item empty $f");
            }
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $it['slug']);
            $slugs[] = $it['slug'];
            // سعر فاضي أو موجب، وأي عنصر قابل للحجز الأونلاين لازم يكون له سعر موجب
            $price = trim((string) $it['price']);
            $this->assertTrue($price === '' || (float) $price > 0, 'zero price');
            if (!empty($it['online_booking'])) {
                $this->assertGreaterThan(0, (float) $price, 'bookable item without price');
            }
            $this->assertEmpty($it['image_url']);
        }
        $this->assertSame($slugs, array_values(array_unique($slugs)));
        $this->assertGreaterThanOrEqual(4, count($c['faq']));
        foreach ($c['faq'] as $f) {
            $this->assertNotSame('', trim($f['q'] . $f['a']));
            $this->assertNotSame('', trim($f['q']));
            $this->assertNotSame('', trim($f['a']));
        }
        $kit = $r['kit'];
        $this->assertCount(8, $kit['blog_calendar']);
        $this->assertGreaterThanOrEqual(8, count($kit['social_posts']));
        $this->assertStringContainsString('{name}', $kit['review_request']);
        $this->assertStringContainsString('{link}', $kit['review_request']);
        $this->assertCount(5, $r['pages']);
    }

    /** @dataProvider combos */
    public function testNoInventedFactsNoHotlinksNoLeftoverTokens(string $key, string $lang): void
    {
        $r = SiteTemplateCatalog::render($key, $lang);
        $all = [];
        self::strings($r['content'], $all);
        self::strings($r['kit'], $all);
        foreach ($all as $path => $s) {
            $this->assertStringNotContainsString('{{', $s, $path);
            $this->assertDoesNotMatchRegularExpression('~https?://|//[a-z0-9.-]+\.[a-z]{2,}|\.(png|jpe?g|webp|gif|svg)\b~i', $s, "hotlink at $path");
            // أي رقم جنب عملة = سعر مخترع
            $this->assertDoesNotMatchRegularExpression('/\d\s*(\$|USD|EUR|EGP|SAR|AED|جنيه|دولار|ريال|درهم|يورو)|(\$|USD|EUR|EGP|SAR|AED)\s*\d/iu', $s, "price at $path");
            $this->assertDoesNotMatchRegularExpression('/licen[cs]|accredit|award|certified|ترخيص|رخصة|جائزة|جوائز|معتمد من|حاصل على/iu', $s, "licence/award claim at $path");
            if ($lang === 'en') {
                $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $s, "arabic in en at $path");
            }
        }
        // الأسعار والتراخيص اتفحصت في kit (بما فيها owner_tips) كمان
        $this->assertTrue(SiteTemplateCatalog::containsMarker($r['content']['business_name']));
    }

    public function testPublishBlockedUntilSampleTextReplacedAndContactAdded(): void
    {
        $c = SiteTemplateCatalog::render('day_trips', 'en')['content'];
        $this->assertNotNull(SiteTemplateCatalog::publishBlocker($c));

        $json = str_replace([SiteTemplateCatalog::MARK_EN . ' ', SiteTemplateCatalog::MARK_EN], '', json_encode($c, JSON_UNESCAPED_UNICODE));
        $clean = json_decode($json, true);
        $this->assertNotNull(SiteTemplateCatalog::publishBlocker($clean), 'contact still missing');
        $clean['contact']['whatsapp'] = '+201000000000';
        $this->assertNull(SiteTemplateCatalog::publishBlocker($clean));
        // موقع مش من قالب مش بيتأثر
        $this->assertNull(SiteTemplateCatalog::publishBlocker(['business_name' => '[Sample] x']));
    }

    public function testUnknownTemplateAndLanguageFallback(): void
    {
        $this->assertNull(SiteTemplateCatalog::render('nope', 'ar'));
        $this->assertNull(SiteTemplateCatalog::render('../x', 'ar'));
        $this->assertSame('en', SiteTemplateCatalog::render('restaurant', 'fr')['language']);
        $this->assertSame('small_hotel', SiteTemplateCatalog::keyForBusinessType('hotel'));
        $this->assertSame('hotel', SiteTemplateCatalog::render('small_hotel', 'ar')['content']['industry']);
        $this->assertCount(6, SiteTemplateCatalog::listAll('ar'));
    }

    public function testCreateFromTemplateSavesOwnedDraft(): void
    {
        $db = Database::getInstance();
        $pdo = $db->getConnection();
        $email = 'tpl-' . bin2hex(random_bytes(4)) . '@example.test';
        $pdo->prepare('INSERT INTO users (email, password, first_name, last_name, company_name, role) VALUES (?, ?, ?, ?, ?, ?)')->execute([$email, 'x', 'T', 'T', 'TplCo', 'client']);
        $uid = (int) $pdo->lastInsertId();
        try {
            $svc = new WebsiteBuilderService();
            $bad = $svc->createFromTemplate($uid, 'nope', 'ar');
            $this->assertFalse($bad['success']);
            $res = $svc->createFromTemplate($uid, 'small_hotel', 'ar');
            $this->assertTrue($res['success'], json_encode($res));
            $row = $pdo->query('SELECT user_id, status, content_json FROM generated_websites WHERE id = ' . (int) $res['website']['id'])->fetch(PDO::FETCH_ASSOC);
            $this->assertSame($uid, (int) $row['user_id']);
            $this->assertSame('draft', $row['status']);
            $this->assertSame('small_hotel', json_decode($row['content_json'], true)['_template']['key']);
            $this->assertFalse($svc->createFromTemplate(0, 'small_hotel', 'ar')['success']);
        } finally {
            $pdo->exec('DELETE FROM generated_websites WHERE user_id = ' . $uid);
            $pdo->exec('DELETE FROM users WHERE id = ' . $uid);
        }
    }
}
