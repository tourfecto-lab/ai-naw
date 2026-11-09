<?php

/**
 * CRM extras: استيراد CSV آمن، مهام النهاردة، عروض أسعار بتوقيع، تايم لاين موحّد + عزل الحسابات + CSRF.
 */

use PHPUnit\Framework\TestCase;

final class CrmExtrasTest extends TestCase
{
    private const OWNER = 998710;
    private const OTHER = 998711;

    private PDO $pdo;
    private array $savedSession = [];
    private array $savedPost = [];
    private array $savedServer = [];

    protected function setUp(): void
    {
        $this->savedSession = $_SESSION ?? [];
        $this->savedPost = $_POST;
        $this->savedServer = $_SERVER;
        try {
            $this->pdo = Database::getInstance()->getConnection();
            foreach (['crm_quotes', 'crm_tasks', 'crm_contacts', 'crm_notes', 'users'] as $t) {
                if (!$this->pdo->query("SHOW TABLES LIKE '{$t}'")->fetchAll()) {
                    $this->markTestSkipped("جدول {$t} غير متاح");
                }
            }
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة');
        }
        $this->cleanup();
        foreach ([self::OWNER, self::OTHER] as $id) {
            $this->pdo->exec("INSERT INTO users (id, email, password, company_name, created_at)
                              VALUES ({$id}, 'crm-extras-{$id}@tourfecto.test', 'x', 'Extras Co {$id}', NOW())
                              ON DUPLICATE KEY UPDATE email = email");
        }
        CrmQuoteService::$mailHook = null;
    }

    protected function tearDown(): void
    {
        CrmQuoteService::$mailHook = null;
        $_SESSION = $this->savedSession;
        $_POST = $this->savedPost;
        $_SERVER = $this->savedServer;
        if (isset($this->pdo)) {
            $this->cleanup();
        }
    }

    private function cleanup(): void
    {
        $ids = self::OWNER . ',' . self::OTHER;
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach (['crm_quotes', 'crm_tasks', 'crm_notes', 'crm_contacts', 'notifications'] as $t) {
            $this->pdo->exec("DELETE FROM {$t} WHERE user_id IN ({$ids})");
        }
        $this->pdo->exec("DELETE FROM users WHERE id IN ({$ids})");
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    private function contact(int $owner, string $name = 'Ahmed', ?string $email = null, ?string $phone = null): int
    {
        $this->pdo->prepare('INSERT INTO crm_contacts (user_id, name, email, phone) VALUES (?,?,?,?)')->execute([$owner, $name, $email, $phone]);
        return (int) $this->pdo->lastInsertId();
    }

    private function task(int $owner, string $title, ?string $due, string $status = 'open', string $prio = 'medium', ?int $contactId = null): int
    {
        // الـschema بيختلف (open/done أو pending/completed): نترجم للقيم اللي العمود بيقبلها
        $type = (string) $this->pdo->query("SHOW COLUMNS FROM crm_tasks LIKE 'status'")->fetch(PDO::FETCH_ASSOC)['Type'];
        if (stripos($type, "'open'") === false) {
            $status = ['open' => 'pending', 'done' => 'completed'][$status] ?? $status;
        }
        $this->pdo->prepare("INSERT INTO crm_tasks (user_id, related_type, related_id, title, due_date, priority, status) VALUES (?,?,?,?,?,?,?)")
            ->execute([$owner, $contactId ? 'contact' : null, $contactId, $title, $due, $prio, $status]);
        return (int) $this->pdo->lastInsertId();
    }

    // ------------------------------------------------------------ CSV

    public function testNeutralizeBlocksFormulasButKeepsPhones(): void
    {
        foreach (['=cmd|\' /C calc\'!A0', '@SUM(1+1)', '+HYPERLINK("http://x")', '-2+3', "\t=1+1"] as $evil) {
            $out = CrmCsvImportService::neutralize($evil);
            $this->assertStringStartsWith("'", $out, $evil);
        }
        $this->assertSame('+201001234567', CrmCsvImportService::neutralize('+201001234567'));
        $this->assertSame('Sara', CrmCsvImportService::neutralize('  Sara '));
    }

    public function testNormalizePhoneAndEmail(): void
    {
        $this->assertSame('+201001234567', CrmCsvImportService::normalizePhone('+20 100 123-4567'));
        $this->assertSame('+201001234567', CrmCsvImportService::normalizePhone('00201001234567'));
        $this->assertSame('01001234567', CrmCsvImportService::normalizePhone('٠١٠٠١٢٣٤٥٦٧'));
        $this->assertNull(CrmCsvImportService::normalizePhone('12'));
        $this->assertNull(CrmCsvImportService::normalizePhone('abc'));
        $this->assertSame('a@b.com', CrmCsvImportService::normalizeEmail('  A@B.com '));
        $this->assertNull(CrmCsvImportService::normalizeEmail('nope'));
    }

    public function testParseHandlesBomArabicHeadersAndSemicolon(): void
    {
        $csv = "\xEF\xBB\xBFالاسم;البريد الإلكتروني;رقم الموبايل\nمحمد;m@x.com;0100\n";
        $p = (new CrmCsvImportService())->parse($csv);
        $this->assertSame('الاسم', $p['headers'][0]);
        $this->assertSame(['name' => 0, 'email' => 1, 'phone' => 2], $p['suggested_mapping']);
        $this->assertSame(';', $p['delimiter']);
    }

    public function testParseEnforcesSizeAndRowLimitsAndEmpty(): void
    {
        $svc = new CrmCsvImportService();
        foreach ([str_repeat('a', CrmCsvImportService::MAX_BYTES + 1), '', "name\n", "name\n" . str_repeat("x\n", CrmCsvImportService::MAX_ROWS + 2)] as $bad) {
            try {
                $svc->parse($bad);
                $this->fail('كان لازم يترفض');
            } catch (InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }
    }

    public function testAnalyzeFlagsErrorsAndDuplicatesAndNeutralizesMaliciousCells(): void
    {
        $this->contact(self::OWNER, 'Existing', 'old@x.com', '+201001112222');
        $this->contact(self::OTHER, 'OtherTenant', 'other@x.com', '+201009998888');
        $csv = "name,email,phone\n"
            . "Good One,good@x.com,+20 100 555 0001\n"
            . "Dup Email,OLD@X.com,\n"                         // مكرر مع موجود (إيميل بحروف كبيرة)
            . "Dup Phone,,00201001112222\n"                     // مكرر مع موجود (تليفون بصيغة 00)
            . "In File,good@x.com,\n"                           // مكرر داخل الملف
            . "Bad Mail,not-an-email,\n"                        // خطأ
            . ",x@x.com,\n"                                     // اسم ناقص
            . "No Contact,,\n"                                  // لا إيميل ولا تليفون
            . "Other Tenant OK,other@x.com,\n"                  // مش مكرر: الحساب التاني
            . "=cmd|' /C calc'!A0,evil@x.com,\n";               // معادلة خبيثة
        $svc = new CrmCsvImportService();
        $a = $svc->analyze(self::OWNER, $svc->parse($csv), ['name' => 0, 'email' => 1, 'phone' => 2]);

        $this->assertSame(9, $a['total']);
        $byRow = array_column($a['rows'], null, 'row_number');
        $this->assertTrue($byRow[2]['valid'] && $byRow[2]['duplicate'] === null);
        $this->assertSame('existing', $byRow[3]['duplicate']['type']);
        $this->assertSame('existing', $byRow[4]['duplicate']['type']);
        $this->assertSame('in_file', $byRow[5]['duplicate']['type']);
        $this->assertFalse($byRow[6]['valid']);
        $this->assertFalse($byRow[7]['valid']);
        $this->assertFalse($byRow[8]['valid']);
        $this->assertNull($byRow[9]['duplicate'], 'حساب تاني مش بيعتبر تكرار');
        $this->assertStringStartsWith("'=", $byRow[10]['data']['name']);

        $report = $svc->errorReportCsv($a);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $report);
        $this->assertStringContainsString('بريد إلكتروني غير صالح', $report);
    }

    public function testCommitImportsOnlyValidNonDuplicateRowsAndStoresNeutralizedNames(): void
    {
        $this->contact(self::OWNER, 'Existing', 'old@x.com');
        $csv = "الاسم,الايميل,الموبايل\nNew,new@x.com,01011112222\nOld,old@x.com,\n=EVIL(),evil@x.com,\nbad,zzz,\n";
        $svc = new CrmCsvImportService();
        $parsed = $svc->parse($csv);
        $a = $svc->analyze(self::OWNER, $parsed, $parsed['suggested_mapping']);
        $r = $svc->commit(self::OWNER, $a, true);

        $this->assertSame(2, $r['imported']);
        $this->assertSame(1, $r['skipped_duplicates']);
        $this->assertCount(1, $r['errors']);
        $names = $this->pdo->query('SELECT name FROM crm_contacts WHERE user_id = ' . self::OWNER . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains("'=EVIL()", $names);
        foreach ($names as $n) {
            $this->assertNotSame('=', substr($n, 0, 1));
        }
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM crm_contacts WHERE user_id = ' . self::OTHER)->fetchColumn());
    }

    public function testImportEndpointRequiresCsrfAndAuth(): void
    {
        $_SESSION['user'] = ['id' => self::OWNER, 'email' => 'x@y.z'];
        $_SESSION['csrf_token'] = 'known-token';
        $_POST = ['csv_content' => "name,email\nA,a@x.com\n", 'mapping' => ['name' => 0, 'email' => 1]];
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
        $res = (new CrmExtrasController())->importCommit();
        $this->assertFalse($res['success']);
        $this->assertSame(419, $res['code']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM crm_contacts WHERE user_id = ' . self::OWNER)->fetchColumn());

        unset($_SESSION['user']);
        $res = (new CrmExtrasController())->importCommit();
        $this->assertSame(401, $res['code']);
    }

    // ------------------------------------------------------------ مهام النهاردة

    public function testTodayListsOverdueAndTodaySortedExcludingFutureDoneAndOtherTenants(): void
    {
        $cid = $this->contact(self::OWNER, 'Client A');
        $now = new DateTimeImmutable('2026-11-10 12:00:00');
        $old = $this->task(self::OWNER, 'old', '2026-11-08 10:00:00');
        $older = $this->task(self::OWNER, 'older', '2026-11-05 10:00:00', 'open', 'low');
        $todayLow = $this->task(self::OWNER, 'today low', '2026-11-10 09:00:00', 'open', 'low', $cid);
        $todayHigh = $this->task(self::OWNER, 'today high', '2026-11-10 18:00:00', 'in_progress', 'high');
        $this->task(self::OWNER, 'tomorrow', '2026-11-11 08:00:00');
        $this->task(self::OWNER, 'done', '2026-11-10 08:00:00', 'done');
        $this->task(self::OWNER, 'no date', null);
        $this->task(self::OTHER, 'other', '2026-11-10 08:00:00');

        $r = (new CrmTodayTasksService())->listForToday(self::OWNER, null, $now);
        $this->assertSame([$older, $old], array_column($r['overdue'], 'id'));
        $this->assertSame([$todayHigh, $todayLow], array_column($r['today'], 'id'));
        $this->assertSame(['overdue' => 2, 'today' => 2], $r['counts']);
        $this->assertSame('Client A', $r['today'][1]['contact_name']);
    }

    public function testCompleteAndSnoozeRespectOwnership(): void
    {
        $svc = new CrmTodayTasksService();
        $id = $this->task(self::OWNER, 't', '2026-11-01 10:00:00');
        foreach (['complete' => [], 'snooze' => ['tomorrow']] as $m => $args) {
            try {
                $svc->$m(self::OTHER, $id, ...$args);
                $this->fail('لازم يترفض لحساب تاني');
            } catch (Exception $e) {
                $this->assertSame(404, $e->getCode());
            }
        }
        $now = new DateTimeImmutable('2026-11-10 12:00:00');
        $svc->snooze(self::OWNER, $id, 'tomorrow', $now);
        $due = $this->pdo->query("SELECT due_date FROM crm_tasks WHERE id = {$id}")->fetchColumn();
        $this->assertSame('2026-11-11 09:00:00', $due);

        try {
            $svc->snooze(self::OWNER, $id, '2020-01-01 10:00', $now);
            $this->fail('تاريخ في الماضي');
        } catch (Exception $e) {
            $this->assertSame(422, $e->getCode());
        }
        $svc->complete(self::OWNER, $id);
        $row = $this->pdo->query("SELECT status, completed_at FROM crm_tasks WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(CrmTodayTasksService::doneValue(), $row['status']);
        $this->assertNotNull($row['completed_at']);
        try {
            $svc->snooze(self::OWNER, $id, '1h', $now);
            $this->fail('مهمة مقفولة');
        } catch (Exception $e) {
            $this->assertSame(422, $e->getCode());
        }
    }

    // ------------------------------------------------------------ عروض الأسعار

    private function newQuote(int $cid, array $over = []): array
    {
        return (new CrmQuoteService())->create(self::OWNER, self::OWNER, $cid, $over + [
            'title' => 'رحلة <b>الأقصر</b>',
            'items' => [['description' => 'تذكرة', 'qty' => 2, 'unit_price' => 100], ['description' => 'فندق', 'qty' => 1, 'unit_price' => 50.5], ['description' => '', 'qty' => 1, 'unit_price' => 5]],
            'discount' => 20.5, 'currency' => 'usd',
        ]);
    }

    public function testQuoteTotalsTokenAndOwnership(): void
    {
        $cid = $this->contact(self::OWNER);
        $q = $this->newQuote($cid);
        $this->assertSame('250.50', $q['subtotal']);
        $this->assertSame('230.00', $q['total']);
        $this->assertSame('USD', $q['currency']);
        $this->assertCount(2, $q['items']);
        $this->assertTrue(CrmQuoteService::tokenLooksValid($q['token']));
        $this->assertFalse(CrmQuoteService::tokenLooksValid(substr($q['token'], 0, 40) . str_repeat('0', 16)));
        $this->assertFalse(CrmQuoteService::tokenLooksValid('abc'));

        $other = $this->contact(self::OTHER, 'Foreign');
        try {
            $this->newQuote($other);
            $this->fail('عميل حساب تاني');
        } catch (Exception $e) {
            $this->assertSame(404, $e->getCode());
        }
        try {
            (new CrmQuoteService())->findOwned(self::OTHER, (int) $q['id']);
            $this->fail('عرض حساب تاني');
        } catch (Exception $e) {
            $this->assertSame(404, $e->getCode());
        }
        $this->assertCount(0, (new CrmQuoteService())->listForUser(self::OTHER));
    }

    public function testCustomerAcceptRecordsEvidenceEmailsOwnerOnceAndShowsInTimeline(): void
    {
        $mails = [];
        CrmQuoteService::$mailHook = function ($to, $subject, $html) use (&$mails) {
            $mails[] = [$to, $subject];
            return ['success' => true];
        };
        $cid = $this->contact(self::OWNER, 'Client');
        $q = $this->newQuote($cid);
        $svc = new CrmQuoteService();

        $this->assertFalse($svc->respond('x', 'accept', 'A', '1.1.1.1', 'UA')['ok']);
        $this->assertFalse($svc->respond($q['token'], 'accept', '   ', '1.1.1.1', 'UA')['ok'], 'لازم اسم');

        $r = $svc->respond($q['token'], 'accept', '  Mona   Ali ', '203.0.113.9', 'TestAgent/1', 'تمام');
        $this->assertTrue($r['ok']);
        $row = $this->pdo->query("SELECT * FROM crm_quotes WHERE id = {$q['id']}")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('accepted', $row['status']);
        $this->assertSame('Mona Ali', $row['response_name']);
        $this->assertSame('203.0.113.9', $row['response_ip']);
        $this->assertSame('TestAgent/1', $row['response_user_agent']);
        $this->assertNotNull($row['responded_at']);
        $this->assertCount(1, $mails);
        $this->assertSame('crm-extras-' . self::OWNER . '@tourfecto.test', $mails[0][0]);

        $again = $svc->respond($q['token'], 'decline', 'Someone', '9.9.9.9', 'UA2');
        $this->assertFalse($again['ok']);
        $this->assertCount(1, $mails, 'الرد التاني مايبعتش إيميل');
        $this->assertSame('accepted', $this->pdo->query("SELECT status FROM crm_quotes WHERE id = {$q['id']}")->fetchColumn());

        $tl = (new CrmTimelineService())->forContact(self::OWNER, $cid);
        $titles = array_column($tl, 'title');
        $this->assertContains('العميل وافق على عرض السعر', $titles);
        $this->assertContains('عرض سعر اتبعت', $titles);
    }

    public function testExpiredAndInvalidDecisionAreRejected(): void
    {
        $cid = $this->contact(self::OWNER);
        $q = $this->newQuote($cid, ['valid_until' => '2020-01-01']);
        $svc = new CrmQuoteService();
        $this->assertSame('expired', $svc->publicView($q['token'])['status']);
        $this->assertFalse($svc->respond($q['token'], 'accept', 'A', '1.1.1.1', 'UA')['ok']);
        $q2 = $this->newQuote($cid);
        $this->assertFalse($svc->respond($q2['token'], 'hack', 'A', '1.1.1.1', 'UA')['ok']);
    }

    public function testPublicPageEscapesContentAndEmailToCustomer(): void
    {
        $sent = [];
        CrmQuoteService::$mailHook = function ($to, $s, $h) use (&$sent) {
            $sent[] = $to;
            return ['success' => true];
        };
        $cid = $this->contact(self::OWNER, 'Cl<script>', 'cust@x.com');
        $q = $this->newQuote($cid, ['notes' => '<img src=x onerror=alert(1)>']);
        $html = CrmQuoteService::renderPublicPage((new CrmQuoteService())->publicView($q['token']), null, 'tok');
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('noindex', $html);
        $this->assertTrue((new CrmQuoteService())->emailToCustomer(self::OWNER, (int) $q['id']));
        $this->assertSame(['cust@x.com'], $sent);
        try {
            (new CrmQuoteService())->emailToCustomer(self::OTHER, (int) $q['id']);
            $this->fail();
        } catch (Exception $e) {
            $this->assertSame(404, $e->getCode());
        }
    }

    // ------------------------------------------------------------ تايم لاين

    public function testTimelineMergesSourcesSortedAndIsolatesTenants(): void
    {
        $cid = $this->contact(self::OWNER, 'Client');
        $this->pdo->prepare("INSERT INTO crm_notes (user_id, related_type, related_id, body, created_at) VALUES (?, 'contact', ?, 'ملاحظة مهمة', '2026-11-01 10:00:00')")->execute([self::OWNER, $cid]);
        $this->pdo->prepare("INSERT INTO crm_notes (user_id, related_type, related_id, body, created_at) VALUES (?, 'contact', ?, 'سرية', '2026-11-01 10:00:00')")->execute([self::OTHER, $cid]);
        $tid = $this->task(self::OWNER, 'اتصل بيه', '2026-11-12 10:00:00', 'open', 'medium', $cid);
        $this->pdo->exec("UPDATE crm_tasks SET created_at = '2026-11-02 10:00:00' WHERE id = {$tid}");
        $this->newQuote($cid);

        $tl = (new CrmTimelineService())->forContact(self::OWNER, $cid);
        $types = array_column($tl, 'type');
        foreach (['note', 'task', 'quote'] as $t) {
            $this->assertContains($t, $types);
        }
        $details = implode('|', array_column($tl, 'detail'));
        $this->assertStringNotContainsString('سرية', $details, 'ملاحظات حساب تاني ما تظهرش');
        $sorted = array_column($tl, 'at');
        $copy = $sorted;
        rsort($copy);
        $this->assertSame($copy, $sorted);

        try {
            (new CrmTimelineService())->forContact(self::OTHER, $cid);
            $this->fail('عميل حساب تاني');
        } catch (Exception $e) {
            $this->assertSame(404, $e->getCode());
        }
    }
}
