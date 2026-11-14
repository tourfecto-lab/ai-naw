<?php

use PHPUnit\Framework\TestCase;

/** Site owners can reorder/hide home sections and pick a brand colour; bad input must never reach the page CSS. */
final class SiteDesignCustomizationTest extends TestCase
{
    private function arrange(array $sections, array $content): string
    {
        $ctl = (new ReflectionClass(WebsiteBuilderController::class))->newInstanceWithoutConstructor();
        $m = new ReflectionMethod($ctl, 'arrangeHomeSections');
        $m->setAccessible(true);
        return $m->invoke($ctl, $sections, $content);
    }

    private function sections(): array
    {
        $out = [];
        foreach (WebsiteBuilderController::HOME_SECTIONS as $k) {
            $out[$k] = '<section class="wsx-sec{ALT}">' . $k . '</section>';
        }
        return $out;
    }

    public function testDefaultOrderKeepsAllSectionsAndAlternatesBackground(): void
    {
        $html = $this->arrange($this->sections(), []);
        $this->assertSame(
            '<section class="wsx-sec">tours</section><section class="wsx-sec alt">why</section><section class="wsx-sec">about</section>'
            . '<section class="wsx-sec alt">how</section><section class="wsx-sec">reviews</section><section class="wsx-sec alt">faq</section>',
            $html
        );
    }

    public function testCustomOrderHiddenAndUnknownKeys(): void
    {
        $html = $this->arrange($this->sections(), [
            'home_sections' => ['faq', 'bogus', 'tours'],
            'home_hidden' => ['why'],
        ]);
        $this->assertLessThan(strpos($html, 'tours'), strpos($html, 'faq'));
        $this->assertStringNotContainsString('>why<', $html);
        $this->assertStringNotContainsString('bogus', $html);
        $this->assertStringContainsString('>about<', $html, 'sections missing from the saved order are appended, not lost');
    }

    public function testEmptySectionIsDroppedWithoutBreakingAlternation(): void
    {
        $s = $this->sections();
        $s['why'] = '';
        $html = $this->arrange($s, []);
        $this->assertStringNotContainsString('{ALT}', $html);
        $this->assertStringContainsString('<section class="wsx-sec alt">about</section>', $html);
    }

    public function testBrandColourIsValidatedAndInjected(): void
    {
        $this->assertSame('#1b8fb5', TourSiteTheme::sanitizeHex(' #1B8FB5 '));
        foreach (['red', '#12345', '#12345g', 'url(x)', '#fff;}body{display:none', ''] as $bad) {
            $this->assertSame('', TourSiteTheme::sanitizeHex($bad), $bad);
        }

        $T = new TourSiteTheme('en', 'ltr');
        $T->setBrand('#1b8fb5');
        $css = $T->headStyle();
        $this->assertStringContainsString('--ws-accent:#1b8fb5', $css);
        $this->assertStringContainsString('--ws-accent-rgb:27,143,181', $css);
        $this->assertStringContainsString('color:#fff!important', $css, 'a dark brand colour needs light button text');

        $T->setBrand('#f5d76e');
        $this->assertStringNotContainsString('color:#fff!important', $T->headStyle(), 'a light brand colour keeps dark button text');

        $T->setBrand('javascript:alert(1)');
        $this->assertStringNotContainsString('--ws-accent', $T->headStyle());
    }
}
