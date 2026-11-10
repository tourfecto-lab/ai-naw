<?php

use PHPUnit\Framework\TestCase;

final class OwnerPwaTest extends TestCase
{
    private function sw(): string { return (string) file_get_contents(dirname(__DIR__, 2) . '/public_html/sw.js'); }

    public function testServiceWorkerNeverInterceptsSensitiveRoutes(): void
    {
        $sw = $this->sw();
        foreach (['/api/', '/webhook', '/admin', '/checkout', '/pay', '/login'] as $p) {
            $this->assertStringContainsString("'$p", $sw);
        }
        $this->assertStringContainsString("event.request.method !== 'GET'", $sw);
        $this->assertSame(1, substr_count($sw, 'cache.put('), 'single cache write point');
        $this->assertStringContainsString("url.pathname.startsWith('/assets/')", $sw);
        $this->assertStringNotContainsString("cache.put(event.request, response", $sw);
    }

    public function testManifestIsValid(): void
    {
        $m = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/public_html/manifest.webmanifest'), true);
        $this->assertSame('/app', $m['start_url']);
        $this->assertSame('rtl', $m['dir']);
        $purposes = array_column($m['icons'], 'purpose');
        $this->assertContains('maskable', $purposes);
        foreach ($m['icons'] as $i) {
            $this->assertFileExists(dirname(__DIR__, 2) . '/public_html' . $i['src']);
        }
    }

    public function testDisabledByDefaultAndDegrades(): void
    {
        $w = new WebPushService(['enabled' => 'false', 'public_key' => '', 'private_key' => '']);
        $this->assertFalse($w->isReady());
        $this->assertSame('disabled', $w->healthLine()['status']);
        $this->assertSame('', $w->publicKey());
        $this->assertSame('not_ready', $w->send(['endpoint' => 'https://fcm.googleapis.com/x', 'p256dh' => '', 'auth' => ''], [])['error']);
        $w2 = new WebPushService(['enabled' => 'true']);
        $this->assertSame('misconfigured', $w2->healthLine()['status']);
    }

    public function testEndpointAllowlist(): void
    {
        $this->assertTrue(WebPushService::isAllowedEndpoint('https://fcm.googleapis.com/fcm/send/abc'));
        $this->assertFalse(WebPushService::isAllowedEndpoint('http://fcm.googleapis.com/x'));
        $this->assertFalse(WebPushService::isAllowedEndpoint('https://evil.example.com/x'));
        $this->assertFalse(WebPushService::isAllowedEndpoint('https://fcm.googleapis.com.evil.com/x'));
        $this->assertFalse(WebPushService::isAllowedEndpoint('https://127.0.0.1/x'));
    }

    public function testEncryptionRoundTrip(): void
    {
        $ua = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if (!$ua) {
            $this->markTestSkipped('OpenSSL مش قادر يولّد مفتاح EC هنا (على ويندوز اظبط OPENSSL_CONF على openssl.cnf)');
        }
        $ec = openssl_pkey_get_details($ua)['ec'];
        $uaPub = "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $auth = random_bytes(16);
        $body = WebPushService::encrypt('{"tf":1,"title":"x"}', WebPushService::b64uEncode($uaPub), WebPushService::b64uEncode($auth));
        $salt = substr($body, 0, 16);
        $asPub = substr($body, 21, 65);
        $cipher = substr($body, 86, -16);
        $tag = substr($body, -16);
        $secret = openssl_pkey_derive(openssl_pkey_get_public(WebPushService::publicPem($asPub)), $ua, 32);
        $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\x00" . $uaPub . $asPub, $auth);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);
        $plain = openssl_decrypt($cipher, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        $this->assertSame('{"tf":1,"title":"x"}' . "\x02", $plain);
    }

    public function testQuietHoursAndSanitize(): void
    {
        $p = ['quiet_enabled' => 1, 'quiet_start' => '22:00', 'quiet_end' => '08:00', 'tz_offset' => 120];
        $this->assertTrue(OwnerPushService::inQuietHours($p, gmmktime(21, 0, 0, 1, 1, 2026))); // 23:00 local
        $this->assertFalse(OwnerPushService::inQuietHours($p, gmmktime(12, 0, 0, 1, 1, 2026)));
        $this->assertFalse(OwnerPushService::inQuietHours(['quiet_enabled' => 0] + $p, gmmktime(21, 0, 0, 1, 1, 2026)));
        $this->assertNull(OwnerPushService::sanitizePrefs(['quiet_start' => '25:00']));
        $this->assertSame(0, OwnerPushService::sanitizePrefs(['push_lead' => 'false'])['push_lead']);
    }

    public function testControllerEndpointsRequireAuthAndCsrf(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Controllers/OwnerAppController.php');
        foreach (['subscribe', 'unsubscribe', 'savePrefs'] as $m) {
            $this->assertMatchesRegularExpression('/function ' . $m . '\(.*?isAuthenticated.*?verifyCsrf/s', $src);
        }
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/app/routes/api.php');
        preg_match_all("#/api/app/[^']+'.*?\['AuthMiddleware'\]#", $routes, $m);
        $this->assertCount(6, $m[0]);
    }

    public function testPushPayloadIsGenericText(): void
    {
        $r = new ReflectionClassConstant(OwnerPushService::class, 'TEXT');
        foreach ($r->getValue() as $t) {
            $this->assertDoesNotMatchRegularExpression('/\d|@/', $t['title'] . $t['body']);
        }
    }
}
