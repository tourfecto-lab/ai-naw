<?php

use PHPUnit\Framework\TestCase;

final class SeoProfessionalLogicTest extends TestCase
{
    public function testGraphFindsCyclesRestrictedTargetsAndKeepsPartialAbsenceHonest(): void
    {
        $a = ['url' => 'https://x.example/a','ok' => true,'canonical' => 'https://x.example/b','title' => 'A'];
        $b = ['url' => 'https://x.example/b','ok' => true,'canonical' => 'https://x.example/a','robots' => 'noindex'];
        $g = SeoTechnicalGraph::analyze(['pages' => [$a,$b],'coverage' => ['partial' => true]], ['pages' => [['url' => 'https://x.example/gone','title' => 'Old']]]);
        $this->assertCount(1, $g['canonical_cycles']);
        $this->assertContains('canonical_target_restricted', $g['rows'][0]['issues']);
        $this->assertFalse($g['complete_site_coverage_proven']);
        $this->assertSame('not_in_current_sample', array_values(array_filter($g['changes'], fn ($x) => $x['url'] === 'https://x.example/gone'))[0]['change']);
        $this->assertSame('not_measured', $g['rows'][0]['google_indexing']);
    }
    public function testGraphUsesRealCrawlerPathInboundAndHttpStatusFields(): void
    {
        $url = 'https://x.example/de/trip';
        $g = SeoTechnicalGraph::analyze(['pages' => [['url' => $url,'ok' => true,'http_status' => 200,'canonical' => $url]],'inbound' => ['/de/trip' => 3],'discovery' => ['sitemap_pages' => [$url]]]);
        $this->assertSame(3, $g['rows'][0]['observed_inbound_links']);
        $this->assertSame(200, $g['rows'][0]['http']);
        $this->assertSame('observed_in_sitemap', $g['rows'][0]['sitemap_membership']);
        $now = 1700000000;
        $h = SeoPipelineHealth::state([['status' => 'failed','completed_at' => gmdate('Y-m-d H:i:s', $now - 1000)]], gmdate('Y-m-d H:i:s', $now - 500), 86400, $now);
        $this->assertFalse($h['alert']);
        $this->assertSame('observed', $h['state']);
    }

