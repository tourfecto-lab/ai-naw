<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Security/ClientIp.php';

/** Rate limits and security logs must not be steerable with headers a visitor writes. */
final class ClientIpTest extends TestCase
{
    public function testDirectVisitorCannotForgeTheirAddress(): void
    {
        $server = ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4', 'HTTP_CF_CONNECTING_IP' => '5.6.7.8', 'HTTP_X_REAL_IP' => '9.9.9.9'];
        $this->assertSame('198.51.100.7', ClientIp::resolve($server));
        $this->assertSame('198.51.100.7', get_client_ip_for_test($server));
    }

    public function testHeadersAreReadOnlyFromALocalProxy(): void
    {
        $this->assertSame('203.0.113.9', ClientIp::resolve(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => '203.0.113.9']));
        $this->assertSame('203.0.113.9', ClientIp::resolve(['REMOTE_ADDR' => '::1', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 203.0.113.9']), 'The entry our proxy appended, not the first one the visitor wrote');
        $this->assertSame('203.0.113.9', ClientIp::resolve(['REMOTE_ADDR' => '192.168.1.10', 'HTTP_X_REAL_IP' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6']), 'X-Real-IP wins');
        $this->assertSame('127.0.0.1', ClientIp::resolve(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => 'garbage', 'HTTP_X_FORWARDED_FOR' => '']));
        $this->assertSame('127.0.0.1', ClientIp::resolve(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9']), 'No CDN in front: that header is not trusted');
    }

    public function testMissingOrInvalidRemoteAddressNeverReturnsAHeaderValue(): void
    {
        $this->assertSame('0.0.0.0', ClientIp::resolve([]));
        $this->assertSame('0.0.0.0', ClientIp::resolve(['REMOTE_ADDR' => 'bad', 'HTTP_X_REAL_IP' => '203.0.113.9']));
    }
}

function get_client_ip_for_test(array $server): string
{
    $saved = $_SERVER;
    $_SERVER = $server;
    try {
        if (!function_exists('get_client_ip')) {
            require_once __DIR__ . '/../../app/Helpers/functions.php';
        }
        return get_client_ip();
    } finally {
        $_SERVER = $saved;
    }
}
