<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/AutoFix/FixCapability.php';
require_once __DIR__ . '/../../app/Services/AutoFix/EdgeRules.php';

/** robots.txt المنشور من خلال الموصل: دمج بوتات AI من غير ما يتمس الموجود، ورفض أي حاجة تقفل الموقع أو تحقن كود. */
final class EdgeRobotsTxtTest extends TestCase
{
    private const CURRENT = "User-agent: *\nAllow: /\nDisallow: /admin.php\nUser-agent: GPTBot\nAllow: /\nSitemap: https://example.com/sitemap.xml\n";

    public function testMergeKeepsExistingRulesAndAddsOnlyMissingBots(): void
    {
        $out = EdgeRules::mergeRobotsTxt(self::CURRENT, ['GPTBot', 'ClaudeBot', 'Claude-SearchBot'], 'example.com');
        $this->assertStringContainsString('Disallow: /admin.php', $out);
        $this->assertStringContainsString('Sitemap: https://example.com/sitemap.xml', $out);
        $this->assertSame(1, substr_count(strtolower($out), 'user-agent: gptbot'), 'بوت موجود ما يتكررش');
        $this->assertStringContainsString("User-agent: ClaudeBot\nAllow: /", $out);
        $this->assertStringContainsString("User-agent: Claude-SearchBot\nAllow: /", $out);
    }

    public function testMergeIgnoresUnknownBotNames(): void
    {
        $out = EdgeRules::mergeRobotsTxt(self::CURRENT, ['Evil<bot>', 'NotAnAiBot'], 'example.com');
        $this->assertStringNotContainsString('Evil', $out);
        $this->assertStringNotContainsString('NotAnAiBot', $out);
    }

    public function testEmptyCurrentFileStartsFromAllowAll(): void
    {
        $out = EdgeRules::mergeRobotsTxt('', ['ClaudeBot'], 'example.com');
        $this->assertStringStartsWith("User-agent: *\nAllow: /\n", $out);
        $this->assertStringContainsString('User-agent: ClaudeBot', $out);
    }

    public function testRejectsRulesThatBlockTheWholeSite(): void
    {
        $this->assertNull(EdgeRules::sanitizeRobotsTxt("User-agent: *\nDisallow: /\n", 'example.com'));
        $this->assertNull(EdgeRules::mergeRobotsTxt("User-agent: *\nDisallow: /\n", ['ClaudeBot'], 'example.com'));
        // Disallow: / لبوت معين مش بيقفل الموقع كله
        $this->assertNotNull(EdgeRules::sanitizeRobotsTxt("User-agent: *\nAllow: /\nUser-agent: BadBot\nDisallow: /\n", 'example.com'));
    }

    public function testRejectsInjectionForeignSitemapAndUnknownDirectives(): void
    {
        $this->assertNull(EdgeRules::sanitizeRobotsTxt("User-agent: *\nAllow: /\n<script>alert(1)</script>\n", 'example.com'));
        $this->assertNull(EdgeRules::sanitizeRobotsTxt("User-agent: *\nAllow: /\nSitemap: https://evil.com/s.xml\n", 'example.com'));
        $this->assertNull(EdgeRules::sanitizeRobotsTxt("User-agent: *\nAllow: /\nHost: evil.com\n", 'example.com'));
        $this->assertNull(EdgeRules::sanitizeRobotsTxt("Allow: /\n", 'example.com'), 'قاعدة من غير User-agent');
        $this->assertNull(EdgeRules::sanitizeRobotsTxt('', 'example.com'));
    }

    public function testSanitizeRoutesRobotsTxtField(): void
    {
        $this->assertSame("User-agent: *\nAllow: /\n", EdgeRules::sanitize('robots_txt', "User-agent: *\nAllow: /", 'example.com'));
        $this->assertSame('robots_txt', FixCapability::FILE_DB_FIELD['robots_txt']);
    }

    public function testConnectorsServeRobotsTxtFromTheRule(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../app/Services/AutoFix/EdgeRules.php');
        $this->assertGreaterThanOrEqual(2, substr_count($src, "robots_txt'"), 'PHP connector and WordPress plugin');
        $this->assertStringContainsString("tf_edge_path() === '/robots.txt'", $src);
        $this->assertStringContainsString("'/robots.txt' !== ", $src);
    }
}