    public function testBothPhpRuntimesRenderInternationalConflictsAndWithdrawOwnedTags(): void
    {
        $helper = new ReflectionMethod(EdgeRules::class, 'internationalHelpers');
        $map = ['en-GB' => 'https://x.example/uk', 'en-US' => 'https://x.example/us'];
        $native = '<link rel=alternate hreflang=en-GB href=https://x.example/old><link rel="alternate" hreflang="fr" href="https://x.example/fr">';
        // Exercise generated customer PHP without re-running the destructive PHPUnit DB bootstrap.
        $program = 'function tf_edge_site(){return "https://x.example";}' . $helper->invoke(null)
            . '$map=' . var_export($map, true) . ';$native=' . var_export($native, true) . ';'
            . '$safe=tf_edge_apply_locales($native,["hreflang"=>$map]);'
            . '$changed=tf_edge_apply_locales($native,["hreflang"=>$map,"hreflang_replace"=>true]);'
            . 'echo json_encode([$safe,$changed,tf_edge_apply_locales($changed,[])]);';
        $process = proc_open([PHP_BINARY, '-r', $program], [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $error);
        [$safe,$changed,$withdrawn] = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($native, $safe);
        $this->assertStringNotContainsString('https://x.example/old', $changed);
        $this->assertSame(2, substr_count($changed, 'data-tourfecto-alternate'));
        $this->assertStringContainsString('hreflang="fr"', $changed);
        $this->assertStringNotContainsString('data-tourfecto-alternate', $withdrawn);
        $this->assertStringContainsString('hreflang="fr"', $withdrawn);
        $this->assertStringContainsString('return tf_edge_apply_locales(strtr( $head, $protected ) . $extra, $rules);', EdgeRules::snippet(1, 'https://platform.example'));
        $this->assertStringContainsString('return tf_edge_apply_locales(strtr($head, $protected) . $extra, $r);', EdgeRules::phpConnector(1, 'https://platform.example'));
    }

    public function testSitemapUsesSafeXmlAndUnderstandsNamespacedIndexes(): void
    {
        $g = SeoTechnicalGraph::sitemap('<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://x.example/child.xml</loc></sitemap></sitemapindex>');
        $this->assertSame('valid', $g['state']);
        $this->assertSame(['https://x.example/child.xml'], $g['sitemaps']);
        $this->assertSame([], $g['pages']);
        foreach (['<urlset>','not XML <urlset>','<!DOCTYPE x [<!ENTITY y SYSTEM "file:///etc/passwd">]><urlset>&y;</urlset>','<urlset><url><loc>javascript:bad</loc></url></urlset>'] as $xml) {
            $this->assertSame('invalid', SeoTechnicalGraph::sitemap($xml)['state']);
        }
    }
    public function testRegionalAndScriptLocalesRemainDistinctWithoutInventingUrls(): void
    {
        foreach (['en-US','en-GB','zh-Hant','zh-Hant-TW','es-419','ar'] as $l) {
            $this->assertTrue(HreflangService::language($l), $l);
        }
        foreach (['en_US','x-default','en-US-GB','en-evil<script>'] as $l) {
            $this->assertFalse(HreflangService::language($l));
        }
        $map = SeoExternalLocales::map(['en-gb' => 'https://x.example/uk/','en-us' => 'https://x.example/us/'], 'https://x.example');
        $this->assertSame(['en-GB','en-US'], array_keys($map));
        $this->expectException(InvalidArgumentException::class);
        SeoExternalLocales::map(['en' => 'https://x.example/en','de' => 'https://other.example/de'], 'https://x.example');
    }
    public function testQuestionQualityDoesNotConfuseSchemaWithVisibleAnswers(): void
    {
        $q = 'What is the stated cancellation policy?';
        $a = 'Cancellation is free until 24 hours before departure.';
        $schema = ['@type' => 'FAQPage','mainEntity' => [['@type' => 'Question','name' => $q,'acceptedAnswer' => ['@type' => 'Answer','text' => $a]]]];
        $p = ['url' => 'https://x.example','text' => $q.' '.$a,'schema' => [$schema]];
        $r = AeoAnswerQuality::inspect($p);
        $this->assertSame(1, $r['on_page_complete_pairs']);
        $p['text'] = 'Only a generic introduction.';
        $p['body_text_length'] = 9000;
        $r = AeoAnswerQuality::inspect($p);
        $this->assertTrue($r['schema_presence']);
        $this->assertSame(0, $r['on_page_complete_pairs']);
        $this->assertContains('not_observed_in_excerpt', $r['answers'][0]['findings']);
        $this->assertSame('not_measured', $r['search_performance']);
    }
    public function testEuropeanAnswersQuoteExplicitEvidenceAndDoNotInventCancellation(): void
    {
        $samples = ['de-DE' => ['Dauer: 4 Stunden. Abholung: Vom Hotel. Stornierung: Nicht kostenlos.','4 Stunden'], 'fr-FR' => ['Durée: 4 heures. Prise en charge: Depuis votre hôtel. Annulation: Non remboursable.','4 heures'],'it-IT' => ['Durata: 4 ore. Prelievo: Dal hotel. Cancellazione: Non rimborsabile.','4 ore']];
        foreach ($samples as $lang => [$text,$duration]) {
            $p = ['url' => 'https://x.example/trip','lang' => $lang,'text' => $text,'schema' => [['@type' => 'TouristTrip','name' => 'Diving tour']]];
            $d = AeoAnswerBuilder::draft($p);
            $by = array_column($d['pairs'], null, 'kind');
            $this->assertSame('drafted', $d['state']);
            $this->assertSame($duration, $by['duration']['answer']);
            $this->assertArrayNotHasKey('cancellation', $by);
            foreach ($d['pairs'] as $pair) {
                $this->assertStringContainsString($pair['answer'], $pair['evidence']);
            }
        }
    }
    public function testWilsonIntervalsExposeUncertaintyAndNeverInventEmptyPrecision(): void
    {
        $this->assertNull(AiVisibilityMetrics::interval(0, 0));
        $small = AiVisibilityMetrics::interval(1, 1);
        $large = AiVisibilityMetrics::interval(100, 100);
        $this->assertLessThan($large['lower'], $small['lower']);
        $this->assertLessThanOrEqual(1, $small['upper']);
        $this->assertGreaterThanOrEqual(0, $small['lower']);
        $this->assertNull(AiVisibilityMetrics::interval(2, 1));
    }
    public function testPipelineEvidenceIsIndependentOfSharedWorkerHeartbeat(): void
    {
        $now = 1700000000;
        $h = SeoPipelineHealth::state([['status' => 'pending','available_at' => gmdate('Y-m-d H:i:s', $now - 3600)]], null, 86400, $now);
        $this->assertSame('overdue', $h['state']);
        $this->assertTrue($h['alert']);
        $this->assertNull($h['last_success_at']);
        $this->assertSame('not_observed', SeoPipelineHealth::state([], null, 10, $now)['state']);
        $this->assertSame('stale', SeoPipelineHealth::state([], gmdate('Y-m-d H:i:s', $now - 100), 10, $now)['state']);
    }
    public function testAnonymousEventValidationRejectsPiiFloatMoneyAndUnsignedAttribution(): void
    {
        $base = ['event_id' => 'event_1234','object_id' => 'object_1234','type' => 'inquiry','occurred_at' => gmdate('Y-m-d\TH:i:s\Z')];
        $e = SeoOutcomeRules::event($base, 'https://x.example');
        $this->assertNull($e['page_path']);
        foreach ([$base + ['email' => 'private@example.com'],$base + ['page_url' => 'https://x.example/'],array_replace($base, ['type' => 'payment','payment_id' => 'payment_1234','amount_minor' => 1.1,'currency' => 'USD'])] as $bad) {
            try {
                SeoOutcomeRules::event($bad, 'https://x.example');
                $this->fail('Invalid event accepted.');
            } catch (InvalidArgumentException $expected) {
                $this->assertNotSame('', $expected->getMessage());
            }
        }
        $this->assertNotSame(SeoOutcomeRules::signature(1, 'a', 100, '{}', 'key'), SeoOutcomeRules::signature(2, 'a', 100, '{}', 'key'));
    }
}
