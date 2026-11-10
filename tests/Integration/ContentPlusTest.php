<?php

/**
 * Roadmap section 5 regressions: approval before scheduling (approved-then-edited is held), idempotent cron publishing,
 * repurposing (text drafts only, owner-only, language guard), translation drafts + hreflang, content decay list,
 * newsletter signup (honeypot, rate limit, double opt-in into the owner's list).
 */

use PHPUnit\Framework\TestCase;

final class FakeContentAi
{
    public int $calls = 0;
    /** @var callable */
    private $responder;

    public function __construct(callable $responder)
    {
        $this->responder = $responder;
    }

    public function generateContent(string $prompt, array $options = []): array
    {
        $this->calls++;
        return ['success' => true, 'data' => ($this->responder)($prompt, $options), 'tokens_used' => 10];
    }
}

final class FakePublishHandler
{
    public static int $published = 0;

    public function handle(array $payload): void
    {
        self::$published++;
        Database::getInstance()->query("UPDATE ai_articles SET status = 'published', published_at = NOW(), scheduled_job_id = NULL WHERE id = ? AND status = 'scheduled'", [(int) $payload['article_id']]);
    }
}

final class ContentPlusTest extends TestCase
{
    private const SITE = 987710;
    private int $owner = 0;
    private int $other = 0;
    private array $savedPost = [];
    private array $savedServer = [];
    private array $savedGet = [];

