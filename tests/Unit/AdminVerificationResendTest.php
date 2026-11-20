<?php

use PHPUnit\Framework\TestCase;

final class AdminVerificationResendTest extends TestCase
{
    public static function cases(): array
    {
        return array_map(static fn ($case) => [$case], ['fresh', 'redacted_body', 'deferred', 'twice', 'verified', 'missing_log', 'missing_account', 'throttled', 'provider_failure', 'unconfigured', 'ordinary', 'expired_reset']);
    }

    /** @dataProvider cases */
    public function testAdminResendUsesFreshVerificationTokens(string $case): void
    {
        // A separate process keeps fake SMTP/DB classes out of the application test bootstrap.
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../Fixtures/admin_verification_resend.php') . ' ' . escapeshellarg($case);
        exec($cmd . ' 2>&1', $output, $code);
        $this->assertSame(0, $code, implode("\n", $output));
        $report = json_decode(implode("\n", $output), true);
        $this->assertTrue($report['passed'] ?? false);
    }
}
