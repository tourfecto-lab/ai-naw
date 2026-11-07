<?php

use PHPUnit\Framework\TestCase;

/**
 * فحص موقع واحد: إيميلات (mailto، نص، Cloudflare، [at])، تليفونات، واتساب، سوشيال، عنوان، ونواقص الموقع. من غير شبكة (fetch مزيّف).
 */
final class SiteContactScannerTest extends TestCase
{
    private function cf(string $email, int $key = 0x5a): string
    {
        $h = sprintf('%02x', $key);
        foreach (str_split($email) as $ch) {
            $h .= sprintf('%02x', ord($ch) ^ $key);
        }
        return $h;
    }

    private function site(): array
    {
        $home = '<html><head><title>Blue Nile Tours | Luxor</title><meta name="description" content="Day tours and Nile cruises from Luxor with local guides since 2010."></head><body>'
            . '<a href="/contact-us">Contact</a> <a href="/about-us">About</a><a href="https://wa.me/201001234567?text=hi">WhatsApp</a>'
            . '<a href="https://www.facebook.com/bluenilelux">fb</a><a href="https://www.instagram.com/bluenilelux/">ig</a>'
            . '<a href="mailto:info@bluenile.test">mail</a>© 2019</body></html>';
        $contact = '<html><body><address>12 Corniche St, Luxor, Egypt</address>'
            . 'Phone: +20 10 0123 4567 <a href="tel:+20952345678">call</a> Call us 095 237 1234 '
            . 'Sales: <a class="__cf_email__" data-cfemail="' . $this->cf('sales@bluenile.test') . '">[protected]</a> '
            . 'booking [at] bluenile [dot] test  noreply@bluenile.test  logo@2x.png  ref 20240115123456 '
            . '<script type="application/ld+json">{"@type":"TravelAgency","name":"Blue Nile Tours","telephone":"+20 95 555 0000","address":{"streetAddress":"12 Corniche St","addressLocality":"Luxor","addressCountry":"EG"},"sameAs":["https://www.tiktok.com/@bluenile"]}</script>'
            . '<a href="https://goo.gl/maps/AbC123">map</a></body></html>';
        return ['https://bluenile.test/' => $home, 'https://bluenile.test/contact-us' => $contact, 'https://bluenile.test/about-us' => '<html><body>About us</body></html>'];
    }

    private function fetcher(array $pages, array &$calls = []): callable
    {
        return function (string $url) use ($pages, &$calls): ?array {
            $calls[] = $url;
            return isset($pages[$url]) ? ['body' => $pages[$url], 'url' => $url] : null;
        };
    }

    public function testNormalizeUrl(): void
    {
        $this->assertSame('https://example.com/', SiteContactScanner::normalizeUrl('example.com'));
        $this->assertSame('https://example.com/a?b=1', SiteContactScanner::normalizeUrl(' https://example.com/a?b=1 '));
        $this->assertNull(SiteContactScanner::normalizeUrl(''));
        $this->assertNull(SiteContactScanner::normalizeUrl('not a url'));
        $this->assertNull(SiteContactScanner::normalizeUrl('localhost'));
        $this->assertNull(SiteContactScanner::normalizeUrl('https://user:pw@example.com'));
    }

    public function testExtractsContactsFromHomeAndContactPage(): void
    {
        $r = SiteContactScanner::scan('bluenile.test', $this->fetcher($this->site()));
        $this->assertTrue($r['ok']);
        $this->assertSame('Blue Nile Tours', $r['name']);
        $emails = array_column($r['contacts']['emails'], 'email');
        $this->assertEqualsCanonicalizing(['info@bluenile.test', 'sales@bluenile.test', 'booking@bluenile.test'], $emails, 'mailto, Cloudflare-protected and [at] emails; noreply and image names are dropped');
        $this->assertTrue($r['contacts']['emails'][0]['own_domain']);

        $digits = array_column($r['contacts']['phones'], 'digits');
        $this->assertContains('201001234567', $digits);
        $this->assertContains('20952345678', $digits);
        $this->assertContains('20955550000', $digits, 'JSON-LD telephone');
        $this->assertNotContains('20240115123456', $digits, 'a timestamp is not a phone number');
        $this->assertSame(1, count(array_filter($digits, fn ($d) => substr($d, -9) === '001234567')), 'the same number written two ways is one number');

        $this->assertSame('+201001234567', $r['contacts']['whatsapp'][0]['number']);
        $this->assertSame('https://wa.me/201001234567', $r['contacts']['whatsapp'][0]['link']);
        $nets = array_column($r['contacts']['social'], 'network');
        $this->assertEqualsCanonicalizing(['facebook', 'instagram', 'tiktok'], $nets);
        $this->assertStringContainsString('Corniche', (string) $r['contacts']['address']);
        $this->assertSame('https://goo.gl/maps/AbC123', $r['contacts']['maps']);
    }

    public function testNeedsAndGapsComeFromTheSite(): void
    {
        $r = SiteContactScanner::scan('https://bluenile.test', $this->fetcher($this->site()));
        $ids = array_column($r['gaps'], 'id');
        $this->assertContains('no_booking', $ids);
        $this->assertContains('no_tracking', $ids);
        $this->assertContains('outdated', $ids);
        $this->assertNotContains('no_chat', $ids, 'the site has a WhatsApp link');
        $this->assertContains('missing_social', $ids);
        $this->assertNotEmpty($r['needs']);
        $this->assertNotSame('', $r['needs'][0]['service']);
        $this->assertGreaterThan(0, $r['score']);
        $this->assertLessThan(100, $r['score']);
        foreach ($r['gaps'] as $g) {
            $this->assertStringNotContainsString('{', $g['text'], 'placeholders are filled');
        }
    }

    public function testUnreachableSiteReturnsAReasonNotAnError(): void
    {
        $r = SiteContactScanner::scan('gone.test', fn () => null, fn () => 'down');
        $this->assertFalse($r['ok']);
        $this->assertSame('down', $r['status']);
        $r2 = SiteContactScanner::scan('blocked.test', fn () => null, fn () => 'blocked');
        $this->assertStringContainsString('رفض', $r2['error']);
        $this->assertFalse(SiteContactScanner::scan('???', fn () => null)['ok']);
    }

    public function testFallsBackToKnownContactPathsWhenNothingFound(): void
    {
        $calls = [];
        $pages = ['https://x.test/' => '<html><body>hello</body></html>', 'https://x.test/contact' => '<html><body>mail: <a href="mailto:hi@x.test">m</a></body></html>'];
        $r = SiteContactScanner::scan('x.test', $this->fetcher($pages, $calls));
        $this->assertSame(['hi@x.test'], array_column($r['contacts']['emails'], 'email'));
        $this->assertContains('https://x.test/contact', $calls);
    }

    public function testNeverFetchesMoreThanTheCap(): void
    {
        $calls = [];
        $links = '';
        for ($i = 0; $i < 30; $i++) {
            $links .= '<a href="/contact-' . $i . '">c</a>';
        }
        $pages = ['https://many.test/' => '<html><body>' . $links . 'a@many.test</body></html>'];
        foreach (range(0, 29) as $i) {
            $pages['https://many.test/contact-' . $i] = '<html><body>x</body></html>';
        }
        SiteContactScanner::scan('many.test', $this->fetcher($pages, $calls));
        $this->assertLessThanOrEqual(8, count($calls), 'home + up to 5 pages + sitemap, never a crawl');
    }
}
