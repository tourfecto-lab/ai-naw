<?php

use PHPUnit\Framework\TestCase;

final class PressDeskTest extends TestCase
{
    private $settings;
    private $backup = [];

    protected function setUp(): void
    {
        $this->settings = new SystemSettingsService();
        foreach (array_merge(['press_desk_token'], array_map(static fn ($n) => sprintf('press_item_%02d', $n), range(1, 25))) as $k) {
            $this->backup[$k] = $this->settings->get($k, '');
            $this->settings->set($k, '');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->backup as $k => $v) {
            $this->settings->set($k, $v);
        }
    }

    public function testOneArabicArticleWithFiveImagesAndAUniqueTrackedLinkPerSite(): void
    {
        $c = PressDesk::content();
        $this->assertNotEmpty($c['title']);
        $this->assertGreaterThanOrEqual(10, count($c['body']), 'الخبر لازم يغطي كل مجالات المنصة');
        $this->assertGreaterThan(2500, mb_strlen(implode(' ', $c['body'])), 'الخبر كامل مش مختصر');
        foreach ($c['images'] as $im) {
            $this->assertArrayHasKey('after', $im);
            $this->assertLessThanOrEqual(count($c['body']), $im['after']);
        }
        $this->assertCount(5, $c['images']);
        foreach ($c['images'] as $im) {
            $this->assertFileExists(dirname(__DIR__, 2) . '/public_html/assets/press/' . $im['file']);
            $this->assertNotEmpty($im['alt']);
        }
        $this->assertFileExists(dirname(__DIR__, 2) . '/public_html/assets/press/tourfecto-press-images.zip');
        $this->assertStringContainsString('تدريجياً', $c['note']);
        $text = $c['title'] . ' ' . $c['lead'] . ' ' . implode(' ', $c['body']);
        foreach (['الشات الذكي', 'AI chat', 'Paymob', 'لينك دفع', 'payment link', 'الدفع أونلاين', 'نشر على فيسبوك', 'إعلانات'] as $banned) {
            $this->assertStringNotContainsStringIgnoringCase($banned, $text, 'مفيش وعود بمميزات مش شغّالة: ' . $banned);
        }
        $seen = [];
        for ($n = 1; $n <= PressDesk::COUNT; $n++) {
            $l = PressDesk::link($n);
            $this->assertStringStartsWith('https://tourfecto.pro', $l);
            $this->assertStringEndsWith('utm_content=' . sprintf('%02d', $n), $l);
            $this->assertNotContains($l, $seen);
            $seen[] = $l;
            $html = PressDesk::fullHtml($n);
            $this->assertStringNotContainsString('[[', $html);
            $this->assertGreaterThanOrEqual(10, preg_match_all('/<a href="[^"]*utm_content=' . sprintf('%02d', $n) . '" rel="sponsored noopener">/', $html), 'اللينكات جوه الكلام نفسه ومخصوصة للموقع');
            $this->assertSame(substr_count($html, '<a '), substr_count($html, 'rel="sponsored noopener"'), 'كل لينك sponsored');
            $this->assertSame(5, substr_count($html, '<img src="https://tourfecto.pro/assets/press/press_'), 'الكود فيه الصور الخمسة بروابط كاملة');
            $this->assertSame(0, substr_count(PressDesk::fullHtml($n, false), '<img'));
            $text = PressDesk::fullText($n);
            $this->assertStringNotContainsString('[[', $text);
            $this->assertStringContainsString('utm_content=' . sprintf('%02d', $n), $text);
        }
        $this->assertSame('اليوم السابع', PressDesk::defaultSite(1));
        $this->assertSame('', PressDesk::defaultSite(25));
        $this->assertTrue(PressDesk::validSlot(1) && PressDesk::validSlot(25));
        $this->assertFalse(PressDesk::validSlot(0) || PressDesk::validSlot(26));
    }

    public function testTokenIsGeneratedOnceCheckedInConstantTimeAndCanBeRotated(): void
    {
        $this->assertFalse(PressDesk::validToken(''));
        $t = PressDesk::ensureToken();
        $this->assertSame(32, strlen($t));
        $this->assertSame($t, PressDesk::ensureToken());
        $this->assertTrue(PressDesk::validToken($t));
        $this->assertFalse(PressDesk::validToken(strrev($t) . 'x'));
        $this->assertFalse(PressDesk::validToken(substr($t, 0, 31)));
        $new = PressDesk::regenerateToken();
        $this->assertNotSame($t, $new);
        $this->assertFalse(PressDesk::validToken($t), 'الرابط القديم بيبطّل');
        $this->assertTrue(PressDesk::validToken($new));
    }

