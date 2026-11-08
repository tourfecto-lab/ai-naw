<?php

use PHPUnit\Framework\TestCase;

/** Real owner-scoped storage and transitions. Public reads and existing execution are injected. */
final class SeoProfessionalWorkflowsTest extends TestCase
{
    private const UID = 999943;
    private const URL = 'https://professional.example';
    private Database $db;
    private PDO $pdo;
    private int $site;
    private int $run;
    private int $task;

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        $this->pdo = $this->db->getConnection();
        $this->assertSame(TOURFECTO_TEST_DB, $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->clean();
        $this->sql("INSERT INTO users(id,email,password,company_name,created_at) VALUES (?,'seo-professional@tourfecto.test','x','Diving owner',NOW())", [self::UID]);
        $this->sql('INSERT INTO websites(user_id,main_url,company_name) VALUES (?,?,?)', [self::UID,self::URL,'Diving owner']);
        $this->site = (int)$this->pdo->lastInsertId();
        $facts = ['source_site_url' => self::URL,'business_name' => 'Diving owner','business_facts' => 'We offer diving holidays.'];
        $this->sql('INSERT INTO business_hub_profiles(website_id,user_id,version,facts_json,confirmed_at,created_at,updated_at) VALUES (?,?,1,?,NOW(),NOW(),NOW())', [$this->site,self::UID,json_encode($facts)]);
        $this->sql("INSERT INTO seo_expert_runs(website_id,user_id,request_key,status,version,snapshot_json,created_at,updated_at) VALUES (?,?,'professional-test','draft',1,'{}',NOW(),NOW())", [$this->site,self::UID]);
        $this->run = (int)$this->pdo->lastInsertId();
        $this->sql("INSERT INTO seo_expert_tasks(run_id,website_id,user_id,kind,category,page_url,page_path,title,instructions,field_name,expected_value,status,is_active,created_at,updated_at) VALUES (?,?,?,'metadata','seo',?,'/trip','Reviewed diving title','Improve clarity','title','Red Sea diving holidays and practical information','pending',0,NOW(),NOW())", [$this->run,$this->site,self::UID,self::URL.'/trip']);
        $this->task = (int)$this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }
    private function sql(string $sql, array $args = []): PDOStatement
    {
        $s = $this->pdo->prepare($sql);
        $s->execute($args);
        return $s;
    }
    private function clean(): void
    {
        $this->pdo->exec("DELETE FROM jobs WHERE JSON_VALID(payload) AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.user_id'))='".self::UID."'");
        foreach (['seo_outcome_receipts','seo_outcome_sources','seo_improvement_workflows','seo_external_locale_maps','seo_ai_answers','seo_ai_calls','seo_ai_tasks','seo_content_refresh_tasks','seo_content_quality','seo_expert_runs','business_hub_profiles','websites','users'] as $table) {
            $column = $table === 'users' ? 'id' : 'user_id';
            $this->pdo->exec("DELETE FROM $table WHERE $column=".self::UID);
        }
    }
    private function rejected(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Operation must reject this evidence or identity.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }
    private function credentials(): array
    {
        $result = (new SeoExternalOutcomes($this->db))->setup(self::UID, $this->site, ['confirmed' => true,'enabled' => true,'version' => 0]);
        return $result['credentials_once'];
    }
    private function event(array $change = []): array
    {
        return array_replace(['event_id' => 'event_1234','object_id' => 'booking_1234','type' => 'inquiry','occurred_at' => gmdate('Y-m-d\TH:i:s\Z')], $change);
    }
    private function receive(array $keys, array $event, ?int $timestamp = null, ?int $wid = null): array
    {
        $wid ??= $this->site;
        $timestamp ??= time();
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        return (new SeoExternalOutcomes($this->db))->receive($wid, $keys['key_id'], (string)$timestamp, SeoOutcomeRules::signature($wid, $keys['key_id'], $timestamp, $body, $keys['secret']), $body);
    }
    public function testSignedReceiptsAreIdempotentTenantBoundAndRevocable(): void
    {
        $keys = $this->credentials();
        $service = new SeoExternalOutcomes($this->db);
        $event = $this->event();
        $this->assertFalse($this->receive($keys, $event)['duplicate']);
        $this->assertTrue($this->receive($keys, $event)['duplicate']);
        $this->rejected(fn () => $this->receive($keys, array_replace($event, ['type' => 'booking'])));
        $this->rejected(fn () => $this->receive($keys, $event, time() - 301));
        $this->rejected(fn () => $this->receive($keys, $event, null, $this->site + 10000));
        $this->rejected(fn () => $service->setup(self::UID + 1, $this->site, ['confirmed' => true,'enabled' => true,'version' => 1]));
        $this->assertArrayNotHasKey('credentials_once', $service->overview(self::UID, $this->site));
        $rotated = $service->setup(self::UID, $this->site, ['confirmed' => true,'enabled' => true,'rotate' => true,'version' => 1]);
        $this->assertNotSame($keys['key_id'], $rotated['credentials_once']['key_id']);
        $this->rejected(fn () => $this->receive($keys, $event));
        $this->assertTrue($this->receive($rotated['credentials_once'], $event)['duplicate']);
        $service->setup(self::UID, $this->site, ['confirmed' => true,'enabled' => false,'version' => 2]);
        $this->rejected(fn () => $this->receive($rotated['credentials_once'], $event));
        $this->assertSame(1, (int)$this->sql('SELECT COUNT(*) FROM seo_outcome_receipts WHERE website_id=?', [$this->site])->fetchColumn());
    }
    public function testMoneyRefundsAndObjectMilestonesCannotBeCountedTwice(): void
    {
        $keys = $this->credentials();
        $this->rejected(fn () => $this->receive($keys, $this->event(['type' => 'cancel'])));
        $this->receive($keys, $this->event(['type' => 'booking']));
        $this->rejected(fn () => $this->receive($keys, $this->event(['event_id' => 'new_event_123','type' => 'booking'])));
        $payment = $this->event(['event_id' => 'payment_event','type' => 'payment','payment_id' => 'payment_1234','amount_minor' => 25000,'currency' => 'USD','page_url' => self::URL.'/trip','channel' => 'organic','tracking_consent' => true]);
        $this->receive($keys, $payment);
        $this->rejected(fn () => $this->receive($keys, array_replace($payment, ['event_id' => 'other_payment'])));
        $refund = array_replace($payment, ['event_id' => 'refund_1234','type' => 'refund','amount_minor' => 10000]);
        $this->receive($keys, $refund);
        $this->rejected(fn () => $this->receive($keys, array_replace($refund, ['event_id' => 'refund_5678','currency' => 'EUR'])));
        $this->rejected(fn () => $this->receive($keys, array_replace($refund, ['event_id' => 'refund_5678','amount_minor' => 15001])));
        $this->receive($keys, $this->event(['event_id' => 'cancel_1234','type' => 'cancel']));
        $period = (new SeoExternalOutcomes($this->db))->period(self::UID, $this->site, '/trip', gmdate('Y-m-d'), gmdate('Y-m-d'));
        $this->assertFalse($period['tracking_coverage_proven']);
        $this->assertCount(2, $period['rows']);
        $this->assertSame(15000, (int)$this->sql("SELECT SUM(CASE WHEN event_type='payment' THEN amount_minor WHEN event_type='refund' THEN -amount_minor ELSE 0 END) FROM seo_outcome_receipts WHERE website_id=?", [$this->site])->fetchColumn());
    }
    public function testDisabledInitialSetupIssuesNewCredentialsOnlyWhenEnabledAndRejectsStaleConfiguration(): void
    {
        $s = new SeoExternalOutcomes($this->db);
        $this->assertArrayNotHasKey('credentials_once', $s->setup(self::UID, $this->site, ['confirmed' => true,'enabled' => false,'version' => 0]));
        $this->rejected(fn () => $s->setup(self::UID, $this->site, ['confirmed' => true,'enabled' => true,'version' => 0]));
        $this->assertArrayHasKey('credentials_once', $s->setup(self::UID, $this->site, ['confirmed' => true,'enabled' => true,'version' => 1]));
        $this->sql('UPDATE websites SET main_url=? WHERE id=?', ['https://changed.example',$this->site]);
        // The former site's signer is not allowed to send events after a URL transfer.
        $keys = $this->sql('SELECT key_id,secret_enc FROM seo_outcome_sources WHERE website_id=?', [$this->site])->fetch(PDO::FETCH_ASSOC);
        $keys['secret'] = (new Encryption())->decrypt($keys['secret_enc']);
        $this->rejected(fn () => $this->receive($keys, $this->event()));
    }
    private function geo(): int
    {
        $this->sql("INSERT INTO seo_ai_tasks(website_id,user_id,market_id,evidence_hash,kind,title,instructions,evidence_json,created_at) VALUES (?,?,1,?,'answer_gap','Clarify diving details','Review the current trip title','{}',NOW())", [$this->site,self::UID,hash('sha256', 'gap')]);
        return (int)$this->pdo->lastInsertId();
    }
    private function executor(): SeoExpertService
    {
        return new class ($this->db) extends SeoExpertService {
            public array $calls = [];
            public function approve(int $uid, int $id, array $in): array
            {
                $this->calls[] = ['approve',$uid,$id,$in];
                return [];
            }
            public function recheck(int $uid, int $id): array
            {
                $this->calls[] = ['recheck',$uid,$id];
                return [];
            }
            public function editTask(int $uid, int $id, array $in): array
            {
                $this->calls[] = ['edit',$uid,$id,$in];
                return ['preview_token' => 'exact-preview','version' => 1,'content' => $in['value'],'revised_task_id' => $id];
            }
        };
    }
    public function testGeoMustApplyExactReviewedTaskThenWaitForPublicEvidence(): void
    {
        $source = $this->geo();
        $executor = $this->executor();
        $s = new SeoImprovementWorkflows($this->db, $executor);
        $w = $s->prepare(self::UID, $this->site, ['kind' => 'geo','source_id' => $source,'target_url' => self::URL.'/trip']);
        $act = function (array $change) use ($s, &$w) {
            return $s->act(self::UID, $this->site, (int)$w['id'], array_replace(['version' => (int)$w['version'],'reviewed' => true], $change));
        };
        $w = $act(['operation' => 'link','task_id' => $this->task]);
        $this->rejected(fn () => $act(['operation' => 'verify']));
        $this->sql('UPDATE seo_expert_tasks SET expected_value=? WHERE id=?', ['Changed after link',$this->task]);
        $this->rejected(fn () => $act(['operation' => 'apply']));
        $w = $act(['operation' => 'link','task_id' => $this->task]);
        $w = $act(['operation' => 'apply']);
        $this->assertSame('awaiting_verification', $w['state']);
        $this->assertSame($this->run, $executor->calls[0][2]);
        $this->assertSame([$this->task], $executor->calls[0][3]['task_ids']);
        $this->rejected(fn () => $act(['operation' => 'link','task_id' => $this->task]));
        $this->sql("UPDATE seo_expert_runs SET status='completed' WHERE id=?", [$this->run]);
        $w = $act(['operation' => 'verify']);
        $this->assertSame('awaiting_verification', $w['state']);
        $this->assertSame(['recheck',self::UID,$this->run], $executor->calls[1]);
        $this->assertSame('needs_review', $this->sql('SELECT status FROM seo_ai_tasks WHERE id=?', [$source])->fetchColumn());
        $this->sql("UPDATE seo_expert_tasks SET status='verified',checked_at=UTC_TIMESTAMP() WHERE id=?", [$this->task]);
        $w = $act(['operation' => 'verify']);
        $this->assertSame('implementation_verified', $w['state']);
        $this->assertSame('done', $this->sql('SELECT status FROM seo_ai_tasks WHERE id=?', [$source])->fetchColumn());
        $this->assertCount(2, $executor->calls);
    }
    public function testGeoComparisonRejectsChangedModelsAndUsesOnlyExistingMatchingSamples(): void
    {
        $insert = function (string $week, string $date, string $model, int $profile): void {
            $question = 'Which operator offers diving holidays?';
            $hash = hash('sha256', $question);
            $this->sql("INSERT INTO seo_ai_calls(website_id,user_id,market_id,provider,question_hash,question,week_start,set_version,profile_version,status,reserved_cost,created_at) VALUES (?,?,1,'gemini',?,?,?,1,?,'completed',0,?)", [$this->site,self::UID,$hash,$question,$week,$profile,$date]);
            $call = (int)$this->pdo->lastInsertId();
            $this->sql("INSERT INTO seo_ai_answers(call_id,website_id,user_id,market_id,provider,question,question_hash,week_start,set_version,mentioned_brand,cited_domain,cited_urls,competitors_mentioned,answer_excerpt,model,cost_basis,usage_json,checked_at) VALUES (?,?,?,1,'gemini',?,?,?,1,1,NULL,'[]','[]','Saved grounded sample',?,'fixture','{}',?)", [$call,$this->site,self::UID,$question,$hash,$week,$model,$date]);
        };
        $insert('2026-10-12', '2026-10-12 09:00:00', 'model-v1', 1);
        $insert('2026-10-19', '2026-10-19 09:00:00', 'model-v2', 1);
        $s = new SeoImprovementWorkflows($this->db, $this->executor());
        $empty = $s->compare(self::UID, $this->site, 1, '2026-10-15 00:00:00');
        $this->assertSame('waiting_comparable_measurement', $empty['state']);
        $insert('2026-10-26', '2026-10-26 09:00:00', 'model-v1', 1);
        $result = $s->compare(self::UID, $this->site, 1, '2026-10-15 00:00:00');
        $this->assertCount(1, $result['pairs']);
        $this->assertNull($result['pairs'][0]['citation_after']);
        $this->assertFalse($result['causality_proven']);
        $this->assertFalse($result['new_charge']);
        $this->assertSame('waiting_comparable_measurement',$s->compare(self::UID,$this->site,1,'2026-10-27 00:00:00','2026-10-15 00:00:00')['state']);
        $this->assertSame([], $s->compare(self::UID + 1, $this->site, 1, '2026-10-15 00:00:00')['pairs']);
    }
    public function testStaleFactsInvalidatePreviewAndRestartKeepsReviewHistory(): void
    {
        $source = $this->geo();
        $s = new SeoImprovementWorkflows($this->db, $this->executor());
        $w = $s->prepare(self::UID, $this->site, ['kind' => 'geo','source_id' => $source,'target_url' => self::URL.'/trip']);
        $this->sql('UPDATE business_hub_profiles SET version=version+1 WHERE website_id=?', [$this->site]);
        $this->rejected(fn () => $s->act(self::UID, $this->site, (int)$w['id'], ['version' => $w['version'],'operation' => 'link','task_id' => $this->task,'reviewed' => true]));
        $fresh = $s->act(self::UID, $this->site, (int)$w['id'], ['version' => $w['version'],'operation' => 'restart','reviewed' => true,'target_url' => self::URL.'/correct-page']);
        $this->assertSame(self::URL.'/correct-page', $fresh['target_url']);
        $this->assertNotSame($w['profile_hash'], $fresh['profile_hash']);
        $this->assertCount(1, json_decode($fresh['evidence_json'], true)['review_history']);
        $this->rejected(fn () => $s->act(self::UID + 1, $this->site, (int)$w['id'], ['version' => $fresh['version'],'operation' => 'restart','reviewed' => true]));
    }
    public function testRefreshPreservesExistingUrlAndUnsupportedNativePagesRemainManual(): void
    {
        $this->sql("UPDATE seo_expert_tasks SET kind='content',status='verified',is_active=1,published_url=?,expected_value=? WHERE id=?", [self::URL.'/guides/diving',str_repeat('Confirmed diving facts. ', 20),$this->task]);
        $this->sql("UPDATE seo_expert_runs SET status='completed' WHERE id=?", [$this->run]);
        $this->sql("INSERT INTO seo_content_refresh_tasks(website_id,user_id,page_hash,page_url,week_start,brief_json,created_at) VALUES (?,?,?,?,?,'{}',NOW())", [$this->site,self::UID,hash('sha256', 'guide'),self::URL.'/guides/diving',gmdate('Y-m-d')]);
        $source = (int)$this->pdo->lastInsertId();
        $executor = $this->executor();
        $s = new SeoImprovementWorkflows($this->db, $executor);
        $w = $s->prepare(self::UID, $this->site, ['kind' => 'refresh','source_id' => $source]);
        $this->assertSame('draft', $w['state']);
        $this->rejected(fn () => $s->act(self::UID, $this->site, (int)$w['id'], ['version' => $w['version'],'operation' => 'apply','reviewed' => true]));
        $w = $s->act(self::UID, $this->site, (int)$w['id'], ['version' => $w['version'],'operation' => 'preview','value' => str_repeat('Reviewed diving information. ', 20),'meta_description' => 'Current diving guide']);
        $w = $s->act(self::UID, $this->site, (int)$w['id'], ['version' => $w['version'],'operation' => 'apply','reviewed' => true]);
        $this->assertSame('awaiting_verification', $w['state']);
        $this->assertSame(self::URL.'/guides/diving', $w['target_url']);
        $this->assertSame('exact-preview', $executor->calls[1][3]['preview_token']);
        $this->sql("INSERT INTO seo_content_refresh_tasks(website_id,user_id,page_hash,page_url,week_start,brief_json,created_at) VALUES (?,?,?,?,?,'{}',NOW())", [$this->site,self::UID,hash('sha256', 'native'),self::URL.'/native-trip',gmdate('Y-m-d')]);
        $native = (int)$this->pdo->lastInsertId();
        $manual = $s->prepare(self::UID, $this->site, ['kind' => 'refresh','source_id' => $native]);
        $this->assertSame('needs_client', $manual['state']);
        $this->assertNull($manual['task_id']);
        $this->assertSame(1, (int)$this->sql('SELECT COUNT(*) FROM seo_expert_tasks WHERE website_id=?', [$this->site])->fetchColumn());
    }
    public function testLocaleSourcesMustMatchActualRegionsAndApprovalThenDeliveryAreSeparate(): void
    {
        $reader = new class () extends SeoExpertPageContext {
            public bool $bad = false;
            public bool $delivered = false;
            public bool $duplicate = false;
            public function fresh(string $url): array
            {
                $lang = str_ends_with($url, '/uk') ? 'en-GB' : 'en-US';
                $alternates = $this->delivered ? array_map(static fn ($l, $u) => ['lang' => $l,'href' => $u], ['en-GB','en-US'], ['https://professional.example/uk','https://professional.example/us']) : [];
                if ($this->duplicate) {
                    $alternates[] = ['lang' => 'en-GB','href' => 'https://professional.example/old'];
                }
                return ['ok' => true,'http_status' => 200,'final_url' => $url,'canonical' => $url,'lang' => $this->bad ? 'en-US' : $lang,'robots' => '','signals' => ['hreflang' => $alternates]];
            }
        };
        $s = new SeoExternalLocales($this->db, $reader);
        $map = ['en-GB' => self::URL.'/uk','en-US' => self::URL.'/us'];
        $r = $s->save(self::UID, $this->site, ['map' => $map,'version' => 0]);
        $this->rejected(fn () => $s->act(self::UID, $this->site, ['operation' => 'approve','version' => 1,'reviewed' => true]));
        $reader->bad = true;
        $r = $s->act(self::UID, $this->site, ['operation' => 'verify','version' => 1]);
        $this->assertSame('needs_review', $r['configuration']['verification']['state']);
        $reader->bad = false;
        $r = $s->act(self::UID, $this->site, ['operation' => 'verify','version' => 2]);
        $r = $s->act(self::UID, $this->site, ['operation' => 'approve','version' => 3,'reviewed' => true]);
        $this->assertSame('approved', $r['configuration']['state']);
        $rules = EdgeRules::rulesFor($this->db, $this->site, 'professional.example');
        $this->assertSame($map, $rules['page_rules']['/uk']['hreflang']);
        $r = $s->act(self::UID, $this->site, ['operation' => 'delivery','version' => 4]);
        $this->assertFalse($r['configuration']['verification']['delivery']['complete']);
        $reader->delivered = true;
        $r = $s->act(self::UID, $this->site, ['operation' => 'delivery','version' => 5]);
        $this->assertTrue($r['configuration']['verification']['delivery']['complete']);
        $reader->duplicate = true;
        $r = $s->act(self::UID, $this->site, ['operation' => 'delivery','version' => 6]);
        $this->assertFalse($r['configuration']['verification']['delivery']['complete']);
        $s->act(self::UID, $this->site, ['operation' => 'rollback','version' => 7,'reviewed' => true]);
        $rules = EdgeRules::rulesFor($this->db, $this->site, 'professional.example');
        $this->assertArrayNotHasKey('/uk', $rules['page_rules'] ?? []);
    }
    public function testPipelineFailuresStayScopedToTheirOwnerAndDoNotHideOtherSources(): void
    {
        $queue = new QueueManager($this->db);
        $owned = $queue->push('AiVisibilityCheckJob', ['user_id' => self::UID,'website_id' => $this->site]);
        $other = $queue->push('SeoExpertCycleJob', ['user_id' => self::UID,'website_id' => $this->site + 1000]);
        $this->sql("UPDATE jobs SET status='failed',completed_at=UTC_TIMESTAMP() WHERE id IN (?,?)", [$owned,$other]);
        $health = (new SeoPipelineHealth($this->db))->inspect(self::UID, $this->site);
        $this->assertSame('needs_review', $health['pipelines']['ai']['state']);
        $this->assertSame(0, $health['pipelines']['crawl']['failed_jobs']);
        $this->assertSame('not_configured', $health['pipelines']['reports']['state']);
        $this->assertSame('not_observed', $health['pipelines']['search']['state']);
        $this->assertSame('not_observed', $health['pipelines']['ai_gemini']['state']);
    }
    public function testFailedSourceReverificationWithdrawsPreviouslyApprovedMap(): void
    {
        $reader = new class () extends SeoExpertPageContext {
            public bool $bad = false;
            public function fresh(string $url): array
            {
                return ['ok' => true,'http_status' => 200,'canonical' => $url,'lang' => str_ends_with($url, '/de') ? 'de-DE' : 'en-GB','robots' => $this->bad ? 'noindex' : ''];
            }
        };
        $s = new SeoExternalLocales($this->db, $reader);
        $s->save(self::UID, $this->site, ['version' => 0,'map' => ['en-GB' => self::URL.'/uk','de-DE' => self::URL.'/de']]);
        $s->act(self::UID, $this->site, ['operation' => 'verify','version' => 1]);
        $s->act(self::UID, $this->site, ['operation' => 'approve','version' => 2,'reviewed' => true]);
        $reader->bad = true;
        $r = $s->act(self::UID, $this->site, ['operation' => 'verify','version' => 3]);
        $this->assertSame('draft', $r['configuration']['state']);
        $this->rejected(fn () => $s->act(self::UID, $this->site, ['operation' => 'approve','version' => 4,'reviewed' => true]));
        $this->assertArrayNotHasKey('/uk', EdgeRules::rulesFor($this->db, $this->site, 'professional.example')['page_rules'] ?? []);
    }
}
