<?php
use PHPUnit\Framework\TestCase;

/** Creative Studio: العميل لازم يشوف سبب الرفض/الفشل الحقيقي بدل رسالة عامة (بدون DB أو شبكة). */
class CreativeStudioFailureMessagesTest extends TestCase
{
    /** @dataProvider requestFailures */
    public function testRequestFailuresMapToSpecificReason(Throwable $e, string $kind, int $status, string $reason): void
    {
        [$s, $r, $msg] = CreativeStudioController::generationFailureInfo($e, $kind);
        $this->assertSame($status, $s);
        $this->assertSame($reason, $r);
        $this->assertNotSame('', $msg);
        $this->assertDoesNotMatchRegularExpression('/[A-Za-z]{6,}/', $msg, 'العميل مايشوفش نص تقني إنجليزي');
    }

    public static function requestFailures(): array
    {
        return [
            'active limit' => [new InvalidArgumentException('انتظر اكتمال أحد الطلبين الجاريين قبل إضافة طلب جديد.'), 'image', 429, 'busy'],
            'insufficient' => [new InvalidArgumentException('الرصيد أو الحصة غير كافيين للتوليد.'), 'video', 422, 'insufficient_funds'],
            'quote changed' => [new InvalidArgumentException('Quote changed or insufficient funds'), 'image', 422, 'quote_changed'],
            'quote required' => [new InvalidArgumentException('Wallet charge requires an approved quote'), 'image', 422, 'quote_required'],
            'pricing' => [new InvalidArgumentException('Pricing unavailable'), 'video', 422, 'pricing_unavailable'],
            'bad input' => [new InvalidArgumentException('Invalid prompt'), 'image', 422, 'settings'],
            'provider down' => [new RuntimeException('Generation provider not configured'), 'image', 422, 'unavailable'],
            'queue down' => [new RuntimeException('Generation queue unavailable'), 'video', 422, 'unavailable'],
            'unknown' => [new RuntimeException('boom'), 'image', 500, 'error'],
        ];
    }

    public function testVideoAndImageInsufficientMessagesDiffer(): void
    {
        $e = new InvalidArgumentException('الرصيد أو الحصة غير كافيين للتوليد.');
        $this->assertNotSame(CreativeStudioController::generationFailureInfo($e, 'image')[2], CreativeStudioController::generationFailureInfo($e, 'video')[2]);
    }

    /** @dataProvider providerFailures */
    public function testProviderFailureMessages(string $diagnostic, string $key): void
    {
        $this->assertSame(GenerationLifecycle::PUBLIC_MESSAGES[$key], GenerationLifecycle::publicFailure($diagnostic));
    }

    public static function providerFailures(): array
    {
        return [
            'billing quota' => ['Image API Error (HTTP 429): You exceeded your current quota, please check your plan and billing', 'quota'],
            'rate limit is temporary' => ['Image API Error (HTTP 429): Rate limit reached for requests', 'busy'],
            'overloaded' => ['Image API Error (HTTP 503): The model is overloaded', 'busy'],
            'timeout' => ['cURL Error: Operation timed out after 120001 milliseconds', 'uncertain'],
            'safety' => ['Image API Error (HTTP 400): request was rejected by the safety system', 'safety'],
            'auth' => ['Image API Error (HTTP 401): Incorrect API key', 'auth'],
            'unknown' => ['weird', 'generic'],
        ];
    }

    public function testPublicMessagesAreUniqueSoErrorCodeLookupWorks(): void
    {
        $m = GenerationLifecycle::PUBLIC_MESSAGES;
        $this->assertSame(count($m), count(array_unique($m)));
        $this->assertArrayHasKey('busy', $m);
    }
}
