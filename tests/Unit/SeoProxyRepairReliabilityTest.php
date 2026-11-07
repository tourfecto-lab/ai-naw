<?php

use PHPUnit\Framework\TestCase;

if (!defined('APP_DEBUG')) define('APP_DEBUG', false);

require_once __DIR__.'/../../app/Core/Database.php';
require_once __DIR__.'/../../app/Services/Seo/SeoProxyService.php';
require_once __DIR__.'/../../app/Services/AutoSeo/AutoSeoEmbedService.php';
require_once __DIR__.'/../../app/Services/SeoExpert/SeoPageEditorService.php';

/** Real SQL state transitions, using SQLite only to avoid any production or provider access. */
final class SeoRepairSqliteDatabase extends Database
{
    public PDO $testPdo;
    public function __construct()
    {
        $this->testPdo=new PDO('sqlite::memory:');$this->testPdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->testPdo->exec("CREATE TABLE websites(id INTEGER PRIMARY KEY,user_id INTEGER,main_url TEXT,total_fixes_applied INTEGER DEFAULT 0,total_rollbacks INTEGER DEFAULT 0,last_sync_at TEXT);
        CREATE TABLE auto_seo_applied_fixes(id INTEGER PRIMARY KEY AUTOINCREMENT,website_id INTEGER,user_id INTEGER,fix_id INTEGER,finding_id INTEGER,category TEXT,check_key TEXT,field_name TEXT,injected_code TEXT,is_active INTEGER);
        CREATE TABLE auto_seo_change_log(id INTEGER PRIMARY KEY AUTOINCREMENT,website_id INTEGER,user_id INTEGER,audit_id INTEGER,finding_id INTEGER,applied_fix_id INTEGER,field_name TEXT,old_value TEXT,new_value TEXT,`trigger` TEXT,mode TEXT,rolled_back_at TEXT);
        CREATE TABLE seo_expert_tasks(id INTEGER PRIMARY KEY,website_id INTEGER,kind TEXT,is_active INTEGER,page_path TEXT,field_name TEXT);
        INSERT INTO websites(id,user_id,main_url)VALUES(7,11,'https://client.example/');");
    }
    public function query(string $sql,array $params=[],int $fetchMode=PDO::FETCH_ASSOC)
    {
        if(str_contains($sql,'information_schema.tables'))return [['table_name'=>'seo_expert_tasks'],['table_name'=>'auto_seo_applied_fixes']];
        $sql=str_replace([' FOR UPDATE','NOW()'],['',"datetime('now')"],$sql);
        $stmt=$this->testPdo->prepare($sql);$stmt->execute($params);
        return str_starts_with(ltrim($sql),'SELECT')?$stmt->fetchAll($fetchMode):(str_starts_with(ltrim($sql),'INSERT')?(int)$this->testPdo->lastInsertId():$stmt->rowCount());
    }
    public function exec(string $sql,array $params=[]):bool{$this->query($sql,$params);return true;}
    public function transaction(callable $callback){$this->testPdo->beginTransaction();try{$out=$callback($this);$this->testPdo->commit();return $out;}catch(Throwable $e){$this->testPdo->rollBack();throw $e;}}
}

final class SeoProxyRewriteProbe extends SeoProxyService
{
    public int $rewrites=0;
    public function rewrite(int $websiteId,string $html,string $pageUrl,?string $userAgent=null):string{$this->rewrites++;return $html.'<!--rewritten-->';}
}

final class SeoProxyRepairReliabilityTest extends TestCase
{
    private function db():SeoRepairSqliteDatabase
    {
        if(!in_array('sqlite',PDO::getAvailableDrivers(),true))$this->markTestSkipped('SQLite is required for isolated repair-state tests.');
        return new SeoRepairSqliteDatabase();
    }
    private function proxy(string $type,int $status,string $body,?string $location=null,?array &$requested=null):SeoProxyRewriteProbe
    {
        return new SeoProxyRewriteProbe($this->db(),static function($url,$opts,$redirects)use($type,$status,$body,$location,&$requested){
            $requested=[$url,$redirects];$header=$opts[CURLOPT_HEADERFUNCTION];$header(null,"HTTP/1.1 $status Test\r\n");$header(null,"Content-Type: $type\r\n");
            if($location!==null)$header(null,"Location: $location\r\n");
            return ['response'=>$body,'code'=>$status,'error'=>''];
        });
    }
    public function testOriginErrorsAndBinaryAssetsKeepTheirStatusTypeAndBytes():void
    {
        foreach([['text/html',404,'<h1>Missing</h1>'],['text/html',503,'Maintenance'],['image/png',200,"\x89PNG\0\xff"],['text/css',200,'body{color:red}']] as $i=>[$type,$status,$body]){
            $svc=$this->proxy($type,$status,$body);$result=$svc->renderSite(['id'=>7,'main_url'=>'https://asset-'.$i.'.example','indexnow_key'=>null],'/asset-'.bin2hex(random_bytes(5)));
            $this->assertSame($status,$result['status']);$this->assertSame($type,$result['content_type']);$this->assertSame($body,$result['body']);$this->assertSame(0,$svc->rewrites);
        }
    }
    public function testSuccessfulHtmlIsRewrittenAndQueryReachesTheOrigin():void
    {
        $requested=null;$svc=$this->proxy('text/html; charset=UTF-8',200,'<html></html>',null,$requested);
        $result=$svc->renderSite(['id'=>7,'main_url'=>'https://query.example','indexnow_key'=>null],'/?p=123&lang=ar&nonce='.bin2hex(random_bytes(5)));
        $this->assertStringContainsString('/?p=123&lang=ar&nonce=',$requested[0]);$this->assertSame(0,$requested[1]);$this->assertSame(1,$svc->rewrites);$this->assertStringEndsWith('<!--rewritten-->',$result['body']);
    }
    public function testRedirectIsRelayedWithoutFetchingItsTarget():void
    {
        $requested=null;$svc=$this->proxy('text/html',301,'Moved','/new?lang=ar',$requested);
        $r=$svc->renderSite(['id'=>7,'main_url'=>'https://redirect.example','indexnow_key'=>null],'/old-'.bin2hex(random_bytes(5)));
        $this->assertSame(301,$r['status']);$this->assertSame('/new?lang=ar',$r['location']);$this->assertSame(0,$requested[1]);$this->assertSame(0,$svc->rewrites);
    }
    public function testIndexingDirectivesRetainTheirSeparateHttpHeaderScopes():void
    {
        $svc=new SeoProxyRewriteProbe($this->db(),static function($url,$options){
            $header=$options[CURLOPT_HEADERFUNCTION];$header(null,"HTTP/1.1 200 OK\r\n");$header(null,"Content-Type: text/html\r\n");
            $header(null,"X-Robots-Tag: bingbot: noindex\r\n");$header(null,"X-Robots-Tag: nofollow\r\n");
            return ['response'=>'<html></html>','code'=>200,'error'=>''];
        });
        $result=$svc->renderSite(['id'=>7,'main_url'=>'https://header.example','indexnow_key'=>null],'/'.bin2hex(random_bytes(6)));
        $this->assertSame(['bingbot: noindex','nofollow'],$result['origin_headers']['x-robots-tag']);
    }
    public function testActualSafeTransportBlocksPrivateOriginBeforeRequest():void
    {
        $old=getenv('SSRF_ALLOW_PRIVATE');putenv('SSRF_ALLOW_PRIVATE=false');
        try{$r=(new SeoProxyService($this->db()))->renderSite(['id'=>7,'main_url'=>'http://127.0.0.1','indexnow_key'=>null],'/blocked');$this->assertSame(502,$r['status']);}
        finally{$old===false?putenv('SSRF_ALLOW_PRIVATE'):putenv('SSRF_ALLOW_PRIVATE='.$old);}
    }
    public function testOnlyActualFixValuesAndSafeViewportAreExecutable():void
    {
        $findings=[['id'=>21,'check_key'=>'title_tag','status'=>'fail','severity'=>'high'],['id'=>22,'check_key'=>'viewport','status'=>'fail','severity'=>'medium'],['id'=>23,'check_key'=>'structured_data','status'=>'fail','severity'=>'high']];
        $fixes=[['id'=>31,'check_key'=>'title_tag','code_snippet'=>'<title>Example company</title>'],['id'=>32,'check_key'=>'viewport','code_snippet'=>'<meta name="viewport">'],['id'=>33,'check_key'=>'structured_data','code_snippet'=>'{"name":"Example"}']];
        $candidates=AutoSeoEmbedService::repairCandidates($fixes,$findings);$this->assertCount(1,$candidates);$this->assertSame('viewport',$candidates[0]['field_name']);$this->assertSame(32,$candidates[0]['fix_id']);
        $fixes[0]['suggested_value']='Confirmed company title';$candidates=AutoSeoEmbedService::repairCandidates($fixes,$findings);$this->assertCount(2,$candidates);$this->assertSame(21,$candidates[0]['finding_id']);$this->assertSame(31,$candidates[0]['fix_id']);$this->assertSame('seo_title',$candidates[0]['field_name']);
        $this->assertTrue((new AutoSeoEmbedService($this->db()))->shouldAutoApply($candidates[0],'balanced'));
        $this->assertTrue((new AutoSeoEmbedService($this->db()))->shouldAutoApply($candidates[0],'conservative'),'Actual high-severity fixes receive a usable impact score');
    }
    public function testRepeatedApplyAndHistoricalRollbackPreserveTheNewestRevision():void
    {
        $db=$this->db();$svc=new AutoSeoEmbedService($db);$fix=['field_name'=>'seo_title','suggested_value'=>'First title','category'=>'seo'];
        $first=$svc->applyFix(11,7,$fix,'manual_click','balanced');$this->assertTrue($first['success']);
        $again=$svc->applyFix(11,7,$fix,'manual_click','balanced');$this->assertTrue($again['replayed']);$this->assertSame($first['log_id'],$again['log_id']);
        $fix['suggested_value']='Second title';$second=$svc->applyFix(11,7,$fix,'manual_click','balanced');$this->assertTrue($second['success']);
        $this->assertFalse($svc->rollback(11,$first['log_id'])['success']);
        $active=$db->query('SELECT injected_code FROM auto_seo_applied_fixes WHERE is_active=1');$this->assertSame([['injected_code'=>'Second title']],$active);
        $this->assertTrue($svc->rollback(11,$second['log_id'])['success']);$this->assertSame([['injected_code'=>'First title']],$db->query('SELECT injected_code FROM auto_seo_applied_fixes WHERE is_active=1'));
        $this->assertTrue($svc->rollback(11,$first['log_id'])['success']);$this->assertSame([],$db->query('SELECT id FROM auto_seo_applied_fixes WHERE is_active=1'));
    }
    public function testRepairOwnershipIsEnforcedInsideTheTransaction():void
    {
        $db=$this->db();$result=(new AutoSeoEmbedService($db))->applyFix(99,7,['field_name'=>'viewport','suggested_value'=>'width=device-width'],'manual_click','balanced');
        $this->assertFalse($result['success']);$this->assertSame([],$db->query('SELECT id FROM auto_seo_applied_fixes'));
    }
    public function testEditorChecksTheSamePageAndSameFieldOnly():void
    {
        $db=$this->db();$db->query("INSERT INTO seo_expert_tasks VALUES(1,7,'metadata',1,'/page-a','title')");
        $svc=new SeoPageEditorService($db);$method=new ReflectionMethod($svc,'checkRules');$method->setAccessible(true);
        $input=['id'=>5,'changes'=>['seo_title'=>'A title']];
        $method->invoke($svc,7,'preview',$input,static fn()=>['url'=>'https://client.example/page-b'],'https://client.example/');
        $method->invoke($svc,7,'preview',['id'=>5,'changes'=>['seo_description'=>'A summary']],static fn()=>['url'=>'https://client.example/page-a'],'https://client.example/');
        $this->expectException(InvalidArgumentException::class);$method->invoke($svc,7,'preview',$input,static fn()=>['url'=>'https://client.example/page-a'],'https://client.example/');
    }
    public function testLegacyHomepageRulesDoNotBlockUnrelatedPages():void
    {
        $db=$this->db();$db->query("INSERT INTO auto_seo_applied_fixes(website_id,field_name,injected_code,is_active)VALUES(7,'seo_title','Home',1)");
        $svc=new SeoPageEditorService($db);$method=new ReflectionMethod($svc,'checkRules');$method->setAccessible(true);$input=['id'=>5,'changes'=>['seo_title'=>'New']];
        $method->invoke($svc,7,'preview',$input,static fn()=>['url'=>'https://client.example/about'],'https://client.example/');
        $this->expectException(InvalidArgumentException::class);$method->invoke($svc,7,'preview',$input,static fn()=>['url'=>'https://client.example/'],'https://client.example/');
    }
}
