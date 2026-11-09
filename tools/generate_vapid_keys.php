<?php
/**
 * يولّد زوج مفاتيح VAPID (P-256) ويطبعهم على الشاشة بس - مابيكتبش أي ملف.
 * شغّله على جهازك: php tools/generate_vapid_keys.php  ثم حط القيم في env السيرفر (مش في الريبو).
 */
$k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
if ($k === false) { fwrite(STDERR, "openssl EC not available\n"); exit(1); }
$d = openssl_pkey_get_details($k)['ec'];
$b64u = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$pad = static fn (string $s): string => str_pad($s, 32, "\x00", STR_PAD_LEFT);
echo 'VAPID_PUBLIC_KEY=' . $b64u("\x04" . $pad($d['x']) . $pad($d['y'])) . PHP_EOL;
echo 'VAPID_PRIVATE_KEY=' . $b64u($pad($d['d'])) . PHP_EOL;
