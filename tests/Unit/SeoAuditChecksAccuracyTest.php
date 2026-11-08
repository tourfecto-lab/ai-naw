<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Seo/AuditChecksService.php';

/** دقة فحوصات التدقيق: مفيش قراءة غلط بتزوّق أو تبوّظ الدرجة. */
final class SeoAuditChecksAccuracyTest extends TestCase
{
    public function testExternalLinkMentioningTheSiteHostIsNotInternal(): void
    {
        $this->assertFalse(AuditChecksService::sameSiteHost('https://other.com/?ref=mysite.com', 'mysite.com'));
        $this->assertFalse(AuditChecksService::sameSiteHost('https://mysite.com.evil.example/', 'mysite.com'));
        $this->assertTrue(AuditChecksService::sameSiteHost('https://mysite.com/tours', 'mysite.com'));
        $this->assertTrue(AuditChecksService::sameSiteHost('https://www.mysite.com/tours', 'mysite.com'));
        $this->assertTrue(AuditChecksService::sameSiteHost('https://MYSITE.com/x', 'www.mysite.com'));
        $this->assertFalse(AuditChecksService::sameSiteHost('', 'mysite.com'));
    }

    public function testLandmarkCountMatchesWhatTheMessageClaims(): void
    {
        $this->assertSame(0, AuditChecksService::countLandmarks('<div>x</div>'));
        $this->assertSame(3, AuditChecksService::countLandmarks('<header></header><main></main><footer></footer>'));
        $this->assertSame(2, AuditChecksService::countLandmarks('<div role="main"></div><div role="navigation"></div>'));
        // وسوم مش موجودة في HTML (banner/contentinfo) ماتتعدّش كمعالم
        $this->assertSame(0, AuditChecksService::countLandmarks('<banner></banner><contentinfo></contentinfo>'));
    }

    public function testSkippedByTimeBudgetIsNotAFailure(): void
    {
        $this->assertTrue(AuditChecksService::wasSkipped(['code' => 0, 'error' => 'audit time budget exceeded']));
        $this->assertFalse(AuditChecksService::wasSkipped(['code' => 0, 'error' => 'Could not resolve host']));
        $this->assertFalse(AuditChecksService::wasSkipped(['code' => 404, 'error' => '']));
    }
}