    protected function setUp(): void
    {
        $this->savedPost = $_POST;
        $this->savedServer = $_SERVER;
        $this->savedGet = $_GET;
        // اختبارات تانية بتسيب CONTENT_TYPE=application/json فالمتحكم يقرا جسم فاضي بدل $_POST (ترتيب عشوائي)
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $pdo = Database::getInstance()->getConnection();
        $this->assertSame(TOURFECTO_TEST_DB, (string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        new ArticleWorkflowService();
        new HostedBlogService();
        $this->owner = createTestUser();
        $this->other = createTestUser();
        FakePublishHandler::$published = 0;
    }

    protected function tearDown(): void
    {
        $_POST = $this->savedPost;
        $_SERVER = $this->savedServer;
        $_GET = $this->savedGet;
        $db = Database::getInstance();
        $ids = implode(',', [$this->owner, $this->other]);
        $db->query("DELETE FROM article_approvals WHERE user_id IN ($ids)");
        $db->query("DELETE FROM article_derivatives WHERE user_id IN ($ids)");
        $db->query("DELETE FROM article_variants WHERE user_id IN ($ids)");
        $db->query("DELETE FROM ai_articles WHERE user_id IN ($ids)");
        $db->query('DELETE FROM hosted_blog_posts WHERE website_id = ' . self::SITE);
        $db->query('DELETE FROM hosted_blogs WHERE website_id = ' . self::SITE);
        $db->query("DELETE FROM email_list_subscriber WHERE list_id IN (SELECT id FROM email_lists WHERE user_id IN ($ids))");
        $db->query("DELETE FROM email_subscribers WHERE user_id IN ($ids)");
        $db->query("DELETE FROM email_lists WHERE user_id IN ($ids)");
        $db->query("DELETE FROM users WHERE id IN ($ids)");
    }

    private function article(string $status = 'completed', string $lang = 'en', ?int $user = null, array $extra = []): int
    {
        $db = Database::getInstance();
        $db->query(
            "INSERT INTO ai_articles (user_id, website_id, topic, target_language, title, meta_description, slug, content, word_count, status, scheduled_at, published_at, published_url, suggested_keywords)
             VALUES (?, ?, ?, ?, ?, 'meta', ?, ?, 30, ?, ?, ?, ?, ?)",
            [$user ?? $this->owner, self::SITE, $extra['topic'] ?? 'Hurghada diving trips', $lang, 'Diving in Hurghada', 'diving-in-hurghada-' . uniqid(),
                "# Diving\n\nThe reef is great for beginners and takes about two hours by boat.", $status,
                $status === 'scheduled' ? date('Y-m-d H:i:s', strtotime($extra['due'] ?? '-10 minutes')) : null,
                $status === 'published' ? ($extra['published_at'] ?? date('Y-m-d H:i:s')) : null,
                $status === 'published' ? 'https://example.test/a' : null,
                json_encode($extra['keywords'] ?? [])]
        );
        return (int) $db->getConnection()->lastInsertId();
    }

    private function artStatus(int $id): string
    {
        return (string) Database::getInstance()->query('SELECT status FROM ai_articles WHERE id = ?', [$id])[0]['status'];
    }

    private function asUser(Controller $c, int $id): Controller
    {
        foreach (['authenticated' => true, 'user' => ['id' => $id, 'role' => 'user']] as $prop => $value) {
            $r = new ReflectionProperty(Controller::class, $prop);
            $r->setAccessible(true);
            $r->setValue($c, $value);
        }
        return $c;
    }

    // ---------------- approval + schedule ----------------

    public function testApprovalStatesAndEditAfterApprovalNeedsReapproval(): void
    {
        $wf = new ArticleWorkflowService();
        $id = $this->article();
        $row = fn () => Database::getInstance()->query('SELECT * FROM ai_articles WHERE id = ?', [$id])[0];
        $this->assertSame('draft', $wf->state($row())['state']);

        $this->assertTrue($wf->approve($id, $this->owner, $this->owner)['success']);
        $this->assertSame('approved', $wf->state($row())['state']);
        $this->assertTrue($wf->isApprovalCurrent($id));

        Database::getInstance()->query("UPDATE ai_articles SET content = CONCAT(content, ' Edited after approval.') WHERE id = ?", [$id]);
        $this->assertSame('needs_reapproval', $wf->state($row())['state']);
        $this->assertFalse($wf->isApprovalCurrent($id));
        $this->assertSame('edited_after_approval', $wf->publishBlockReason($id));

        $this->assertTrue($wf->approve($id, $this->owner, $this->owner)['success']);
        $this->assertNull($wf->publishBlockReason($id));
    }

    public function testApproveIsOwnerOnlyAndNotForUnfinishedArticles(): void
    {
        $wf = new ArticleWorkflowService();
        $id = $this->article();
        $this->assertSame('not_found', $wf->approve($id, $this->other, $this->other)['error']);
        $this->assertSame('not_ready', $wf->approve($this->article('generating'), $this->owner, $this->owner)['error']);
        $this->assertNull($wf->preview($id, $this->other));
        $this->assertNotNull($wf->preview($id, $this->owner));
    }

    public function testScheduleEndpointRefusesUnapprovedAndEditedArticles(): void
    {
        $id = $this->article();
        $c = $this->asUser(new AIController(), $this->owner);
        $res = $c->scheduleArticle(['id' => $id]);
        $this->assertFalse($res['success']);
        $this->assertSame(409, $res['code']);
        $this->assertTrue($res['details']['needs_approval'] ?? $res['data']['needs_approval'] ?? false);
        $this->assertSame('completed', $this->artStatus($id));
    }

    public function testApprovedThenEditedScheduledArticleIsHeldNotPublished(): void
    {
        $db = Database::getInstance();
        $wf = new ArticleWorkflowService();
        $id = $this->article();
        $wf->approve($id, $this->owner, $this->owner);
        $db->query("UPDATE ai_articles SET status = 'scheduled', scheduled_at = DATE_SUB(NOW(), INTERVAL 10 MINUTE) WHERE id = ?", [$id]);
        $db->query("UPDATE ai_articles SET title = 'Changed title after approval' WHERE id = ?", [$id]);

        $stats = (new ScheduledArticlePublisher($db, fn () => new FakePublishHandler()))->run();
        $this->assertSame(1, $stats['held']);
        $this->assertSame(0, FakePublishHandler::$published);
        $this->assertSame('completed', $this->artStatus($id));
        $row = $db->query('SELECT scheduled_at, error_message FROM ai_articles WHERE id = ?', [$id])[0];
        $this->assertNull($row['scheduled_at']);
        $this->assertNotEmpty($row['error_message']);

        // the real queue job refuses it too
        $db->query("UPDATE ai_articles SET status = 'scheduled', scheduled_at = NOW() WHERE id = ?", [$id]);
        (new PublishScheduledArticleJob(fn () => $this->fail('must not publish')))->handle(['article_id' => $id, 'website_id' => self::SITE]);
        $this->assertSame('completed', $this->artStatus($id));
    }

    public function testCronPublishesDueApprovedArticleOnceAndIgnoresFutureOnes(): void
    {
        $db = Database::getInstance();
        $wf = new ArticleWorkflowService();
        $due = $this->article();
        $future = $this->article();
        $wf->approve($due, $this->owner, $this->owner);
        $wf->approve($future, $this->owner, $this->owner);
        $db->query("UPDATE ai_articles SET status = 'scheduled', scheduled_at = DATE_SUB(NOW(), INTERVAL 10 MINUTE) WHERE id = ?", [$due]);
        $db->query("UPDATE ai_articles SET status = 'scheduled', scheduled_at = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE id = ?", [$future]);

        $pub = new ScheduledArticlePublisher($db, fn () => new FakePublishHandler());
        $first = $pub->run();
        $second = $pub->run();
        $this->assertSame(1, $first['published']);
        $this->assertSame(0, $second['due']);
        $this->assertSame(1, FakePublishHandler::$published);
        $this->assertSame('published', $this->artStatus($due));
        $this->assertSame('scheduled', $this->artStatus($future));
    }

    public function testCronRespectsAnotherWorkerHoldingTheLock(): void
    {
        $db = Database::getInstance();
        $id = $this->article();
        (new ArticleWorkflowService())->approve($id, $this->owner, $this->owner);
        $db->query("UPDATE ai_articles SET status = 'scheduled', scheduled_at = DATE_SUB(NOW(), INTERVAL 10 MINUTE) WHERE id = ?", [$id]);
        // a second connection holds the lock like a concurrent worker would
        $cfg = $db->getConnection();
        $dsn = $cfg->query('SELECT 1')->fetchColumn();
        $this->assertSame('1', (string) $dsn);
        $other = new PDO(sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', getenv('DB_HOST') ?: '127.0.0.1', TOURFECTO_TEST_DB), getenv('DB_USER') ?: 'root', getenv('DB_PASS') ?: '');
        $this->assertSame('1', (string) $other->query("SELECT GET_LOCK('tf_pub_article_$id', 0)")->fetchColumn());
        $stats = (new ScheduledArticlePublisher($db, fn () => new FakePublishHandler()))->run();
        $this->assertSame(1, $stats['skipped']);
        $this->assertSame(0, FakePublishHandler::$published);
        $other->query("SELECT RELEASE_LOCK('tf_pub_article_$id')");
    }

    public function testCronEntryIsRegisteredAndScriptExists(): void
    {
        $schedule = require dirname(__DIR__, 2) . '/cron/schedule.php';
        $this->assertSame('publish_due_articles.php', $schedule['publish_due_articles']['file']);
        $this->assertFileExists(dirname(__DIR__, 2) . '/cron/' . $schedule['publish_due_articles']['file']);
    }

    public function testCalendarShowsApprovedAndNeedsReapprovalStates(): void
    {
        $db = Database::getInstance();
        $wf = new ArticleWorkflowService();
        $id = $this->article();
        $calendar = new ContentCalendarService($db);
        $m = new ReflectionMethod($calendar, 'writtenState');
        $m->setAccessible(true);
        $this->assertSame('written', $m->invoke($calendar, $id));
        $wf->approve($id, $this->owner, $this->owner);
        $this->assertSame('approved', $m->invoke($calendar, $id));
        $db->query("UPDATE ai_articles SET content = 'changed body text' WHERE id = ?", [$id]);
        $this->assertSame('needs_reapproval', $m->invoke($calendar, $id));
    }

    // ---------------- repurpose ----------------

    public function testRepurposeStoresThreeTextDraftsAndNeverPublishes(): void
    {
        $ai = new FakeContentAi(fn () => json_encode(['social_post' => 'Dive into the reef! #hurghada', 'newsletter' => 'Read how beginners dive. [LINK]', 'video_script' => "[Hook] Ever dived?\n[Scene 1] Boat"]));
        $id = $this->article('completed');
        $r = (new ArticleRepurposeService(null, $ai))->generate($id, $this->owner);
        $this->assertTrue($r['success']);
        $this->assertCount(3, $r['drafts']);
        $this->assertSame(['social_post', 'newsletter', 'video_script'], array_column($r['drafts'], 'kind'));
        $this->assertSame('completed', $this->artStatus($id), 'repurposing must not change publishing state');
        $this->assertSame(0, (int) Database::getInstance()->query('SELECT COUNT(*) c FROM hosted_blog_posts WHERE website_id = ' . self::SITE)[0]['c']);

        // regenerate replaces, does not duplicate
        (new ArticleRepurposeService(null, $ai))->generate($id, $this->owner);
        $this->assertCount(3, (new ArticleRepurposeService())->drafts($id, $this->owner));
        // not visible to another account
        $this->assertSame([], (new ArticleRepurposeService())->drafts($id, $this->other));
        $this->assertSame('not_found', (new ArticleRepurposeService(null, $ai))->generate($id, $this->other)['error']);
        // editing the article marks the drafts stale
        Database::getInstance()->query("UPDATE ai_articles SET content = 'brand new content' WHERE id = ?", [$id]);
        $this->assertTrue((new ArticleRepurposeService())->drafts($id, $this->owner)[0]['stale']);
    }

    public function testRepurposeRejectsMixedLanguageAndBadOutput(): void
    {
        $id = $this->article('completed', 'en');
        $mixed = new FakeContentAi(fn () => json_encode(['social_post' => 'مرحبا بكم', 'newsletter' => 'x', 'video_script' => 'y']));
        $this->assertSame('language_mixed', (new ArticleRepurposeService(null, $mixed))->generate($id, $this->owner)['error']);
        $bad = new FakeContentAi(fn () => 'not json');
        $this->assertSame('bad_output', (new ArticleRepurposeService(null, $bad))->generate($id, $this->owner)['error']);
        $this->assertSame([], (new ArticleRepurposeService())->drafts($id, $this->owner));
        $this->assertSame('not_ready', (new ArticleRepurposeService(null, $bad))->generate($this->article('generating'), $this->owner)['error']);
    }

    // ---------------- translation + hreflang ----------------

    private function frAi(): FakeContentAi
    {
        return new FakeContentAi(function (string $prompt, array $o) {
            $lang = $o['output_language'];
            return json_encode(['title' => "Plongee ($lang)", 'meta_description' => "meta $lang", 'content' => "# Titre $lang\n\nTexte traduit.", 'faqs' => [['question' => "Q $lang", 'answer' => "A $lang"]]]);
        });
    }

    public function testTranslationCreatesSeparateDraftsLinkedToSource(): void
    {
        $src = $this->article('published', 'en');
        $charged = [];
        $r = (new ArticleTranslationService(null, $this->frAi()))->translate($src, $this->owner, ['fr', 'de', 'es'], null, function ($l) use (&$charged) { $charged[] = $l; });
        $this->assertTrue($r['success']);
        $this->assertSame(['fr', 'de', 'es'], $charged);
        foreach (['fr', 'de', 'es'] as $l) {
            $this->assertSame('created', $r['results'][$l]['status']);
            $row = Database::getInstance()->query('SELECT * FROM ai_articles WHERE id = ?', [$r['results'][$l]['article_id']])[0];
            $this->assertSame('completed', $row['status'], 'translation is a draft, never published');
            $this->assertSame($l, $row['target_language']);
            $this->assertNull($row['published_url']);
        }
        $this->assertCount(3, (new ArticleTranslationService())->variants($src, $this->owner));
        // running again creates nothing new
        $again = (new ArticleTranslationService(null, $this->frAi()))->translate($src, $this->owner, ['fr']);
        $this->assertSame('exists', $again['results']['fr']['status']);
    }

    public function testTranslationLimitsOwnerAndSourceLanguage(): void
    {
        $src = $this->article('completed', 'en');
        $svc = new ArticleTranslationService(null, $this->frAi());
        $this->assertSame('too_many', $svc->translate($src, $this->owner, ['fr', 'de', 'es', 'it'])['error']);
        $this->assertSame('no_languages', $svc->translate($src, $this->owner, ['en', 'xx'])['error']);
        $this->assertSame('not_found', $svc->translate($src, $this->other, ['fr'])['error']);
        $created = $svc->translate($src, $this->owner, ['fr']);
        $variantId = $created['results']['fr']['article_id'];
        $this->assertSame('is_translation', $svc->translate($variantId, $this->owner, ['de'])['error']);
    }

    public function testTranslationGateStopsBeforeSpendingAndMixedLanguageIsRejected(): void
    {
        $src = $this->article('completed', 'ar');
        $ai = $this->frAi();
        $r = (new ArticleTranslationService(null, $ai))->translate($src, $this->owner, ['fr'], fn () => 'quota_exhausted');
        $this->assertSame('blocked', $r['results']['fr']['status']);
        $this->assertSame(0, $ai->calls);
        $this->assertFalse($r['success']);

        // Arabic words inside a French translation: rejected, nothing saved, no charge
        $leaky = new FakeContentAi(fn () => json_encode(['title' => 'Plongée', 'meta_description' => 'm', 'content' => 'Voyage avec كلمة عربية', 'faqs' => []]));
        $charged = 0;
        $r2 = (new ArticleTranslationService(null, $leaky))->translate($src, $this->owner, ['fr'], null, function () use (&$charged) { $charged++; });
        $this->assertSame('language_mixed', $r2['results']['fr']['error']);
        $this->assertSame(0, $charged);
        $this->assertSame([], (new ArticleTranslationService())->variants($src, $this->owner));

        // English "translation" returned untouched for an Arabic target is refused
        $enSrc = $this->article('completed', 'en');
        $untouched = new FakeContentAi(fn () => json_encode(['title' => 'Same', 'meta_description' => 'm', 'content' => 'Still English', 'faqs' => []]));
        $r3 = (new ArticleTranslationService(null, $untouched))->translate($enSrc, $this->owner, ['ar']);
        $this->assertSame('not_translated', $r3['results']['ar']['error']);
    }

    public function testHreflangIsReciprocalAndOnlyForPublishedVariants(): void
    {
        $src = $this->article('published', 'en');
        $r = (new ArticleTranslationService(null, $this->frAi()))->translate($src, $this->owner, ['fr', 'de']);
        $fr = $r['results']['fr']['article_id'];
        $de = $r['results']['de']['article_id'];
        $svc = new ArticleTranslationService();
        $published = [$src => 'https://b.test/en', $fr => 'https://b.test/fr'];
        $url = fn (int $id) => $published[$id] ?? null;

        // de is still a draft: only en+fr appear, identically from both pages
        $fromEn = $svc->hreflangFor($src, $url);
        $fromFr = $svc->hreflangFor($fr, $url);
        $this->assertSame(['en' => 'https://b.test/en', 'fr' => 'https://b.test/fr'], $fromEn['alternates']);
        $this->assertSame($fromEn, $fromFr);
        $this->assertSame('https://b.test/en', $fromEn['x_default']);
        $tags = ArticleTranslationService::hreflangTags($fromEn);
        $this->assertStringContainsString('hreflang="en" href="https://b.test/en"', $tags);
        $this->assertStringContainsString('hreflang="fr" href="https://b.test/fr"', $tags);
        $this->assertStringContainsString('hreflang="x-default"', $tags);
        $this->assertStringNotContainsString('hreflang="de"', $tags);

        // alone (no other variant live) -> no hreflang at all
        $this->assertSame([], $svc->hreflangFor($src, fn (int $id) => $id === $src ? 'https://b.test/en' : null)['alternates']);
        // an article without translations has none
        $lone = $this->article('published', 'en');
        $this->assertSame([], $svc->hreflangFor($lone, fn () => 'https://b.test/x')['alternates']);
        $this->assertNotEmpty($de);
    }

    // ---------------- decay ----------------

    public function testDecayAssessmentRules(): void
    {
        $this->assertNull(ContentRefreshAdvisor::assess(['recent' => 5.0, 'baseline' => 4.0, 'has_measure' => true]));
        $rank = ContentRefreshAdvisor::assess(['recent' => 14.0, 'baseline' => 6.0, 'has_measure' => true]);
        $this->assertSame('rank', $rank['reason']);
        $this->assertSame(8.0, $rank['detail']['drop']);
        $this->assertSame('clicks', ContentRefreshAdvisor::assess(['click_loss' => 0.5, 'has_measure' => true])['reason']);
        $this->assertNull(ContentRefreshAdvisor::assess(['click_loss' => 0.1, 'has_measure' => true]));
        $this->assertSame('age', ContentRefreshAdvisor::assess(['age_days' => 400, 'has_measure' => false])['reason']);
        $this->assertNull(ContentRefreshAdvisor::assess(['age_days' => 400, 'has_measure' => true]), 'measured and stable is not decay');
        $this->assertNull(ContentRefreshAdvisor::assess(['age_days' => 30, 'has_measure' => false]));
        $this->assertEqualsWithDelta(101.0, ContentRefreshAdvisor::avgPosition([null]), 0.001);
        $this->assertNull(ContentRefreshAdvisor::avgPosition([]));
    }

    public function testDecayListFromRankHistoryAndEmptyStates(): void
    {
        $db = Database::getInstance();
        $advisor = new ContentRefreshAdvisor($db);
        $empty = $advisor->forWebsite($this->owner, self::SITE, false);
        $this->assertSame(['items' => [], 'has_data' => false, 'total_published' => 0], $empty);

        $id = $this->article('published', 'en', null, ['topic' => 'hurghada diving trips', 'published_at' => date('Y-m-d H:i:s', strtotime('-30 days'))]);
        $db->query('DELETE FROM seo_rank_tracking_history WHERE website_id = ' . self::SITE);
        foreach ([[-40, 5], [-30, 6], [-3, 18], [-1, 20]] as [$days, $pos]) {
            $db->query('INSERT INTO seo_rank_tracking_history (website_id, user_id, keyword, position, source, checked_at) VALUES (?, ?, ?, ?, ?, ?)',
                [self::SITE, $this->owner, 'Hurghada Diving Trips', $pos, 'manual', date('Y-m-d H:i:s', strtotime("$days days"))]);
        }
        try {
            $r = $advisor->forWebsite($this->owner, self::SITE, false);
            $this->assertTrue($r['has_data']);
            $this->assertCount(1, $r['items']);
            $this->assertSame($id, $r['items'][0]['article_id']);
            $this->assertSame('rank', $r['items'][0]['reason']);
            $this->assertStringContainsString('fell', $r['items'][0]['suggestion']);
            // other owner sees nothing
            $this->assertSame([], $advisor->forWebsite($this->other, self::SITE, false)['items']);
        } finally {
            $db->query('DELETE FROM seo_rank_tracking_history WHERE website_id = ' . self::SITE);
        }
    }

    // ---------------- newsletter signup ----------------

    private function blog(): string
    {
        $handle = 'zz-cplus-' . substr(md5((string) $this->owner), 0, 6);
        Database::getInstance()->query('INSERT INTO hosted_blogs (website_id, user_id, handle) VALUES (?, ?, ?)', [self::SITE, $this->owner, $handle]);
        return $handle;
    }

    public function testSignupIsDoubleOptInIntoOwnersListAndConfirms(): void
    {
        $handle = $this->blog();
        $r = (new BlogSignupService())->subscribe($handle, 'Visitor@Example.com', 'Visitor', '203.0.113.5', 'UA');
        $this->assertTrue($r['success']);
        $this->assertTrue($r['pending_optin']);
        $sub = Database::getInstance()->query('SELECT * FROM email_subscribers WHERE user_id = ? AND email = ?', [$this->owner, 'visitor@example.com'])[0];
        $this->assertSame('pending_optin', $sub['status']);
        $this->assertSame('blog_form', $sub['source']);
        $this->assertNotEmpty($sub['optin_token']);
        $list = Database::getInstance()->query('SELECT id FROM email_lists WHERE user_id = ? AND name = ?', [$this->owner, BlogSignupService::LIST_NAME])[0];
        $this->assertNotEmpty(Database::getInstance()->query('SELECT 1 FROM email_list_subscriber WHERE list_id = ? AND subscriber_id = ?', [$list['id'], $sub['id']]));

        // not mailable until confirmed
        $c = (new EmailListService())->confirmOptin((string) $sub['optin_token'], '203.0.113.5');
        $this->assertTrue($c['success']);
        $after = Database::getInstance()->query('SELECT status, optin_token FROM email_subscribers WHERE id = ?', [$sub['id']])[0];
        $this->assertSame('subscribed', $after['status']);
        $this->assertNull($after['optin_token']);
        // a second click on the same link does nothing
        $this->assertFalse((new EmailListService())->confirmOptin((string) $sub['optin_token'])['success']);
        // only one list was created for repeat signups
        (new BlogSignupService())->subscribe($handle, 'second@example.com');
        $this->assertCount(1, Database::getInstance()->query('SELECT id FROM email_lists WHERE user_id = ? AND name = ?', [$this->owner, BlogSignupService::LIST_NAME]));
    }

    public function testSignupRejectsBadEmailUnknownBlogAndNeverTouchesOtherOwners(): void
    {
        $handle = $this->blog();
        $svc = new BlogSignupService();
        $this->assertSame('invalid_email', $svc->subscribe($handle, 'not-an-email')['error']);
        $this->assertSame('invalid_blog', $svc->subscribe('no-such-blog', 'a@example.com')['error']);
        $this->assertSame('invalid_blog', $svc->subscribe("bad handle'; DROP", 'a@example.com')['error']);
        $this->assertSame([], Database::getInstance()->query('SELECT id FROM email_subscribers WHERE user_id = ?', [$this->other]));
    }

    public function testPublicEndpointHoneypotAndValidation(): void
    {
        $handle = $this->blog();
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(2, 250);

        $_POST = ['blog' => $handle, 'email' => 'bot@example.com', 'company_website' => 'http://spam.test'];
        $_GET = [];
        $res = (new ContentPlusController())->publicSubscribe();
        $this->assertTrue($res['success'], 'bots get a fake success');
        $this->assertSame([], Database::getInstance()->query('SELECT id FROM email_subscribers WHERE email = ?', ['bot@example.com']), 'but nothing is stored');

        $real = 'real' . uniqid() . '@example.com'; // the per-address limit persists across runs
        $_POST = ['blog' => $handle, 'email' => $real, 'lang' => 'en', 'company_website' => ''];
        $ok = (new ContentPlusController())->publicSubscribe();
        $this->assertTrue($ok['success']);
        $this->assertSame('pending_optin', Database::getInstance()->query('SELECT status FROM email_subscribers WHERE email = ?', [$real])[0]['status']);

        $_POST = ['blog' => $handle, 'email' => 'nope', 'lang' => 'en'];
        $bad = (new ContentPlusController())->publicSubscribe();
        $this->assertFalse($bad['success']);
        $this->assertSame(422, $bad['code']);
    }

    public function testPublicEndpointRateLimitsPerEmail(): void
    {
        $handle = $this->blog();
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $email = 'flood' . uniqid() . '@example.com';
        $codes = [];
        for ($i = 0; $i < 5; $i++) {
            $_SERVER['REMOTE_ADDR'] = '192.0.2.' . random_int(2, 250); // different IPs so only the per-address limit can trip
            $_POST = ['blog' => $handle, 'email' => $email, 'lang' => 'en'];
            $res = (new ContentPlusController())->publicSubscribe();
            $codes[] = $res['success'] ? 200 : $res['code'];
        }
        $this->assertSame([200, 200, 200, 429, 429], $codes);
    }

    public function testSignupBoxHasHoneypotNoScriptAndEscapes(): void
    {
        $html = BlogSignupService::boxHtml('my-blog', 'ar', 'https://x.test/webhooks/blog-subscribe');
        $this->assertStringContainsString('name="company_website"', $html);
        $this->assertStringContainsString('action="https://x.test/webhooks/blog-subscribe"', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('dir="rtl"', $html);
        $evil = BlogSignupService::boxHtml('"><script>x</script>', 'en', 'https://x.test/a"b');
        $this->assertStringNotContainsString('<script>x', $evil);
    }

    public function testRoutesAndClassmapAreWired(): void
    {
        $routes = file_get_contents(dirname(__DIR__, 2) . '/app/routes/api.php');
        $this->assertStringContainsString("'/webhooks/blog-subscribe', 'ContentPlusController', 'publicSubscribe', []", $routes);
        $this->assertStringContainsString("/api/content-plus/article/{id}/approve', 'ContentPlusController', 'approve', ['AuthMiddleware']", $routes);
        $this->assertMatchesRegularExpression('~\\^/webhooks\\?~', file_get_contents(dirname(__DIR__, 2) . '/app/Security/RequestOriginGuard.php') ?: '', 'webhook paths stay exempt from the origin guard');
        foreach (['ContentPlusController', 'ArticleWorkflowService', 'ArticleRepurposeService', 'ArticleTranslationService', 'ContentRefreshAdvisor', 'BlogSignupService', 'ScheduledArticlePublisher'] as $cls) {
            $this->assertTrue(class_exists($cls), $cls);
        }
    }
}
