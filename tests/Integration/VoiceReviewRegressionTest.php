<?php

/**
 * Voice agent review pass: regression tests for the bugs found when the voice services were reviewed.
 * No real provider, HTTP or AI: provider calls go through fakes. Company 998101 is created and removed around every test.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Fixtures/VoiceFakeHttp.php';

/** Provider service that never touches the database for credentials and records what the live closure would send. */
final class VoiceReviewFakeProviders extends VoiceProviderService
{
    public VoiceFakeHttp $http;

    public function __construct()
    {
        $this->http = new VoiceFakeHttp();
        parent::__construct($this->http);
    }

    public function adapter(int $tenantId, string $provider): VoiceProviderAdapter
    {
        return new TwilioVoiceAdapter(['account_sid' => 'ACtest', 'auth_token' => 'secret'], $this->http);
    }

    public function guarded(int $tenantId, int $actorUserId, string $provider, string $operation, array $args, bool $approved, callable $live): array
    {
        if ($operation === 'start_call') {
            $this->http->push(201, ['sid' => 'CAfake1', 'status' => 'queued']);
            return $live($this->adapter($tenantId, $provider)) + ['simulated' => false, 'reason' => 'approved'];
        }
        return ['simulated' => true, 'reason' => 'test'];
    }
}

final class VoiceReviewRegressionTest extends TestCase
{
    private const T = 998101;
    private static ?bool $ready = null;

    private function db(): Database
    {
        return Database::getInstance();
    }

