<?php
/**
 * Tourfecto - ملخص المنافسين الأسبوعي (مرة واحدة لكل صاحب حساب في الأسبوع بفضل competitor_digest_log؛ بيتخطى لو مفيش تغيير)
 */
require_once __DIR__ . '/bootstrap.php';
echo json_encode((new CompetitorDigestService())->runDue()) . "\n";
