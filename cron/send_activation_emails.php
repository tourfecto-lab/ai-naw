<?php
/**
 * Tourfecto - إيميلات تفعيل الحساب (يوم 1 و3 و7 و14): مرة واحدة لكل عميل لكل مرحلة، بالخطوات الناقصة بس
 */
require_once __DIR__ . '/bootstrap.php';
echo json_encode((new ActivationService())->runEmails()) . "\n";
