<?php

/** Owner-scoped pipeline evidence; a generic worker heartbeat does not prove each pipeline succeeded. */
final class SeoPipelineHealth
{
    private const CLASSES = ['crawl' => ['SeoExpertCycleJob'],'execution' => ['SeoExpertExecuteJob'],'ai' => ['AiVisibilityCheckJob'],'impact' => ['SeoImpactCollectJob'],'reports' => []];
    public function __construct(private Database $db)
    {
    }
    private function q(string $sql, array $args = []): array
    {
        $s = $this->db->getConnection()->prepare($sql);
        $s->execute($args);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function state(array $jobs, ?string $success, int $maxAge, ?int $now = null): array
    {
        $now ??= time();
        $failed = 0;
        $pending = 0;
        $processing = 0;
        $stuck = 0;
        $due = null;
        foreach ($jobs as $j) {
            $event = $j['completed_at'] ?? $j['created_at'] ?? null;
            if ($j['status'] === 'failed' && (!$success || !$event || strtotime($event.' UTC') > strtotime($success.' UTC'))) {
                $failed++;
            }if ($j['status'] === 'processing') {
                $processing++;
                if (!empty($j['reserved_at']) && strtotime($j['reserved_at'].' UTC') < $now - 3600) {
                    $stuck++;
                }
            }if ($j['status'] === 'pending') {
                $pending++;
                if (!empty($j['available_at']) && ($due === null || $j['available_at'] < $due)) {
                    $due = $j['available_at'];
                }
            }
        }
        $age = $success ? max(0, $now - (int)strtotime($success.' UTC')) : null;
        $overdue = $due && strtotime($due.' UTC') < $now - 900;
        return ['state' => $failed ? 'needs_review' : ($stuck ? 'overdue' : ($processing ? 'running' : ($overdue ? 'overdue' : ($pending ? 'scheduled' : ($age === null ? 'not_observed' : ($age > $maxAge ? 'stale' : 'observed')))))),'last_success_at' => $success,'age_seconds' => $age,'failed_jobs' => $failed,'pending_jobs' => $pending,'processing_jobs' => $processing,'stuck_jobs' => $stuck,'oldest_due_at' => $due,'alert' => $failed > 0 || $stuck > 0 || $overdue || (!$pending && $age !== null && $age > $maxAge)];
    }
    public function inspect(int $uid, int $wid): array
    {
        (new SeoExternalOutcomes($this->db))->site($uid, $wid);
        $runs = $this->q('SELECT id,updated_at,status,snapshot_json FROM seo_expert_runs WHERE user_id=? AND website_id=? ORDER BY id DESC LIMIT 100', [$uid,$wid]);
        $jobRows = [];
        $all = $this->q("SELECT id,job_class,status,payload,available_at,created_at,reserved_at,completed_at FROM jobs WHERE job_class IN ('SeoExpertCycleJob','SeoExpertExecuteJob','AiVisibilityCheckJob','SeoImpactCollectJob') AND ((JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(payload),payload,'{}'),'$.user_id'))=? AND JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(payload),payload,'{}'),'$.website_id'))=?) OR JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(payload),payload,'{}'),'$.run_id')) IN (SELECT CAST(id AS CHAR) FROM seo_expert_runs WHERE user_id=? AND website_id=?) OR JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(payload),payload,'{}'),'$.monitor_id')) IN (SELECT CAST(id AS CHAR) FROM seo_impact_monitors WHERE user_id=? AND website_id=?)) ORDER BY id DESC LIMIT 300", [(string)$uid,(string)$wid,$uid,$wid,$uid,$wid]);
        foreach ($all as $j) {
            unset($j['payload']);
            $jobRows[] = $j;
        }
        $last = [];
        foreach ($runs as $r) {
            $s = json_decode($r['snapshot_json'], true) ?: [];
            if (!empty($s['report_sent']) && strtotime((string)$s['report_sent']) !== false && !isset($last['reports'])) {
                $last['reports'] = gmdate('Y-m-d H:i:s', strtotime($s['report_sent']));
            }if (!empty($s['scanned_at']) && !isset($last['crawl'])) {
                $last['crawl'] = str_replace(['T','Z'], [' ',''], $s['scanned_at']);
            }if ($r['status'] === 'completed' && !isset($last['execution'])) {
                $last['execution'] = $r['updated_at'];
            }
        }
        foreach (['ai' => ['seo_ai_answers','checked_at'],'impact' => ['seo_impact_monitors','last_collected_at'],'rankings' => ['tracked_keywords','last_checked_at'],'reports' => ['seo_report_schedules','last_sent_at']] as $name => [$table,$column]) {
            try {
                $r = $this->q('SELECT MAX(`'.$column.'`) latest FROM `'.$table.'` WHERE user_id=? AND website_id=?', [$uid,$wid]);
                $latest = $r[0]['latest'] ?? null;
                if ($latest && $latest > ($last[$name] ?? '')) {
                    $last[$name] = $latest;
                }
            } catch (Throwable $e) {
                $last[$name] ??= null;
            }
        }
        $reportSchedules = $this->q('SELECT frequency,last_sent_at FROM seo_report_schedules WHERE user_id=? AND website_id=? AND is_active=1', [$uid,$wid]);
        $reportAge = 2 * 86400;
        foreach ($reportSchedules as $schedule) {
            $reportAge = max($reportAge, match($schedule['frequency']) {
                'monthly' => 32 * 86400,'weekly' => 8 * 86400,default => 2 * 86400
            });
        }
        $config = $this->q('SELECT status,policy_json FROM seo_expert_sites WHERE user_id=? AND website_id=?', [$uid,$wid]);
        $policy = json_decode($config[0]['policy_json'] ?? '{}', true) ?: [];
        $crawlAge = (max(1, min(31, (int)($policy['frequency_days'] ?? 7))) + 1) * 86400;
        $out = [];
        foreach (self::CLASSES + ['rankings' => []] as $name => $classes) {
            $jobs = array_values(array_filter($jobRows, static fn ($j) => in_array($j['job_class'], $classes, true)));
            $maxAge = match($name) {
                'crawl','execution' => $crawlAge,'ai','rankings' => 8 * 86400,'reports' => $reportAge,default => 2 * 86400
            };
            $out[$name] = self::state($jobs, $last[$name] ?? null, $maxAge);
            if (in_array($name, ['crawl','execution'], true) && ($config[0]['status'] ?? '') !== 'active' && !$out[$name]['pending_jobs'] && !$out[$name]['processing_jobs'] && !$out[$name]['failed_jobs']) {
                $out[$name]['state'] = $config ? 'paused' : 'not_configured';
                $out[$name]['alert'] = false;
            }
            if ($name === 'reports' && !$reportSchedules) {
                $out[$name]['state'] = isset($last['reports']) ? 'observed' : 'not_configured';
                $out[$name]['alert'] = false;
            }
        }
        // Provider reports are evaluated separately. A completed collection job can contain an unavailable source.
        $monitors = $this->q('SELECT result_json,last_collected_at FROM seo_impact_monitors WHERE user_id=? AND website_id=? AND last_collected_at IS NOT NULL ORDER BY last_collected_at DESC,id DESC LIMIT 1', [$uid,$wid]);
        $result = json_decode($monitors[0]['result_json'] ?? '{}', true) ?: [];
        foreach (['search','analytics'] as $source) {
            $proof = $result[$source] ?? [];
            $states = [$proof['state'] ?? 'not_observed',$proof['before']['state'] ?? null,$proof['after']['state'] ?? null];
            $reported = (bool)array_intersect($states, ['reported','reported_empty']);
            $unavailable = (bool)array_intersect($states, ['unavailable','property_mismatch','property_host_unverified']);
            $out[$source] = self::state([], $reported ? ($monitors[0]['last_collected_at'] ?? null) : null, 8 * 86400);
            if ($unavailable) {
                $out[$source]['state'] = 'needs_review';
                $out[$source]['alert'] = true;
            }$out[$source]['source_states'] = array_values(array_filter($states));
            $out[$source]['basis'] = 'last_saved_provider_report';
        }
        foreach (['openai','gemini','perplexity','claude'] as $provider) {
            $answers = $this->q('SELECT MAX(checked_at) latest FROM seo_ai_answers WHERE user_id=? AND website_id=? AND provider=?', [$uid,$wid,$provider]);
            $calls = $this->q("SELECT status,created_at FROM seo_ai_calls WHERE user_id=? AND website_id=? AND provider=? ORDER BY id DESC LIMIT 1", [$uid,$wid,$provider]);
            $h = self::state([], $answers[0]['latest'] ?? null, 8 * 86400);
            if ($calls && in_array($calls[0]['status'], ['failed','uncertain'], true) && $calls[0]['created_at'] > ($h['last_success_at'] ?? '')) {
                $h['state'] = 'needs_review';
                $h['alert'] = true;
            }$h['last_call_status'] = $calls[0]['status'] ?? null;
            $out['ai_'.$provider] = $h;
        }
        return ['pipelines' => $out,'worker_heartbeat' => SeoExpertService::worker(),'alerts' => array_keys(array_filter($out, static fn ($p) => $p['alert'])),'observed_at' => gmdate('c'),'basis' => 'stored_owner_scoped_records','jobs_sample_limit' => 300,'note' => 'Absence is not proof a job failed. A saved connection and a recent shared worker heartbeat are not provider health checks. No remote requests or charges are made by this report.'];
    }
}
