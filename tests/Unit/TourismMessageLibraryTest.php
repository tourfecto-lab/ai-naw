<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Marketing/TourismMessageLibrary.php';
require_once __DIR__ . '/../../app/Services/Chat/WhatsAppTemplateComponents.php';

final class TourismMessageLibraryTest extends TestCase
{
    public function testWhatsappTemplatesPassCreateTemplateRules(): void
    {
        $lib = TourismMessageLibrary::whatsappTemplates();
        $this->assertGreaterThanOrEqual(8, count($lib));
        foreach ($lib as $name => $t) {
            $b = $t['body'];
            $this->assertMatchesRegularExpression('/^[a-z0-9_]+$/D', $name);
            $this->assertMatchesRegularExpression('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D', $t['language'], $name);
            $this->assertLessThanOrEqual(1024, mb_strlen($b), $name);
            $this->assertMatchesRegularExpression('/\bSTOP\b/i', $b, "$name needs opt-out");
            $this->assertDoesNotMatchRegularExpression('/^\{\{|\}\}$/', $b, "$name variable first/last");
            $vars = WhatsAppTemplateComponents::variables($b);
            $this->assertCount(count($vars), $t['examples'], "$name examples");
            $this->assertNotEmpty($t['tip']);
            $this->assertDoesNotMatchRegularExpression('/\d{3,}\s*(جنيه|EGP|\$|دولار)/u', $b, "$name no hardcoded price");
        }
    }

    public function testEmailTemplatesAreWellFormed(): void
    {
        $cats = TourismMessageLibrary::emailCategories();
        $valid = ['text', 'heading', 'image', 'button', 'divider', 'spacer', 'social', 'video', 'columns', 'html'];
        foreach (TourismMessageLibrary::emailTemplates() as $key => $t) {
            $this->assertArrayHasKey($t['category'], $cats, $key);
            $this->assertNotSame('', trim($t['subject']));
            $this->assertLessThanOrEqual(70, mb_strlen($t['subject']), "$key subject too long");
            $this->assertNotEmpty($t['blocks']);
            foreach ($t['blocks'] as $blk) {
                $this->assertContains($blk['type'], $valid, $key);
            }
            $this->assertDoesNotMatchRegularExpression('/20\d\d/', json_encode($t['blocks'], JSON_UNESCAPED_UNICODE), "$key hardcoded year");
        }
    }

    public function testPlaceholderLinkDetection(): void
    {
        $this->assertTrue(TourismMessageLibrary::hasPlaceholderLinks('<a href="https://example.com">x</a>'));
        $this->assertFalse(TourismMessageLibrary::hasPlaceholderLinks('<a href="https://mysite.com">x</a>'));
    }
}
