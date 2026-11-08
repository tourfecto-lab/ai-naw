<?php
use PHPUnit\Framework\TestCase;

/** Actual application transitions and connector inventory; no provider or public HTTP calls. */
final class SeoPublicationLifecycleTest extends TestCase
{
    private const UID = 999968;
    private Database $db;
    private PDO $pdo;
    private int $site;
    private int $run;
    private int $task;

    protected function setUp(): void
    {
        $this->db = Database::getInstance(); $this->pdo = $this->db->getConnection();
        $this->assertSame(TOURFECTO_TEST_DB, $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->clean();
        $this->pdo->exec("INSERT INTO users(id,email,password,company_name,created_at) VALUES (".self::UID.",'seo-publication@tourfecto.test','x','Trip owner',NOW())");
        $this->pdo->exec("INSERT INTO websites(user_id,main_url,company_name) VALUES (".self::UID.",'https://lifecycle.example','Trip owner')");
        $this->site = (int) $this->pdo->lastInsertId();
        $facts = ['business_name'=>'Trip owner','business_facts'=>'We offer Nile excursions.','source_site_url'=>'https://lifecycle.example'];
        $brief = $facts + ['shared_profile'=>['version'=>1,'facts'=>$facts],'language'=>'en'];
        $this->sql("INSERT INTO business_hub_profiles(website_id,user_id,version,facts_json,confirmed_at,created_at,updated_at) VALUES (?,?,1,?,NOW(),NOW(),NOW())",[$this->site,self::UID,json_encode($facts)]);
        $this->sql("INSERT INTO seo_expert_sites(website_id,user_id,brief_json,policy_json,status,budget_month,created_at,updated_at) VALUES (?,?,?,'{}','paused',?,NOW(),NOW())",[$this->site,self::UID,json_encode($brief),gmdate('Y-m')]);
        $this->sql("INSERT INTO seo_expert_runs(website_id,user_id,request_key,status,version,snapshot_json,created_at,updated_at) VALUES (?,?,'publication-lifecycle','completed',1,?,NOW(),NOW())",[$this->site,self::UID,json_encode(['brief'=>$brief,'pages'=>[]])]);
        $this->run = (int) $this->pdo->lastInsertId();
        $this->sql("INSERT INTO seo_expert_tasks(run_id,website_id,user_id,kind,category,page_url,page_path,title,instructions,field_name,expected_value,status,is_active,published_url,created_at,updated_at) VALUES (?,?,?,'content','aeo','https://lifecycle.example/','/','Nile guide','Reviewed travel information','content',?,'verified',1,'https://lifecycle.example/guides/nile',NOW(),NOW())",[$this->run,$this->site,self::UID,str_repeat('Practical information about this excursion. ',8)]);
        $this->task = (int) $this->pdo->lastInsertId();
    }
    protected function tearDown(): void { if (isset($this->pdo)) $this->clean(); }
    private function sql(string $query,array $args=[]): PDOStatement { $s=$this->pdo->prepare($query);$s->execute($args);return $s; }
    private function clean(): void
    {
        $this->pdo->exec("DELETE FROM jobs WHERE job_class='SeoExpertExecuteJob' AND JSON_VALID(payload) AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.run_id')) IN (SELECT CAST(id AS CHAR) FROM seo_expert_runs WHERE user_id=".self::UID.")");
        foreach(['seo_content_quality','seo_expert_runs','seo_expert_sites','business_hub_profiles','websites','users'] as $table){
            $column=$table==='users'?'id':'user_id';$this->pdo->exec("DELETE FROM $table WHERE $column=".self::UID);
        }
    }
    private function row(): array { return $this->sql('SELECT * FROM seo_expert_tasks WHERE id=?',[$this->task])->fetch(PDO::FETCH_ASSOC); }
    private function change(string $operation): array
    {
        // Simulate completion of any verification job; no background workers execute in this test.
        $this->sql("UPDATE seo_expert_runs SET status='completed' WHERE id=?",[$this->run]);
        $version=(int)$this->sql('SELECT version FROM seo_expert_runs WHERE id=?',[$this->run])->fetchColumn();
        return (new SeoExpertService($this->db))->editTask(self::UID,$this->task,['publication_visibility'=>$operation,'reviewed'=>true,'version'=>$version]);
    }
    public function testWithdrawalRemovesInventoryAndRestorationRetainsTheSameTextAndUrl(): void
    {
        $before=$this->row();$this->change('withdraw');$after=$this->row();
        $this->assertSame('reverted',$after['status']);$this->assertSame(0,(int)$after['is_active']);
        $this->assertSame($before['expected_value'],$after['expected_value']);
        $rules=EdgeRules::rulesFor($this->db,$this->site,'lifecycle.example');
        $this->assertSame([],$rules['articles']);$this->assertContains('nile',$rules['withdrawn_articles']);
        $this->change('restore');$restored=$this->row();
        $this->assertSame(1,(int)$restored['is_active']);$this->assertSame($before['published_url'],$restored['published_url']);
        $this->assertTrue(SeoEditorialReview::approved($restored));
        $rules=EdgeRules::rulesFor($this->db,$this->site,'lifecycle.example');
        $this->assertArrayHasKey('nile',$rules['articles']);$this->assertNotContains('nile',$rules['withdrawn_articles']??[]);
    }
    public function testAnotherCustomerCannotWithdrawTheArticle(): void
    {
        try {(new SeoExpertService($this->db))->editTask(self::UID+1,$this->task,['publication_visibility'=>'withdraw','reviewed'=>true,'version'=>1]);$this->fail('Foreign article changed');}
        catch(InvalidArgumentException $e){$this->assertSame(1,(int)$this->row()['is_active']);}
    }
    public function testAutopilotLeavesNewArticlesForExplicitReview(): void
    {
        $this->sql("UPDATE seo_expert_runs SET status='draft' WHERE id=?",[$this->run]);
        $this->sql("UPDATE seo_expert_tasks SET status='pending',is_active=0,published_url=NULL WHERE id=?",[$this->task]);
        $method=new ReflectionMethod(SeoExpertService::class,'autopilotApprove');
        $this->assertSame(0,$method->invoke(new SeoExpertService($this->db),self::UID,$this->site,$this->run));
        $this->assertSame('pending',$this->row()['status']);
    }
    public function testQueuedUnreviewedArticleCannotReachAPublisher(): void
    {
        $this->sql("UPDATE seo_expert_tasks SET status='approved',is_active=0,published_url=NULL WHERE id=?",[$this->task]);
        $method=new ReflectionMethod(SeoExpertService::class,'publishContent');
        $method->invoke(new SeoExpertService($this->db),$this->row(),['user_id'=>self::UID,'website_id'=>$this->site]);
        $this->assertSame('needs_client',$this->row()['status']);$this->assertNull($this->row()['published_url']);
    }
}
