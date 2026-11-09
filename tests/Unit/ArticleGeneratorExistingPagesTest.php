<?php

use PHPUnit\Framework\TestCase;

/**
 * صفحات الموقع المعروفة (من لقطة فحص السيو) فيها url بدل path وممكن من غير title.
 * قبل كده buildPrompt كان بيقرأ $p['path'] فيطلع "Undefined array key" (16 تحذير + فشل SeoContentGenerateJob على الموقع الحي).
 */
final class ArticleGeneratorExistingPagesTest extends TestCase
{
    public function testPagesWithUrlOnlyDoNotRaiseWarnings(): void
    {
        $gen = (new ReflectionClass(ArticleGenerator::class))->newInstanceWithoutConstructor();
        $m = new ReflectionMethod(ArticleGenerator::class, 'buildPrompt');
        $m->setAccessible(true);

        $warnings = [];
        set_error_handler(function ($no, $str) use (&$warnings) {
            $warnings[] = $str;
            return true;
        });
        try {
            $prompt = $m->invoke($gen, 'Cairo tours', 'en', 'professional', 'Acme', 'https://acme.test', [
                ['url' => 'https://acme.test/tours/cairo', 'title' => 'Cairo'],
                ['url' => 'https://acme.test/tours/luxor'],
                ['title' => 'no location'],
                ['title' => 'Old', 'path' => '/blog/old'],
            ]);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->assertStringContainsString('https://acme.test/tours/cairo', $prompt);
        $this->assertStringContainsString('https://acme.test/tours/luxor', $prompt);
        $this->assertStringContainsString('/blog/old', $prompt);
        $this->assertStringNotContainsString('no location', $prompt);
    }
}
