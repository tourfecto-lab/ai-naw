<?php
/**
 * Tourfecto - ملخص المالك اليومي (كل نص ساعة بالنهار؛ بيبعت مرة واحدة في اليوم وبس لو فيه حاجة محتاجة قرارك)
 * بيتجاهل ساعات الهدوء، ومابيبعتش أي حاجة لعملاء.
 */
require_once __DIR__ . '/bootstrap.php';

try {
    echo '[' . date('Y-m-d H:i:s') . '] owner_digest: ' . json_encode((new OwnerDigestService())->runDaily(), JSON_UNESCAPED_UNICODE) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'owner_digest: ' . $e->getMessage() . "\n");
    exit(1);
}
exit(0);