    protected function setUp(): void
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool) $this->db()->query("SHOW TABLES LIKE 'voice_calls'") && (bool) $this->db()->query("SHOW TABLES LIKE 'notifications'");
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        if (!self::$ready) {
            $this->markTestSkipped('database with the voice migrations is not available');
        }
        $this->clean();
        $this->db()->exec("INSERT INTO users (id, email, password, company_name, created_at) VALUES (?, ?, 'x', 'Voice Review', NOW()) ON DUPLICATE KEY UPDATE email = VALUES(email)", [self::T, 'voice-review-' . self::T . '@tourfecto.test']);
    }

    protected function tearDown(): void
    {
        if (self::$ready) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $t = self::T;
        foreach (['voice_agent_settings', 'voice_agents', 'voice_numbers', 'voice_calls', 'voice_call_turns', 'voice_outbound_jobs', 'voice_outbound_attempts', 'voice_campaigns', 'voice_consents', 'voice_dnc',
            'voice_usage_ledger', 'voice_budget_alerts', 'voice_post_call_actions', 'voice_providers'] as $tbl) {
            $this->db()->exec("DELETE FROM $tbl WHERE tenant_user_id = $t");
        }
        $this->db()->exec("DELETE FROM notifications WHERE user_id = $t");
        $this->db()->exec("DELETE FROM crm_tasks WHERE user_id = $t");
        $this->db()->exec("DELETE FROM crm_contacts WHERE user_id = $t");
        $this->db()->exec("DELETE FROM bookings WHERE user_id = $t");
        $this->db()->exec("DELETE FROM crm_products WHERE user_id = $t");
        $this->db()->exec("DELETE FROM activity_logs WHERE module = 'voice' AND user_id = $t");
    }

    private function agent(): int
    {
        return (new VoiceSettingsService())->createAgent(self::T, self::T, ['name' => 'Layla', 'language' => 'en', 'status' => 'active']);
    }

    private function number(string $e164, ?int $agent = null): int
    {
        $this->db()->exec(
            "INSERT INTO voice_numbers (tenant_user_id, e164, live_key, country, number_type, source, provider, provider_number_id, status, verification_mode, agent_id, is_default, monthly_cost, currency, created_at, updated_at)
             VALUES (?,?,NULL,?, 'local','purchased','twilio','PN-test','active','live',?,1,2.00,'USD', NOW() - INTERVAL 10 DAY, NOW())",
            [self::T, $e164, VoiceMarkets::countryOf($e164), $agent]
        );
        return (int) $this->db()->getConnection()->lastInsertId();
    }

    private function notifications(): int
    {
        return (int) $this->db()->query("SELECT COUNT(*) n FROM notifications WHERE user_id = ? AND type = 'voice_budget'", [self::T])[0]['n'];
    }

    // ------------------------------------------------------------------ budget alerts

    public function testBudgetAlertsReallyNotifyTheCompanyOncePerThreshold(): void
    {
        $svc = new VoiceSettingsService();
        $s = $svc->save(self::T, ['enabled' => true, 'monthly_budget_usd' => '10']);
        $usage = new VoiceUsageService();
        $usage->upsert(self::T, 'call:1', 'ai', 1, 'call', 8.0, 9.0, 'estimated', gmdate('Y-m-d H:i:s'));   // 90 % of the budget
        $budget = new VoiceBudgetService($usage);
        $this->assertNull($budget->blockReason(self::T, $s));
        $this->assertSame(1, $this->notifications(), 'the 80 % warning must reach the company (it used to be swallowed)');
        $budget->blockReason(self::T, $s);
        $this->assertSame(1, $this->notifications(), 'the same threshold is announced only once a month');
        $usage->upsert(self::T, 'call:2', 'ai', 1, 'call', 2.0, 2.0, 'estimated', gmdate('Y-m-d H:i:s'));  // now over 100 %
        $this->assertSame('budget_reached', $budget->blockReason(self::T, $s));
        $this->assertSame(2, $this->notifications());
    }

    // ------------------------------------------------------------------ customer cannot flip admin switches

    public function testCustomerSettingsCannotLeaveTestModeOrEnableOutbound(): void
    {
        $clean = VoiceSettingsService::customerWritable(['sandbox_mode' => 0, 'outbound_enabled' => 1, 'enabled' => 1, 'monthly_budget_usd' => '50']);
        $this->assertSame(['enabled' => 1, 'monthly_budget_usd' => '50'], $clean);
        $svc = new VoiceSettingsService();
        $saved = $svc->save(self::T, VoiceSettingsService::customerWritable(['sandbox_mode' => 0, 'outbound_enabled' => 1, 'enabled' => 1]));
        $this->assertSame(1, (int) $saved['sandbox_mode']);
        $this->assertSame(0, (int) $saved['outbound_enabled']);
        $this->assertSame(1, (int) $saved['enabled']);
    }

    // ------------------------------------------------------------------ recording notice on outbound calls

    public function testOutboundOpeningAnnouncesRecordingOnlyWhenRecordingIsOn(): void
    {
        foreach (VoiceSettingsService::LANGUAGES as $lang) {
            $plain = VoiceLanguages::outboundOpening($lang, 'Layla', 'Nile Tours', 'Sara');
            $rec = VoiceLanguages::outboundOpening($lang, 'Layla', 'Nile Tours', 'Sara', true);
            $this->assertNotSame($plain, $rec, $lang);
            $this->assertStringContainsString('Nile Tours', $rec);
        }
        $this->assertStringContainsString('قد يتم تسجيل هذه المكالمة', VoiceLanguages::outboundOpening('ar', 'ليلى', 'النيل', null, true));
    }

    public function testOutboundCallIsRecordedOnlyWhenThePlatformEnabledTheCountry(): void
    {
        $sys = new SystemSettingsService();
        $old = $sys->get('voice_recording_countries', '');
        try {
            $agent = $this->agent();
            $num = $this->number('+442071230000', $agent);
            (new VoiceSettingsService())->save(self::T, ['enabled' => true, 'outbound_enabled' => true, 'recording_enabled' => true]);
            $contact = $this->mkContact();
            $this->booking($contact, 'TF-REV0001');
            $noon = (new DateTimeImmutable('2026-10-28 12:00', new DateTimeZone('Africa/Cairo')))->getTimestamp();

            foreach (['' => false, 'EG' => true] as $countries => $expectRecord) {
                $sys->set('voice_recording_countries', $countries);
                $this->db()->exec('DELETE FROM voice_outbound_jobs WHERE tenant_user_id = ?', [self::T]);
                $this->db()->exec('DELETE FROM voice_outbound_attempts WHERE tenant_user_id = ?', [self::T]);
                $providers = new VoiceReviewFakeProviders();
                $svc = new VoiceOutboundService($providers);
                $svc->enqueue(self::T, self::T, ['purpose' => 'booking_confirmation', 'to' => '+201001234567', 'number_id' => $num, 'agent_id' => $agent, 'contact_id' => $contact, 'country' => 'EG'], $noon);
                $sum = $svc->runDue(5, $noon);
                $this->assertSame(1, $sum['dialed'], 'countries=' . $countries);
                $body = (string) json_encode($providers->http->calls[0]['body']);
                $this->assertSame($expectRecord, str_contains($body, 'Record'), 'countries=' . $countries . ' body=' . $body);
            }
        } finally {
            $sys->set('voice_recording_countries', $old);
        }
    }

    private function booking(int $contact, string $ref): void
    {
        $this->db()->exec("INSERT INTO crm_products (user_id, name, description, price, currency, is_active) VALUES (?, 'Luxor Day Trip', 'x', 120, 'USD', 1)", [self::T]);
        $product = (int) $this->db()->getConnection()->lastInsertId();
        $this->db()->exec("INSERT INTO bookings (booking_reference, user_id, product_id, customer_id, customer_name, customer_phone, start_date, adults_count, total_amount, currency, status, source) VALUES (?,?,?,?,?,?,?,2,10,'USD','confirmed','voice_ai')",
            [$ref, self::T, $product, $contact, 'Sara', '+201001234567', date('Y-m-d', strtotime('+1 day'))]);
    }

    private function mkContact(): int
    {
        $this->db()->exec('INSERT INTO crm_contacts (user_id, name, email, phone) VALUES (?,?,?,?)', [self::T, 'Sara El-Sayed', 'sara@example.com', '+20 100 123 4567']);
        return (int) $this->db()->getConnection()->lastInsertId();
    }

    // ------------------------------------------------------------------ missed-call recovery on an unavailable assistant

    private function twilioSigned(string $url, array $params): array
    {
        ksort($params);
        $data = $url;
        foreach ($params as $k => $v) {
            $data .= $k . $v;
        }
        return ['x-twilio-signature' => base64_encode(hash_hmac('sha1', $data, 'secret', true))];
    }

    public function testACallTheAssistantCannotTakeCreatesTheCallbackTask(): void
    {
        $this->number('+442071230000');                                                   // no agent, module not enabled: the assistant cannot answer
        $providers = new VoiceReviewFakeProviders();
        $svc = new VoiceInboundService($providers, null, 'https://t.test');
        $url = 'https://t.test/webhooks/voice/twilio/' . self::T . '/inbound';
        $params = ['CallSid' => 'CArev1', 'CallStatus' => 'ringing', 'Direction' => 'inbound', 'From' => '+201001234567', 'To' => '+442071230000'];
        [$code, , $body] = $svc->handleInbound('twilio', self::T, $url, $this->twilioSigned($url, $params), '', $params);
        $this->assertSame(200, $code);
        $this->assertStringContainsString('<Hangup', $body);
        $call = $this->db()->query('SELECT status, outcome FROM voice_calls WHERE tenant_user_id = ?', [self::T])[0];
        $this->assertSame('missed', $call['status']);
        $tasks = $this->db()->query('SELECT title FROM crm_tasks WHERE user_id = ?', [self::T]);
        $this->assertCount(1, $tasks, 'a missed call must leave a callback task for the team');
        $this->assertStringContainsString('+201001234567', $tasks[0]['title']);
    }

    public function testInboundWithABadSignatureIsRefused(): void
    {
        $this->number('+442071230000');
        $svc = new VoiceInboundService(new VoiceReviewFakeProviders(), null, 'https://t.test');
        $params = ['CallSid' => 'CArev2', 'CallStatus' => 'ringing', 'Direction' => 'inbound', 'From' => '+201001234567', 'To' => '+442071230000'];
        [$code] = $svc->handleInbound('twilio', self::T, 'https://t.test/x', ['x-twilio-signature' => 'nope'], '', $params);
        $this->assertSame(403, $code);
        $this->assertSame([], $this->db()->query('SELECT id FROM voice_calls WHERE tenant_user_id = ?', [self::T]));
    }

    // ------------------------------------------------------------------ campaigns and erasure

    public function testTheSamePersonAddedInTwoBatchesGetsOneJob(): void
    {
        $agent = $this->agent();
        $num = $this->number('+442071230000', $agent);
        (new VoiceSettingsService())->save(self::T, ['enabled' => true]);
        $contact = $this->mkContact();
        $this->booking($contact, 'TF-REV0002');
        $svc = new VoiceCampaignService(new VoiceOutboundService(new VoiceReviewFakeProviders()));
        $id = $svc->create(self::T, self::T, ['name' => 'Reminders', 'purpose' => 'trip_reminder', 'number_id' => $num, 'agent_id' => $agent, 'tz' => 'Africa/Cairo']);
        $this->assertSame(1, $svc->addRecipients(self::T, self::T, $id, ['+201001234567'])['added']);
        $second = $svc->addRecipients(self::T, self::T, $id, ['+20 100 123 4567']);
        $this->assertSame(0, $second['added']);
        $this->assertSame('already_in_campaign', $second['rejected'][0]['reason']);
        $this->assertSame(1, (int) $this->db()->query('SELECT COUNT(*) n FROM voice_outbound_jobs WHERE tenant_user_id = ? AND campaign_id = ?', [self::T, $id])[0]['n']);
    }

    public function testErasingAPhoneAlsoDropsQueuedOutboundContext(): void
    {
        $agent = $this->agent();
        $num = $this->number('+442071230000', $agent);
        $this->db()->exec("INSERT INTO voice_outbound_jobs (tenant_user_id, number_id, agent_id, to_e164, phone_key, country, purpose, category, context_json, status, max_attempts, next_attempt_at, created_by_user_id, created_at, updated_at)
            VALUES (?,{$num},{$agent},'+201001234567','001234567','EG','marketing','marketing',?,'scheduled',3,NOW(),1,NOW(),NOW())", [self::T, '{"first_name":"Sara"}']);
        $this->assertCount(1, $this->db()->query('SELECT id FROM voice_outbound_jobs WHERE tenant_user_id = ?', [self::T]), 'job row inserted');
        (new VoiceRetentionService())->erasePhone(self::T, '+201001234567');
        $row = $this->db()->query('SELECT status, blocked_reason, context_json FROM voice_outbound_jobs WHERE tenant_user_id = ?', [self::T])[0];
        $this->assertSame(['cancelled', 'erased', null], [$row['status'], $row['blocked_reason'], $row['context_json']]);
    }
}
