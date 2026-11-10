<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/AutoFix/EdgeRules.php';

final class SeoRelatedLinksTest extends TestCase
{
    public function testLabelKeepsHyphensInsideWordsAndDropsSiteName(): void
    {
        $l = static fn(string $t) => SeoExpertService::relatedLabel(['h1' => '', 'title' => $t]);
        $this->assertSame('Cairo 4-Day Tour Package', $l('Cairo 4-Day Tour Package'));
        $this->assertSame('Cairo Airport Pick-up & Hotel Transfer', $l('Cairo Airport Pick-up & Hotel Transfer'));
        $this->assertSame('Luxor 2-Day Tour', $l('Luxor 2-Day Tour | Tourfecto Travel'));
        $this->assertSame('Nile Cruise', $l('Nile Cruise - Tourfecto'));
        $this->assertSame('H1 wins', SeoExpertService::relatedLabel(['h1' => 'H1 wins | Site', 'title' => 'Other']));
    }

    private function relatedFn(): void
    {
        if (function_exists('tf_edge_related_html')) {
            return;
        }
        $src = (string) file_get_contents(__DIR__ . '/../../app/Services/AutoFix/EdgeRules.php');
        $a = strpos($src, 'function tf_edge_related_html(');
        $b = strpos($src, 'PHPH;', $a);
        eval(preg_replace('/\}\s*$/', '', rtrim(substr($src, $a, $b - $a))));
    }

    public function testRelatedBlockSkipsLinksAlreadyOnThePage(): void
    {
        $this->relatedFn();
        $links = [['url' => 'https://x.com/tour/a', 'title' => 'A'], ['url' => 'https://x.com/tour/b/', 'title' => 'B'], ['url' => 'https://x.com/tour/c', 'title' => 'C']];
        $page = '<a class="card" href="/tour/a">x</a><a href="https://x.com/tour/b">y</a>';
        $html = tf_edge_related_html($links, $page);
        $this->assertSame(1, substr_count($html, '<li>'));
        $this->assertStringContainsString('/tour/c', $html);
        $this->assertSame(3, substr_count(tf_edge_related_html($links, ''), '<li>'));
        $this->assertSame('', tf_edge_related_html([$links[0]], $page));
    }
}