    public function testPublishedUrlValidation(): void
    {
        $this->assertTrue(PressDesk::cleanUrl('https://news.example.com/a/1?x=1#top')['ok']);
        $this->assertSame('https://news.example.com/a/1?x=1', PressDesk::cleanUrl('https://news.example.com/a/1?x=1#top')['url']);
        foreach (['', 'news.example.com/a', 'javascript:alert(1)', 'ftp://x.com/a', 'https://localhost/a', 'https://tourfecto.pro/blog', 'https://www.tourfectoai.pro/x', 'https://exa mple.com/', 'https://x.com/"onclick=1', str_repeat('https://a.com/', 60)] as $bad) {
            $this->assertFalse(PressDesk::cleanUrl($bad)['ok'], 'لازم يترفض: ' . $bad);
        }
    }

    public function testSaveReadClearAndProgress(): void
    {
        $this->assertSame(0, PressDesk::doneCount());
        $this->assertTrue(PressDesk::save(3, 'https://news.example.com/x', 'موقع <b>تجريبي</b>')['ok']);
        $this->assertDoesNotMatchRegularExpression('/[<>]/', PressDesk::state(3)['site'], 'الوسوم بتتشال من اسم الموقع');
        $this->assertTrue(PressDesk::save(4, 'https://other.example.org/y')['ok']);
        $this->assertFalse(PressDesk::save(99, 'https://news.example.com/x')['ok']);
        $this->assertFalse(PressDesk::save(5, 'not a url')['ok']);
        $this->assertSame(2, PressDesk::doneCount());
        $this->assertSame('https://news.example.com/x', PressDesk::state(3)['url']);
        $this->assertNull(PressDesk::state(5));
        PressDesk::clear(3);
        $this->assertNull(PressDesk::state(3));
        $this->assertSame(1, PressDesk::doneCount());
    }

    public function testInspectFindsOurLinkItsRelAndNoindex(): void
    {
        $good = '<html><body><p>خبر</p><a href="https://tourfecto.pro/features?utm_source=news&amp;utm_medium=pr&amp;utm_campaign=launch&amp;utm_content=02" rel="sponsored noopener">Tourfecto</a></body></html>';
        $r = PressDesk::inspect($good, "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\n", 2);
        $this->assertTrue($r['has_link']);
        $this->assertTrue($r['sponsored']);
        $this->assertFalse($r['noindex']);

        $noRel = '<a href="https://tourfecto.pro/?utm_content=07">x</a>';
        $r = PressDesk::inspect($noRel, '', 7);
        $this->assertTrue($r['has_link']);
        $this->assertFalse($r['sponsored']);

        $multi = '<a href="https://tourfecto.pro/features/a?utm_content=05" rel="sponsored">a</a> <a href="https://tourfecto.pro/features/b?utm_content=05">b</a>';
        $r = PressDesk::inspect($multi, '', 5);
        $this->assertSame(2, $r['links']);
        $this->assertSame(1, $r['links_sponsored']);
        $this->assertFalse($r['sponsored'], 'كل اللينكات لازم تكون sponsored');

        $unified = '<a href="https://tourfecto.pro/?utm_source=news&amp;utm_content=pr" rel="sponsored noopener">a</a> <a href="https://tourfecto.pro/features/x?utm_source=news&amp;utm_content=pr" rel="sponsored">b</a>';
        $r = PressDesk::inspect($unified, '', 12);
        $this->assertSame(2, $r['links'], 'الكود الموحّد (utm_content=pr) بيتحسب لأي خانة');
        $this->assertTrue($r['sponsored']);

        $wrong = '<a href="https://tourfecto.pro/?utm_content=08" rel="nofollow">x</a>';
        $this->assertFalse(PressDesk::inspect($wrong, '', 7)['has_link'], 'لينك خبر تاني مايتحسبش');

        $other = '<a href="https://example.com/?utm_content=07" rel="nofollow">x</a>';
        $this->assertFalse(PressDesk::inspect($other, '', 7)['has_link'], 'لازم اللينك يكون على tourfecto.pro');

        $noindex = '<html><head><meta name="robots" content="noindex, follow"></head><a href="https://tourfecto.pro/?utm_content=09" rel="nofollow">x</a></html>';
        $this->assertTrue(PressDesk::inspect($noindex, '', 9)['noindex']);
        $this->assertTrue(PressDesk::inspect('<a href="https://tourfecto.pro/?utm_content=09">x</a>', "HTTP/1.1 200\r\nX-Robots-Tag: noindex\r\n", 9)['noindex']);
    }

    public function testVerifyNeedsAPublishedUrlAndIsSsrfSafe(): void
    {
        $this->assertFalse(PressDesk::verify(1)['ok']);
        // رابط على عنوان داخلي: SafeHttp لازم يمنعه ومايتجابش
        $this->settings->set('press_item_01', json_encode(['url' => 'http://127.0.0.1/admin', 'at' => date('Y-m-d H:i:s')]));
        $r = PressDesk::verify(1);
        $this->assertFalse($r['reachable']);
        $this->assertStringContainsString('blocked', (string) $r['error']);
    }
}
