<?php

use PHPUnit\Framework\TestCase;

/** Real task transitions and EdgeRules inventory with an injected public reader; no customer/provider requests. */
final class SeoDjangoConnectorExecutionTest extends TestCase
{
    private const UID = 999954;
    private const SITE_URL = 'https://django-diving.example';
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
        $this->sql("INSERT INTO users(id,email,password,company_name,created_at) VALUES (?, 'django-execution@tourfecto.test','x','Diving owner',NOW())", [self::UID]);
        $this->sql('INSERT INTO websites(user_id,main_url,company_name) VALUES (?, ?, ?)', [self::UID, self::SITE_URL, 'Diving owner']);
        $this->site = (int) $this->pdo->lastInsertId();
        $facts = ['source_site_url' => self::SITE_URL, 'business_name' => 'Diving owner', 'business_facts' => 'We offer diving holidays.'];
        $brief = $facts + ['shared_profile' => ['version' => 1, 'facts' => $facts], 'language' => 'en'];
        $this->sql('INSERT INTO business_hub_profiles(website_id,user_id,version,facts_json,confirmed_at,created_at,updated_at) VALUES (?,?,1,?,NOW(),NOW(),NOW())', [$this->site, self::UID, json_encode($facts)]);
        $this->sql("INSERT INTO seo_expert_sites(website_id,user_id,brief_json,policy_json,status,budget_month,created_at,updated_at) VALUES (?,?,?,'{}','paused',?,NOW(),NOW())", [$this->site, self::UID, json_encode($brief), gmdate('Y-m')]);
        $this->sql("INSERT INTO seo_expert_runs(website_id,user_id,request_key,status,version,snapshot_json,created_at,updated_at) VALUES (?,?,'django-execution','completed',1,?,NOW(),NOW())", [$this->site, self::UID, json_encode(['brief' => $brief, 'pages' => [], 'report_sent' => 'fixture-delivery-disabled'])]);
        $this->run = (int) $this->pdo->lastInsertId();
        $this->sql("INSERT INTO seo_expert_tasks(run_id,website_id,user_id,kind,category,page_url,page_path,title,instructions,field_name,expected_value,status,is_active,created_at,updated_at) VALUES (?,?,?,'content','aeo',?,'/','Diving guide','Reviewed diving information','content',?,'approved',0,NOW(),NOW())", [$this->run, $this->site, self::UID, self::SITE_URL . '/', str_repeat('Practical information for planning a diving holiday. ', 8)]);
        $this->task = (int) $this->pdo->lastInsertId();
        $row = $this->row();
        $this->sql('UPDATE seo_expert_tasks SET evidence_json=? WHERE id=?', [json_encode(['editorial_review' => SeoEditorialReview::stamp($row, self::UID)]), $this->task]);
    }

    protected function tearDown(): void { if (isset($this->pdo)) $this->clean(); }

    private function sql(string $query, array $args = []): PDOStatement
    {
        $statement = $this->pdo->prepare($query);
        $statement->execute($args);
        return $statement;
    }

    private function row(): array { return $this->sql('SELECT * FROM seo_expert_tasks WHERE id=?', [$this->task])->fetch(PDO::FETCH_ASSOC); }

    private function clean(): void
    {
        $this->pdo->exec("DELETE FROM jobs WHERE job_class='SeoImpactCollectJob' AND JSON_VALID(payload) AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.monitor_id')) IN (SELECT CAST(id AS CHAR) FROM seo_impact_monitors WHERE user_id=" . self::UID . ")");
        $this->pdo->exec("DELETE FROM jobs WHERE job_class='SeoExpertExecuteJob' AND JSON_VALID(payload) AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.run_id')) IN (SELECT CAST(id AS CHAR) FROM seo_expert_runs WHERE user_id=" . self::UID . ")");
        $this->pdo->exec("DELETE FROM edge_connections WHERE website_id IN (SELECT id FROM websites WHERE user_id=" . self::UID . ")");
        foreach (['seo_auto_impact_monitors', 'seo_impact_monitors', 'seo_impact_changes', 'platform_connections', 'seo_content_quality', 'seo_expert_runs', 'seo_expert_sites', 'business_hub_profiles', 'websites', 'users'] as $table) {
            $column = $table === 'users' ? 'id' : 'user_id';
            $this->pdo->exec("DELETE FROM $table WHERE $column=" . self::UID);
        }
    }

    private function service(array $context): SeoExpertService
    {
        $reader = new class($context) extends SeoExpertPageContext {
            public function __construct(private array $context) {}
            public function fresh(string $url): array
            {
                return $this->context + ['ok' => true, 'url' => $url, 'final_url' => $url,
                    'title' => 'Diving holidays', 'text' => 'Confirmed diving information.', 'wordpress' => false];
            }
        };
        return new class($this->db, null, $reader) extends SeoExpertService {
            protected function notifySearchEngines(int $uid, int $wid, int $id): void {} // Real task application, no external indexing submission.
        };
    }

    private function publish(array $context): void
    {
        $method = new ReflectionMethod(SeoExpertService::class, 'publishContent');
        $run = $this->sql('SELECT * FROM seo_expert_runs WHERE id=?', [$this->run])->fetch(PDO::FETCH_ASSOC);
        $method->invoke($this->service($context), $this->row(), $run);
    }

    public function testMetadataOnlyDjangoDoesNotActivateArticleOrPlaceItInPublicRules(): void
    {
        $this->publish(['connector_version' => '4', 'connector_platform' => 'django', 'connector_features' => 'body links']);
        $task = $this->row();
        $this->assertSame('needs_client', $task['status']);
        $this->assertSame(0, (int) $task['is_active']);
        $this->assertNull($task['published_url']);
        $this->assertStringContainsString('configured site article/index templates', json_decode($task['evidence_json'], true)['reason']);
        $this->assertSame([], EdgeRules::rulesFor($this->db, $this->site, 'django-diving.example')['articles']);
    }

    public function testConfiguredDjangoPublishesThroughTheExistingReviewedRulesInventory(): void
    {
        $this->publish(['connector_version' => '4', 'connector_platform' => 'django', 'connector_features' => 'body links guides', 'guide_layout' => 'configured']);
        $task = $this->row();
        $this->assertSame('active', $task['status']);
        $this->assertSame(1, (int) $task['is_active']);
        $this->assertSame(self::SITE_URL . '/guides/diving-guide', $task['published_url']);
        $this->assertNull($task['external_post_id']);
        $this->assertSame('django', json_decode($task['before_json'], true)['connector_platform']);
        $rules = EdgeRules::rulesFor($this->db, $this->site, 'django-diving.example');
        $this->assertSame(trim($task['expected_value']), $rules['articles']['diving-guide']['body']);
        $this->assertSame($task['published_url'], $rules['articles']['diving-guide']['url']);
    }

    public function testLegacyPhpConnectorKeepsItsExistingPublicationPath(): void
    {
        $this->publish(['connector_version' => '4', 'connector_features' => 'body links']);
        $task = $this->row();
        $this->assertSame('active', $task['status']);
        $this->assertSame(self::SITE_URL . '/guides/diving-guide', $task['published_url']);
        $this->assertSame('php', json_decode($task['before_json'], true)['connector_platform']);
    }

    public function testImportedWordpressAssetHintsCannotBlockAnExplicitConfiguredDjangoAdapter(): void
    {
        $this->publish(['connector_version' => '4', 'connector_platform' => 'django', 'connector_features' => 'body links guides',
            'guide_layout' => 'configured', 'wordpress' => true, 'text' => 'Legacy wp-content assets imported into this Django website.']);
        $this->assertSame('active', $this->row()['status']);
        $this->assertSame('django', json_decode($this->row()['before_json'], true)['connector_platform']);
    }

    public function testDjangoGuide404NeverFallsBackToThePhpHomepageQuery(): void
    {
        $this->publish(['connector_version' => '4', 'connector_platform' => 'django', 'connector_features' => 'body links guides', 'guide_layout' => 'configured']);
        $url = $this->row()['published_url'];
        $reader = new class extends SeoExpertPageContext {
            public array $requested = [];
            public function fresh(string $url): array
            {
                $this->requested[] = $url;
                return ['ok' => false, 'http_status' => 404, 'final_url' => $url, 'url' => $url,
                    'title' => '', 'text' => '', 'robots' => ''];
            }
            public function publicationSitemap(string $siteUrl, string $articleUrl, bool $connector, string $platform = ''): array
            {
                return ['state' => 'not_measured'];
            }
            public function publicationLinks(array $urls, string $siteUrl): array { return []; }
        };
        // Last verification attempt avoids a future retry; no provider or public request occurs.
        (new SeoExpertService($this->db, null, $reader))->execute($this->run, 'verify', 3);
        $task = $this->row();
        $this->assertSame([$url], $reader->requested);
        $this->assertSame($url, $task['published_url']);
        $this->assertSame('needs_client', $task['status']);
        $this->assertSame('not_seen', json_decode($task['evidence_json'], true)['state']);
        $this->assertStringNotContainsString('tf_article', implode(' ', $reader->requested));
    }

    public function testReviewedMetadataIsActivatedForDjangoAndDeliveredThroughTheExistingRuleFeed(): void
    {
        $old = 'Existing diving holiday title';
        $new = 'Red Sea diving holidays and practical trip information';
        $this->sql("UPDATE seo_expert_tasks SET kind='metadata',category='seo',field_name='title',expected_value=?,before_json=?,evidence_json=NULL WHERE id=?", [$new, json_encode([$old]), $this->task]);
        $this->sql("UPDATE seo_expert_sites SET status='active' WHERE website_id=?", [$this->site]);
        $this->sql("UPDATE seo_expert_runs SET status='executing',approved_at=NOW() WHERE id=?", [$this->run]);
        $context = ['connector_version' => '4', 'connector_platform' => 'django', 'connector_features' => 'body links',
            'title' => $old, 'values' => ['title' => [$old]], 'robots' => '', 'canonical' => self::SITE_URL . '/'];
        $this->service($context)->execute($this->run, 'apply');
        $task = $this->row();
        $this->assertSame('active', $task['status']);
        $this->assertSame(1, (int) $task['is_active']);
        $rules = EdgeRules::rulesFor($this->db, $this->site, 'django-diving.example');
        $this->assertSame($new, $rules['page_rules']['/']['title']);
        $this->assertSame([$old], json_decode($task['before_json'], true));
    }

    public function testSavedWordpressLoginCannotBypassTheCurrentDjangoGuideConfiguration(): void
    {
        // Deliberately unreadable credentials: a Django path must not attempt WordPress publishing.
        $this->sql("INSERT INTO platform_connections(website_id,user_id,platform,access_token,external_location_id,status) VALUES (?,?,'wordpress','old-unreadable-token',?,'connected')", [$this->site, self::UID, self::SITE_URL]);
        $context = ['connector_version' => '4', 'connector_platform' => 'django', 'connector_features' => 'body links'];
        $probe = $this->service($context)->probe(self::UID, $this->site);
        $this->assertSame('needs_configuration', $probe['publishing']['state']);
        $this->publish($context);
        $this->assertSame('needs_client', $this->row()['status']);
        $this->assertNull($this->row()['published_url']);
        $this->assertStringContainsString('Django connector', json_decode($this->row()['evidence_json'], true)['reason']);
    }

    public function testDjangoProbeLabelsPublicCapabilityWithoutPretendingItAuthenticated(): void
    {
        $result = $this->service(['connector_version' => '4', 'connector_platform' => 'django', 'connector_features' => 'body links guides', 'guide_layout' => 'configured'])->probe(self::UID, $this->site);
        $this->assertSame('publicly_observed', $result['connector']['state']);
        $this->assertSame('django', $result['connector']['platform']);
        $this->assertSame(['body', 'links', 'guides'], $result['connector']['features']);
        $this->assertSame('publicly_observed', $result['publishing']['state']);
        $this->assertFalse($result['publishing']['authenticated']);
        $this->assertSame('not_connected', $result['metrics']['gsc']['state']);
    }
}
