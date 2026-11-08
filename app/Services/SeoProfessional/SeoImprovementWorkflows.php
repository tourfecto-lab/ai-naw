<?php

require_once __DIR__.'/../SeoExpert/SeoExpertService.php';
require_once __DIR__.'/../SeoExpert/SeoPublicationRevision.php';
/** Link existing reviewed work; never generate paid content or bypass the SEO publication gates. */
final class SeoImprovementWorkflows
{
    public function __construct(private Database $db, private ?SeoExpertService $seo = null)
    {
    }
    private function q(string $sql, array $args = []): PDOStatement
    {
        $s = $this->db->getConnection()->prepare($sql);
        $s->execute($args);
        return $s;
    }
    private function site(int $uid, int $wid): array
    {
        return (new SeoExternalOutcomes($this->db))->site($uid, $wid);
    }
    private function profileHash(int $uid, int $wid): string
    {
        $p = (new BusinessHubService($this->db))->profile($uid, $wid);
        if (!$p || empty($p['confirmed_at']) || !empty($p['needs_reconfirmation'])) {
            throw new InvalidArgumentException('Confirm current business facts first.');
        }
        return hash('sha256', json_encode([(int)$p['version'],$p['facts']], JSON_THROW_ON_ERROR));
    }
    private function source(int $uid, int $wid, string $kind, int $id): array
    {
        $table = match($kind) {
            'geo' => 'seo_ai_tasks','refresh' => 'seo_content_refresh_tasks',default => throw new InvalidArgumentException('Invalid workflow source.')
        };
        $s = $this->q('SELECT * FROM '.$table.' WHERE id=? AND user_id=? AND website_id=?', [$id,$uid,$wid])->fetch(PDO::FETCH_ASSOC);
        if (!$s) {
            throw new InvalidArgumentException('Source unavailable.');
        }$fields = $kind === 'geo' ? ['evidence_hash','title','instructions','evidence_json'] : ['page_url','week_start','brief_json'];
        $s['source_hash'] = hash('sha256', json_encode(array_intersect_key($s, array_flip($fields)), JSON_THROW_ON_ERROR));
        return $s;
    }
    private function workflow(int $uid, int $wid, int $id): array
    {
        $r = $this->q('SELECT * FROM seo_improvement_workflows WHERE id=? AND user_id=? AND website_id=?', [$id,$uid,$wid])->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            throw new InvalidArgumentException('Workflow unavailable.');
        }return $r;
    }
    private function task(int $uid, int $wid, int $id): array
    {
        $r = $this->q('SELECT t.*,r.version run_version,r.status run_status FROM seo_expert_tasks t JOIN seo_expert_runs r ON r.id=t.run_id AND r.user_id=t.user_id AND r.website_id=t.website_id WHERE t.id=? AND t.website_id=? AND t.user_id=?', [$id,$wid,$uid])->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            throw new InvalidArgumentException('Linked task unavailable.');
        }return $r;
    }
    public function overview(int $uid, int $wid): array
    {
        $this->site($uid, $wid);
        $rows = $this->q('SELECT * FROM seo_improvement_workflows WHERE user_id=? AND website_id=? ORDER BY id DESC LIMIT 50', [$uid,$wid])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['draft'] = json_decode($r['draft_json'], true);
            $r['evidence'] = json_decode($r['evidence_json'], true);
            unset($r['draft_json'],$r['evidence_json'],$r['profile_hash'],$r['source_hash']);
        }unset($r);
        return ['workflows' => $rows,
            'geo' => $this->q("SELECT id,kind,title,instructions,status FROM seo_ai_tasks WHERE website_id=? AND user_id=? AND status<>'dismissed' ORDER BY id DESC LIMIT 50", [$wid,$uid])->fetchAll(PDO::FETCH_ASSOC),
            'refresh' => $this->q("SELECT id,page_url,week_start,brief_json FROM seo_content_refresh_tasks WHERE website_id=? AND user_id=? AND status='pending' ORDER BY id DESC LIMIT 50", [$wid,$uid])->fetchAll(PDO::FETCH_ASSOC),
            'tasks' => $this->q("SELECT id,run_id,page_url,published_url,title,kind,status FROM seo_expert_tasks WHERE website_id=? AND user_id=? AND kind IN ('content','metadata') ORDER BY id DESC LIMIT 100", [$wid,$uid])->fetchAll(PDO::FETCH_ASSOC)];
    }
    public function prepare(int $uid, int $wid, array $in): array
    {
        $site = $this->site($uid, $wid);
        $kind = (string)($in['kind'] ?? '');
        $sid = (int)($in['source_id'] ?? 0);
        $source = $this->source($uid, $wid, $kind, $sid);
        $profile = $this->profileHash($uid, $wid);
        $url = $kind === 'refresh' ? $source['page_url'] : (string)($in['target_url'] ?? '');
        $page = SeoImpactRules::page($url, $site['url']);
        $existing = $this->q('SELECT id FROM seo_improvement_workflows WHERE website_id=? AND source_kind=? AND source_id=?', [$wid,$kind,$sid])->fetchColumn();
        if ($existing) {
            return $this->workflow($uid, $wid, (int)$existing);
        }
        [$task,$draft,$state] = $this->initialDraft($uid, $wid, $kind, $page['url'], $site['url']);
        $evidence = ['source' => json_decode($kind === 'geo' ? $source['evidence_json'] : $source['brief_json'], true),'note' => $kind === 'refresh' ? 'Revise the same owned connector publication. Native CMS pages need their editor; no duplicate guide is created.' : 'Select the matching owned SEO task. Its existing fact review, approval, application and public verification remain required.','new_generation' => false,'new_charge' => false];
        $this->q('INSERT INTO seo_improvement_workflows(website_id,user_id,source_kind,source_id,source_hash,profile_hash,target_url,task_id,state,version,draft_json,evidence_json,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,1,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)', [$wid,$uid,$kind,$sid,$source['source_hash'],$profile,$page['url'],$task['id'] ?? null,$state,json_encode($draft, JSON_THROW_ON_ERROR),json_encode($evidence, JSON_THROW_ON_ERROR)]);
        $id = (int)$this->q('SELECT id FROM seo_improvement_workflows WHERE website_id=? AND source_kind=? AND source_id=?', [$wid,$kind,$sid])->fetchColumn();
        return $this->workflow($uid, $wid, $id);
    }
    private function initialDraft(int $uid, int $wid, string $kind, string $url, string $site): array
    {
        $task = null;
        $draft = [];
        $state = 'needs_client';
        if ($kind === 'refresh') {
            $candidate = $this->q("SELECT id FROM seo_expert_tasks WHERE user_id=? AND website_id=? AND kind='content' AND published_url=? AND is_active=1 ORDER BY id DESC LIMIT 1", [$uid,$wid,$url])->fetchColumn();
            if ($candidate) {
                $task = $this->task($uid, $wid, (int)$candidate);
                if (SeoPublicationRevision::eligible($task, $site)) {
                    $state = 'draft';
                    $quality = $this->q('SELECT description,faqs_json FROM seo_content_quality WHERE website_id=? AND user_id=? AND source_key=?', [$wid,$uid,'task:'.$candidate])->fetch(PDO::FETCH_ASSOC);
                    $draft = ['value' => $task['expected_value'],'meta_description' => $quality['description'] ?? '','faqs' => json_decode($quality['faqs_json'] ?? '[]', true)];
                } else {
                    $task = null;
                }
            }
        }
        return [$task,$draft,$state];
    }
    private function save(array $r, string $state, array $draft, array $evidence, ?int $task = null, ?string $verified = null): array
    {
        $s = $this->q('UPDATE seo_improvement_workflows SET state=?,draft_json=?,evidence_json=?,task_id=?,verified_at=?,version=version+1,updated_at=UTC_TIMESTAMP() WHERE id=? AND user_id=? AND website_id=? AND version=?', [$state,json_encode($draft, JSON_THROW_ON_ERROR),json_encode($evidence, JSON_THROW_ON_ERROR),$task,$verified,$r['id'],$r['user_id'],$r['website_id'],$r['version']]);
        if ($s->rowCount() !== 1) {
            throw new InvalidArgumentException('Workflow changed; reload.');
        }return $this->workflow((int)$r['user_id'], (int)$r['website_id'], (int)$r['id']);
    }
    public function act(int $uid, int $wid, int $id, array $in): array
    {
        $site = $this->site($uid, $wid);
        if (!ExternalExecution::lock('seo-improvement-site:'.$wid)) {
            throw new InvalidArgumentException('Workflow busy.');
        }
        try {
            $r = $this->workflow($uid, $wid, $id);
            if ((int)($in['version'] ?? 0) !== (int)$r['version']) {
                throw new InvalidArgumentException('Workflow changed; reload.');
            }
            $op = $in['operation'] ?? '';
            $draft = json_decode($r['draft_json'], true);
            $e = json_decode($r['evidence_json'], true);
            $seo = $this->seo ?? new SeoExpertService($this->db);
            $profile = $this->profileHash($uid, $wid);
            $source = $this->source($uid, $wid, $r['source_kind'], (int)$r['source_id']);
            if ($op === 'restart') {
                if (($in['reviewed'] ?? false) !== true || !in_array($r['state'], ['needs_client','draft','preview','ready_for_execution'], true)) {
                    throw new InvalidArgumentException('Only unapplied work can restart after review.');
                }
                $target = $r['source_kind'] === 'refresh' ? $source['page_url'] : (string)($in['target_url'] ?? $r['target_url']);
                $target = SeoImpactRules::page($target, $site['url'])['url'];
                [$task,$draft,$next] = $this->initialDraft($uid, $wid, $r['source_kind'], $target, $site['url']);
                $history = $e['review_history'] ?? [];
                $history[] = ['version' => $r['version'],'state' => $r['state'],'target_url' => $r['target_url'],'source_hash' => $r['source_hash'],'profile_hash' => $r['profile_hash'],'at' => gmdate('c')];
                $e = ['source' => json_decode($r['source_kind'] === 'geo' ? $source['evidence_json'] : $source['brief_json'], true),'note' => $e['note'] ?? '','review_history' => array_slice($history, -20),'new_generation' => false,'new_charge' => false];
                $this->q('UPDATE seo_improvement_workflows SET profile_hash=?,source_hash=?,target_url=? WHERE id=? AND user_id=? AND version=?', [$profile,$source['source_hash'],$target,$id,$uid,$r['version']]);
                return $this->save($r, $next, $draft, $e, $task ? (int)$task['id'] : null);
            }
            if ($profile !== $r['profile_hash'] || $source['source_hash'] !== $r['source_hash']) {
                throw new InvalidArgumentException('Facts or source evidence changed. Restart the unapplied review.');
            }
            if ($op === 'link' && $r['source_kind'] === 'geo') {
                if (($in['reviewed'] ?? false) !== true) {
                    throw new InvalidArgumentException('Review the recommendation and matching task.');
                }
                if (!in_array($r['state'], ['needs_client','ready_for_execution'], true)) {
                    throw new InvalidArgumentException('An applied workflow cannot be relinked.');
                }
                $task = $this->task($uid, $wid, (int)($in['task_id'] ?? 0));
                if (SeoImpactRules::page($task['page_url'], $site['url'])['url'] !== $r['target_url']) {
                    throw new InvalidArgumentException('The linked task must target the selected recommendation page.');
                }
                if ($task['status'] !== 'pending' || !in_array($task['kind'], ['content','metadata'], true) || !in_array($task['run_status'], ['draft','completed'], true)) {
                    throw new InvalidArgumentException('Link a pending editable SEO task.');
                }
                $e['linked_at'] = gmdate('Y-m-d H:i:s');
                $e['task_hash'] = self::taskHash($task);
                $e['run_version'] = (int)$task['run_version'];
                return $this->save($r, 'ready_for_execution', [], $e, (int)$task['id']);
            }
            if ($op === 'preview' && $r['source_kind'] === 'refresh' && $r['task_id']) {
                if (!in_array($r['state'], ['draft','preview'], true)) {
                    throw new InvalidArgumentException('This revision is already applied.');
                }$task = $this->task($uid, $wid, (int)$r['task_id']);
                $draft = ['value' => (string)($in['value'] ?? ''),'meta_description' => (string)($in['meta_description'] ?? ''),'faqs' => $in['faqs'] ?? []];
                $preview = $seo->editTask($uid, (int)$task['id'], $draft + ['publication_revision' => 'preview','version' => (int)$task['run_version']]);
                $e['preview'] = $preview;
                return $this->save($r, 'preview', $draft, $e, (int)$task['id']);
            }
            if ($op === 'apply' && ($in['reviewed'] ?? false) === true && $r['task_id']) {
                $task = $this->task($uid, $wid, (int)$r['task_id']);
                if ($r['source_kind'] === 'refresh') {
                    if ($r['state'] !== 'preview' || empty($e['preview']['preview_token'])) {
                        throw new InvalidArgumentException('Preview this exact draft first.');
                    }
                    $result = $seo->editTask($uid, (int)$task['id'], $draft + ['publication_revision' => 'apply','reviewed' => true,'version' => (int)$e['preview']['version'],'preview_token' => $e['preview']['preview_token']]);
                    $tid = (int)($result['revised_task_id'] ?? 0);
                    if (!$tid) {
                        throw new RuntimeException('Revision could not be confirmed.');
                    }
                    $e['original_task_id'] = $task['id'];
                    $e['applied_at'] = gmdate('Y-m-d H:i:s');
                    $e['task_hash'] = self::taskHash($this->task($uid, $wid, $tid));
                    unset($e['preview']);
                    return $this->save($r, 'awaiting_verification', $draft, $e, $tid);
                }
                if ($r['state'] !== 'ready_for_execution') {
                    throw new InvalidArgumentException('Link and review the task first.');
                }
                if (($e['task_hash'] ?? '') !== self::taskHash($task) || (int)($e['run_version'] ?? 0) !== (int)$task['run_version']) {
                    throw new InvalidArgumentException('The linked task changed. Link and review the current draft.');
                }
                $seo->approve($uid, (int)$task['run_id'], ['reviewed' => true,'version' => (int)$task['run_version'],'task_ids' => [(int)$task['id']],'publish_content' => ($in['publish_content'] ?? false) === true]);
                $e['applied_at'] = gmdate('Y-m-d H:i:s');
                return $this->save($r, 'awaiting_verification', [], $e, (int)$task['id']);
            }
            if ($op === 'verify' && $r['task_id']) {
                if (!in_array($r['state'], ['awaiting_verification','implementation_verified'], true) || empty($e['applied_at'])) {
                    throw new InvalidArgumentException('Apply the reviewed change before verifying it.');
                }
                $task = $this->task($uid, $wid, (int)$r['task_id']);
                if (($e['task_hash'] ?? '') !== self::taskHash($task)) {
                    throw new InvalidArgumentException('The applied task changed. Review its current implementation.');
                }
                $verified = $task['status'] === 'verified' && !empty($task['checked_at']) && strtotime($task['checked_at'].' UTC') >= strtotime($e['applied_at'].' UTC');
                if (!$verified && $task['run_status'] === 'completed') {
                    $seo->recheck($uid, (int)$task['run_id']);
                }
                $e['implementation'] = ['task_id' => (int)$task['id'],'status' => $task['status'],'checked_at' => $task['checked_at'],'url' => $task['published_url'] ?: $task['page_url'],'causality_proven' => false];
                $result = $this->save($r, $verified ? 'implementation_verified' : 'awaiting_verification', $draft, $e, (int)$task['id'], $verified ? ($r['verified_at'] ?: $task['checked_at']) : null);
                if ($verified) {
                    $table = $r['source_kind'] === 'geo' ? 'seo_ai_tasks' : 'seo_content_refresh_tasks';
                    $this->q('UPDATE '.$table.' SET status=? WHERE id=? AND user_id=? AND website_id=?', [$r['source_kind'] === 'geo' ? 'done' : 'completed',$r['source_id'],$uid,$wid]);
                }return $result;
            }
            if ($op === 'compare' && $r['source_kind'] === 'geo' && $r['verified_at']) {
                $source = $this->source($uid, $wid, 'geo', (int)$r['source_id']);
                $e['comparison'] = $this->compare($uid, $wid, (int)$source['market_id'], $r['verified_at'], $e['applied_at']);
                return $this->save($r, $r['state'], $draft, $e, (int)$r['task_id'], $r['verified_at']);
            }
            throw new InvalidArgumentException('Unsupported action or review confirmation missing.');
        } finally {
            ExternalExecution::unlock('seo-improvement-site:'.$wid);
        }
    }
    private static function taskHash(array $task): string
    {
        return hash('sha256', json_encode(array_intersect_key($task, array_flip(['kind','field_name','expected_value','title','page_url'])), JSON_THROW_ON_ERROR));
    }
    public function compare(int $uid, int $wid, int $mid, string $date, ?string $beforeDate = null): array
    {
        $rows = $this->q('SELECT a.*,c.profile_version FROM seo_ai_answers a JOIN seo_ai_calls c ON c.id=a.call_id AND c.user_id=a.user_id AND c.website_id=a.website_id WHERE a.user_id=? AND a.website_id=? AND a.market_id=? ORDER BY a.checked_at DESC,a.id DESC LIMIT 1000', [$uid,$wid,$mid])->fetchAll(PDO::FETCH_ASSOC);
        $pairs = [];
        $groups = [];
        foreach ($rows as $a) {
            $key = implode('|', [$a['provider'],$a['question_hash'],$a['model'],$a['set_version'],$a['profile_version']]);
            if ($a['checked_at'] >= ($beforeDate ?? $date) && $a['checked_at'] < $date) {
                continue; // Applying a change and publicly verifying it can happen on different days.
            }
            $side = $a['checked_at'] < ($beforeDate ?? $date) ? 'before' : 'after';
            if (!isset($groups[$key][$side])) {
                $groups[$key][$side] = $a;
            }
        }
        foreach ($groups as $g) {
            if (isset($g['before'],$g['after'])) {
                $b = $g['before'];
                $a = $g['after'];
                $pairs[] = ['provider' => $a['provider'],'question' => $a['question'],'model' => $a['model'],'before_at' => $b['checked_at'],'after_at' => $a['checked_at'],'mentioned_before' => (bool)$b['mentioned_brand'],'mentioned_after' => (bool)$a['mentioned_brand'],'citation_before' => $b['cited_domain'] === null ? null : (bool)$b['cited_domain'],'citation_after' => $a['cited_domain'] === null ? null : (bool)$a['cited_domain']];
            }
        }
        return ['state' => $pairs ? 'comparable_samples' : 'waiting_comparable_measurement','pairs' => $pairs,'bounded_rows' => count($rows),'causality_proven' => false,'new_charge' => false,'note' => 'Uses existing answers with the same market, question, provider, model, question-set version and profile version. No paid check is started. One API answer is not a consumer-app ranking or controlled experiment.'];
    }
}
