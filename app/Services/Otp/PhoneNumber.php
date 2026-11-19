<?php

/**
 * Tourfecto - توحيد أرقام الموبايل إلى E.164 (الافتراضي مصر +20).
 *  01012345678 / 1012345678 / 0020 101 234 5678 / +20 (101) 234-5678  =>  +201012345678
 * مصر: الموبايل بس (10/11/12/15) لأن الأرضي مايستقبلش SMS. باقي الدول: من 8 إلى 15 رقم.
 */
class PhoneNumber
{
    public static function normalize(string $raw, string $defaultCountry = '20'): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 60) {
            return null;
        }
        // أرقام عربية/هندية => لاتينية
        $raw = strtr($raw, ["\u{0660}" => '0', "\u{0661}" => '1', "\u{0662}" => '2', "\u{0663}" => '3', "\u{0664}" => '4', "\u{0665}" => '5', "\u{0666}" => '6', "\u{0667}" => '7', "\u{0668}" => '8', "\u{0669}" => '9']);
        if (preg_match('/[^\d\s\-\.\(\)\+]/', $raw)) {
            return null;
        }
        $plus = strpos($raw, '+') === 0;
        if (!$plus && strpos($raw, '+') !== false) {
            return null;
        }
        $d = preg_replace('/\D/', '', $raw);
        if ($d === '') {
            return null;
        }
        $cc = preg_replace('/\D/', '', $defaultCountry) ?: '20';
        if (!$plus) {
            if (strpos($d, '00') === 0) {
                $d = substr($d, 2);          // 0020...
            } elseif ($cc === '20' && preg_match('/^0?1[0125]\d{8}$/', $d)) {
                $d = '20' . ltrim($d, '0');  // موبايل مصري محلي
            } elseif (strpos($d, '0') === 0) {
                $d = $cc . substr($d, 1);    // رقم محلي بصفر لدولة افتراضية
            } elseif (!preg_match('/^\d{11,15}$/', $d)) {
                return null;                 // مش واضح إنه دولي
            }
        }
        if ($d === '' || $d[0] === '0') {
            return null;
        }
        if (strpos($d, '20') === 0) {
            if (!preg_match('/^201[0125]\d{8}$/', $d)) {
                return null;
            }
        } elseif (strlen($d) < 8 || strlen($d) > 15) {
            return null;
        }
        return '+' . $d;
    }
}
