<?php

/**
 * Public blog + hosted blog regressions: single-language article SEO tags, URL encoding of Arabic slugs,
 * admin save validation, the view counter not touching "last modified", hosted slug collisions with long Arabic
 * slugs (byte-wise substr used to cut a character in half), RTL arrows and lazy images.
 */

use PHPUnit\Framework\TestCase;

final class BlogReviewRegressionTest extends TestCase
{
    private const SITE = 987651;
    private array $savedPost = [];
    private array $savedServer = [];

    protected function setUp(): void
    {
        $this->savedPost = $_POST;
        $this->savedServer = $_SERVER;
        $pdo = Database::getInstance()->getConnection();
        $this->assertSame(TOURFECTO_TEST_DB, (string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $_POST = $this->savedPost;
        $_SERVER = $this->savedServer;
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $pdo = Database::getInstance()->getConnection();
        $pdo->exec("DELETE FROM blog_posts WHERE slug LIKE 'zz-blogreg-%'");
        new HostedBlogService(); // makes sure the hosted tables exist
        $pdo->exec('DELETE FROM hosted_blog_posts WHERE website_id = ' . self::SITE);
        $pdo->exec('DELETE FROM hosted_blogs WHERE website_id = ' . self::SITE);
    }

    private function admin(): AdminInsightsController
    {
        $c = new AdminInsightsController();
        foreach (['authenticated' => true, 'user' => ['id' => 1, 'role' => 'admin']] as $prop => $value) {
            $r = new ReflectionProperty(Controller::class, $prop);
            $r->setAccessible(true);
            $r->setValue($c, $value);
        }
        return $c;
    }

    public function testBlogPathPercentEncodesArabicSlugs(): void
    {
        $this->assertSame('/blog/' . rawurlencode('رحلات-الغردقة'), MarketingController::blogPath('رحلات-الغردقة'));
        $this->assertStringNotContainsString('رحلات', MarketingController::blogPath('رحلات-الغردقة'));
    }

    public function testAbsoluteUrlForCoverImages(): void
    {
        $base = PublicLayout::baseUrl();
        $this->assertSame($base . '/uploads/a.jpg', MarketingController::absoluteUrl('/uploads/a.jpg'));
        $this->assertSame('https://cdn.example.com/a.jpg', MarketingController::absoluteUrl('https://cdn.example.com/a.jpg'));
        $this->assertNull(MarketingController::absoluteUrl('javascript:alert(1)'));
        $this->assertNull(MarketingController::absoluteUrl('//evil.example/a.jpg'));
        $this->assertNull(MarketingController::absoluteUrl(''));
    }

    public function testSingleLanguageArticleHasNoFakeHreflangAndAPlainCanonical(): void
    {
        $path = '/blog/' . rawurlencode('مقال');
        $html = PublicLayout::render(['title' => 'x', 'description' => 'd', 'path' => $path, 'body' => '<p>b</p>', 'singleLang' => true, 'contentLang' => 'en']);
        $this->assertStringNotContainsString('rel="alternate" hreflang=', $html);
        $this->assertStringContainsString('rel="canonical" href="' . PublicLayout::baseUrl() . $path . '"', $html);
        $this->assertStringContainsString('content="en_US"', $html);
        // ordinary pages keep both language versions
        $page = PublicLayout::render(['title' => 'x', 'description' => 'd', 'path' => '/features', 'body' => '<p>b</p>']);
        $this->assertStringContainsString('rel="alternate" hreflang="ar"', $page);
        $this->assertStringContainsString('rel="alternate" hreflang="en"', $page);
    }

    public function testViewCounterDoesNotBumpLastModified(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Controllers/MarketingController.php');
        $this->assertStringContainsString('SET views = views + 1, updated_at = updated_at', $src);
        $pdo = Database::getInstance()->getConnection();
        $pdo->exec("INSERT INTO blog_posts (slug, lang, title, body, status, published_at, updated_at) VALUES ('zz-blogreg-views','ar','t','b','published',NOW(),'2020-01-01 00:00:00')");
        $id = (int) $pdo->lastInsertId();
        $pdo->exec('UPDATE blog_posts SET views = views + 1, updated_at = updated_at WHERE id = ' . $id);
        $this->assertSame('2020-01-01 00:00:00', (string) $pdo->query('SELECT updated_at FROM blog_posts WHERE id = ' . $id)->fetchColumn());
    }

    public function testPublishingWithoutABodyIsRejectedButDraftIsFine(): void
    {
        $_POST = ['title' => 'zz-blogreg-empty', 'slug' => 'zz-blogreg-empty', 'lang' => 'en', 'status' => 'published', 'body' => '   '];
        $res = $this->admin()->blogSave();
        $this->assertFalse($res['success'] ?? true);

        $_POST['status'] = 'draft';
        $this->assertTrue($this->admin()->blogSave()['success'] ?? false);
    }

    public function testEditingAMissingPostFailsAndSlugUrlIsEncoded(): void
    {
        $_POST = ['title' => 'x', 'slug' => 'zz-blogreg-x', 'body' => 'b', 'status' => 'draft'];
        $res = $this->admin()->blogSave(['id' => 99999999]);
        $this->assertFalse($res['success'] ?? true);

        $_POST = ['title' => 'مقال', 'slug' => 'zz-blogreg-مقال', 'body' => 'b', 'status' => 'draft'];
        $ok = $this->admin()->blogSave();
        $this->assertTrue($ok['success'] ?? false);
        $this->assertStringNotContainsString('مقال', (string) $ok['data']['url']);
    }

    public function testSameSlugSameLanguageIsRejected(): void
    {
        $_POST = ['title' => 'a', 'slug' => 'zz-blogreg-dup', 'body' => 'b', 'status' => 'draft', 'lang' => 'ar'];
        $this->assertTrue($this->admin()->blogSave()['success'] ?? false);
        $this->assertFalse($this->admin()->blogSave()['success'] ?? true);
        $_POST['lang'] = 'en'; // same slug in the other language is allowed by the unique key
        $this->assertTrue($this->admin()->blogSave()['success'] ?? false);
    }

    public function testHostedSlugCollisionWithLongArabicSlugKeepsValidUtf8(): void
    {
        $pdo = Database::getInstance()->getConnection();
        $pdo->exec('INSERT INTO hosted_blogs (website_id, user_id, handle) VALUES (' . self::SITE . ", 1, 'zz-blogreg-hb')");
        $svc = new HostedBlogService();
        $title = str_repeat('رحلة', 40); // slug is cut to 120 Arabic chars (240 bytes)
        $first = $svc->publish(self::SITE, ['title' => $title, 'content_html' => '<p>نص</p>']);
        $this->assertTrue($first['success'] ?? false);
        // a different article wants the same slug: it must get a suffixed, valid UTF-8 slug
        $second = $svc->publish(self::SITE, ['title' => $title, 'content_html' => '<p>نص تاني</p>', 'article_id' => 987651]);
        $this->assertTrue($second['success'] ?? false, (string) ($second['error'] ?? ''));
        $this->assertNotSame($first['url'], $second['url']);
        $slugs = $pdo->query('SELECT slug FROM hosted_blog_posts WHERE website_id = ' . self::SITE)->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(2, $slugs);
        foreach ($slugs as $s) {
            $this->assertTrue(mb_check_encoding((string) $s, 'UTF-8'));
        }
    }

    public function testHostedArrowsFollowTextDirection(): void
    {
        $this->assertSame('→', HostedBlogController::arrow('ar', 'back'));
        $this->assertSame('←', HostedBlogController::arrow('ar', 'next'));
        $this->assertSame('←', HostedBlogController::arrow('en', 'back'));
        $this->assertSame('→', HostedBlogController::arrow('en', 'next'));
    }

    public function testHostedBodyImagesAreLazyButExistingLoadingIsKept(): void
    {
        $out = HostedBlogController::lazyImages('<p><img src="/a.jpg" alt="a"><img loading="eager" src="/b.jpg"></p>');
        $this->assertStringContainsString('<img loading="lazy" decoding="async" src="/a.jpg" alt="a">', $out);
        $this->assertStringContainsString('<img loading="eager" src="/b.jpg">', $out);
    }
}
