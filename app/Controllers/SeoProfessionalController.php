<?php

/** Additive SEO tools. Existing OAuth, provider budgets and publication approvals are unchanged. */
final class SeoProfessionalController extends Controller
{
    private function ids(array $p): array
    {
        if (!$this->isAuthenticated()) {
            throw new InvalidArgumentException('Unauthorized');
        }return [(int)$this->user['id'],(int)($p['website_id'] ?? 0)];
    }
    private function ready(): void
    {
        $r = $this->db->query("SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('seo_outcome_sources','seo_outcome_receipts','seo_improvement_workflows','seo_external_locale_maps')");
        if ((int)($r[0]['n'] ?? 0) !== 4) {
            throw new RuntimeException('SEO professional migration required.');
        }
    }
    private function report(int $uid, int $wid): array
    {
        (new SeoExternalOutcomes($this->db))->site($uid, $wid);
        $runs = $this->db->query('SELECT id,snapshot_json,updated_at FROM seo_expert_runs WHERE website_id=? AND user_id=? AND snapshot_json IS NOT NULL ORDER BY id DESC LIMIT 2', [$wid,$uid]);
        $current = $runs ? json_decode($runs[0]['snapshot_json'], true) : [];
        $prior = isset($runs[1]) ? json_decode($runs[1]['snapshot_json'], true) : null;
        return ['run_id' => $runs[0]['id'] ?? null,'snapshot_at' => $runs[0]['updated_at'] ?? null,'graph' => SeoTechnicalGraph::analyze($current ?: [], $prior),'answer_quality' => array_map(static fn ($p) => ['url' => $p['url'] ?? '','quality' => AeoAnswerQuality::inspect($p)], array_slice($current['pages'] ?? [], 0, 100))];
    }
    private function overviewData(int $uid, int $wid): array
    {
        return ['website_id' => $wid,'csrf_token' => Csrf::token(),'outcomes' => (new SeoExternalOutcomes($this->db))->overview($uid, $wid),'work' => (new SeoImprovementWorkflows($this->db))->overview($uid, $wid),'locales' => (new SeoExternalLocales($this->db))->overview($uid, $wid),'technical' => $this->report($uid, $wid),'health' => (new SeoPipelineHealth($this->db))->inspect($uid, $wid)];
    }
    private function action(string $op, array $p): array
    {
        header('Cache-Control: no-store, private');
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        if ($op !== 'overview') {
            if ($e = $this->verifyCsrf()) {
                return $e;
            }if ($e = $this->rateLimitGuard('user', 'seo_professional_actions', 20, 60)) {
                return $e;
            }
        }
        try {
            [$uid,$wid] = $this->ids($p);
            $this->ready();
            if ($op === 'overview') {
                return $this->success($this->overviewData($uid, $wid));
            }
            if ($op === 'outcomes') {
                return $this->success((new SeoExternalOutcomes($this->db))->setup($uid, $wid, $this->data));
            }
            if ($op === 'workflow') {
                $s = new SeoImprovementWorkflows($this->db);
                $result = ($this->data['operation'] ?? '') === 'prepare' ? $s->prepare($uid, $wid, $this->data) : $s->act($uid, $wid, (int)($this->data['id'] ?? 0), $this->data);
                return $this->success(['workflow' => $result,'work' => $s->overview($uid, $wid)]);
            }
            if ($op === 'locales') {
                $s = new SeoExternalLocales($this->db);
                return $this->success(($this->data['operation'] ?? '') === 'save' ? $s->save($uid, $wid, $this->data) : $s->act($uid, $wid, $this->data));
            }
            return $this->error('Unsupported action', 422);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (Throwable $e) {
            Logger::warning('SEO professional operation unavailable', ['operation' => $op,'website_id' => (int)($p['website_id'] ?? 0),'user_id' => (int)$this->user['id'],'exception' => get_class($e)]);
            return $this->error('SEO tools need setup or review. Saved work is retained. / أدوات السيو تحتاج إعدادًا أو مراجعة. عملك محفوظ.', 503);
        }
    }
    public function overview(array $p = []): array
    {
        return $this->action('overview', $p);
    }
    public function outcomes(array $p = []): array
    {
        return $this->action('outcomes', $p);
    }
    public function workflow(array $p = []): array
    {
        return $this->action('workflow', $p);
    }
    public function locales(array $p = []): array
    {
        return $this->action('locales', $p);
    }
    public function receive(array $p = []): array
    {
        header('Cache-Control: no-store');
        if ($e = $this->rateLimitGuard('ip', 'seo_signed_outcomes', 120, 60)) {
            return $e;
        }
        try {
            $this->ready();
            $body = file_get_contents('php://input', false, null, 0, 20001);
            $r = (new SeoExternalOutcomes($this->db))->receive((int)($p['website_id'] ?? 0), (string)($_SERVER['HTTP_X_TOURFECTO_KEY'] ?? ''), (string)($_SERVER['HTTP_X_TOURFECTO_TIME'] ?? ''), (string)($_SERVER['HTTP_X_TOURFECTO_SIGNATURE'] ?? ''), (string)$body);
            return $this->success($r);
        } catch (InvalidArgumentException|JsonException $e) {
            return $this->error('Outcome source or receipt rejected.',403);
        } catch (Throwable $e) {
            return $this->error('Receipt not confirmed; retry the same event identifier later.',503);
        }
    }
}
