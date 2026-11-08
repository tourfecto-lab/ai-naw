<?php

require_once __DIR__.'/../International/HreflangService.php';
final class SeoExternalLocales
{
    public function __construct(private Database $db, private ?SeoExpertPageContext $reader = null)
    {
    }
    private function q(string $sql, array $args = []): PDOStatement
    {
        $s = $this->db->getConnection()->prepare($sql);
        $s->execute($args);
        return $s;
    }
    public static function map(array $input, string $site): array
    {
        if (count($input) < 2 || count($input) > 6) {
            throw new InvalidArgumentException('Provide two to six explicit locale URLs.');
        }$map = [];
        $urls = [];
        foreach ($input as $code => $url) {
            $lang = $code === 'x-default' ? 'x-default' : HreflangService::normalize((string)$code);
            if (!$lang || isset($map[$lang]) || !is_string($url) || !HreflangService::url($url) || (parse_url($url, PHP_URL_PORT) !== parse_url($site, PHP_URL_PORT)) || !WordPressConnector::hostsEqual((string)parse_url($url, PHP_URL_HOST), (string)parse_url($site, PHP_URL_HOST))) {
                throw new InvalidArgumentException('Use distinct valid locale codes and HTTPS pages belonging to this website.');
            }
            if ($lang !== 'x-default' && isset($urls[$url])) {
                throw new InvalidArgumentException('Distinct language versions must use distinct URLs.');
            }$map[$lang] = $url;
            if ($lang !== 'x-default') {
                $urls[$url] = true;
            }
        }
        if (count(array_diff(array_keys($map), ['x-default'])) < 2) {
            throw new InvalidArgumentException('At least two language versions are required.');
        }ksort($map);
        return $map;
    }
    public static function compatibleLanguage(string $actual, string $expected): bool
    {
        $a = HreflangService::normalize($actual);
        $e = HreflangService::normalize($expected);
        if (!$a || !$e) {
            return false;
        }
        return str_contains($e, '-') ? strcasecmp($a, $e) === 0 : explode('-', $a)[0] === $e;
    }
    public function overview(int $uid, int $wid): array
    {
        (new SeoExternalOutcomes($this->db))->site($uid, $wid);
        $r = $this->q('SELECT version,state,map_json,replace_existing,verification_json,verified_at,approved_at FROM seo_external_locale_maps WHERE user_id=? AND website_id=?', [$uid,$wid])->fetch(PDO::FETCH_ASSOC);
        if ($r) {
            $r['map'] = json_decode($r['map_json'], true);
            $r['verification'] = json_decode($r['verification_json'], true);
            unset($r['map_json'],$r['verification_json']);
        }return ['configuration' => $r ?: null,'note' => 'Explicit approved locale maps only; no translations, country URLs or canonical changes are invented. Delivery requires a connector advertising international support.'];
    }
    public function save(int $uid, int $wid, array $in): array
    {
        $site = (new SeoExternalOutcomes($this->db))->site($uid, $wid);
        $map = self::map((array)($in['map'] ?? []), $site['url']);
        return $this->db->transaction(function () use ($uid, $wid, $in, $map) {
            $old = $this->q('SELECT * FROM seo_external_locale_maps WHERE website_id=? FOR UPDATE', [$wid])->fetch(PDO::FETCH_ASSOC);
            if ($old && (int)$old['user_id'] !== $uid) {
                throw new InvalidArgumentException('Locale map owner changed.');
            }if ((int)($in['version'] ?? 0) !== (int)($old['version'] ?? 0)) {
                throw new InvalidArgumentException('Locale configuration changed; reload.');
            }
            $this->q("INSERT INTO seo_external_locale_maps(website_id,user_id,version,state,map_json,replace_existing,verification_json,updated_at) VALUES(?,?,1,'draft',?,?,'[]',UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE version=version+1,state='draft',map_json=VALUES(map_json),replace_existing=VALUES(replace_existing),verification_json='[]',verification_hash=NULL,verified_at=NULL,approved_at=NULL,updated_at=UTC_TIMESTAMP()", [$wid,$uid,json_encode($map, JSON_THROW_ON_ERROR),(int)(($in['replace_existing'] ?? false) === true)]);
            return $this->overview($uid, $wid);
        });
    }
    public function act(int $uid, int $wid, array $in): array
    {
        $site = (new SeoExternalOutcomes($this->db))->site($uid, $wid);
        if (!ExternalExecution::lock('seo-locales-site:'.$wid)) {
            throw new InvalidArgumentException('Locale review busy.');
        }
        try {
            $r = $this->q('SELECT * FROM seo_external_locale_maps WHERE website_id=? AND user_id=?', [$wid,$uid])->fetch(PDO::FETCH_ASSOC);
            if (!$r || (int)$r['version'] !== (int)($in['version'] ?? 0)) {
                throw new InvalidArgumentException('Locale configuration changed; reload.');
            }$map = self::map(json_decode($r['map_json'], true), $site['url']);
            $operation = $in['operation'] ?? '';
            if ($operation === 'verify') {
                $checks = [];
                $ok = true;
                $reader = $this->reader ?? new SeoExpertPageContext();
                foreach ($map as $locale => $url) {
                    $ctx = $reader->fresh($url);
                    $issues = [];
                    if (empty($ctx['ok']) || (int)($ctx['http_status'] ?? $ctx['http'] ?? 0) !== 200) {
                        $issues[] = 'page_unavailable';
                    }
                    if (SeoTechnicalGraph::key((string)($ctx['final_url'] ?? $url)) !== SeoTechnicalGraph::key($url)) {
                        $issues[] = 'redirect_requires_review';
                    }
                    if (SeoTechnicalGraph::canonical((string)($ctx['canonical'] ?? ''), $url) !== SeoTechnicalGraph::key($url)) {
                        $issues[] = 'self_canonical_required';
                    }
                    if (preg_match('/\b(?:noindex|none)\b/i', ($ctx['robots'] ?? '').' '.($ctx['robots_header'] ?? ''))) {
                        $issues[] = 'review_indexing_intent';
                    }
                    $actual = HreflangService::normalize((string)($ctx['lang'] ?? ''));
                    if ($locale !== 'x-default' && (!$actual || !self::compatibleLanguage($actual, $locale))) {
                        $issues[] = 'page_language_mismatch';
                    }
                    foreach ($ctx['signals']['hreflang'] ?? [] as $alt) {
                        $code = $alt['lang'] === 'x-default' ? 'x-default' : HreflangService::normalize($alt['lang']);
                        if ($code && isset($map[$code]) && $map[$code] !== $alt['href'] && !$r['replace_existing']) {
                            $issues[] = 'existing_alternate_conflicts';
                        }
                    }
                    if ($issues) {
                        $ok = false;
                    }$checks[] = ['locale' => $locale,'url' => $url,'issues' => array_values(array_unique($issues)),'checked_at' => gmdate('c')];
                }
                $proof = ['state' => $ok ? 'source_pages_verified' : 'needs_review','checks' => $checks,'map_hash' => hash('sha256', $r['map_json']),'delivery' => 'not_yet_verified'];
                $this->q("UPDATE seo_external_locale_maps SET state='draft',approved_at=NULL,verification_json=?,verification_hash=?,verified_at=UTC_TIMESTAMP(),version=version+1,updated_at=UTC_TIMESTAMP() WHERE website_id=? AND user_id=? AND version=?", [json_encode($proof, JSON_THROW_ON_ERROR),$ok ? hash('sha256', $r['map_json'].'|'.$r['replace_existing']) : null,$wid,$uid,$r['version']]);
            } elseif ($operation === 'approve') {
                if (($in['reviewed'] ?? false) !== true || empty($r['verified_at']) || strtotime($r['verified_at'].' UTC') < time() - 900 || !hash_equals((string)$r['verification_hash'], hash('sha256', $r['map_json'].'|'.$r['replace_existing']))) {
                    throw new InvalidArgumentException('Verify current source pages and review the exact locale map before approval.');
                }
                $this->q("UPDATE seo_external_locale_maps SET state='approved',approved_at=UTC_TIMESTAMP(),version=version+1,updated_at=UTC_TIMESTAMP() WHERE website_id=? AND user_id=? AND version=?", [$wid,$uid,$r['version']]);
            } elseif ($operation === 'rollback' && ($in['reviewed'] ?? false) === true) {
                $this->q("UPDATE seo_external_locale_maps SET state='rolled_back',version=version+1,approved_at=NULL,updated_at=UTC_TIMESTAMP() WHERE website_id=? AND user_id=? AND version=?", [$wid,$uid,$r['version']]);
            } elseif ($operation === 'delivery') {
                if ($r['state'] !== 'approved') {
                    throw new InvalidArgumentException('Approve the map before checking delivery.');
                }$results = [];
                $reader = $this->reader ?? new SeoExpertPageContext();
                foreach ($map as $code => $url) {
                    if ($code === 'x-default') {
                        continue;
                    }$p = $reader->fresh($url);
                    $seen = [];
                    foreach ($p['signals']['hreflang'] ?? [] as $a) {
                        $seen[$a['lang'] === 'x-default' ? 'x-default' : HreflangService::normalize($a['lang'])][] = $a['href'];
                    }$match = !empty($p['ok']) && (int)($p['http_status'] ?? $p['http'] ?? 0) === 200 && SeoTechnicalGraph::key((string)($p['final_url'] ?? $url)) === SeoTechnicalGraph::key($url);
                    foreach ($map as $l => $href) {
                        if (($seen[$l] ?? []) !== [$href]) {
                            $match = false;
                        }
                    }$results[] = ['url' => $url,'state' => $match ? 'verified' : 'not_observed'];
                }$proof = json_decode($r['verification_json'], true);
                $proof['delivery'] = ['checked_at' => gmdate('c'),'pages' => $results,'complete' => !array_filter($results, static fn ($x) => $x['state'] !== 'verified')];
                $this->q('UPDATE seo_external_locale_maps SET verification_json=?,version=version+1 WHERE website_id=? AND user_id=? AND version=?', [json_encode($proof, JSON_THROW_ON_ERROR),$wid,$uid,$r['version']]);
            } else {
                throw new InvalidArgumentException('Unsupported locale action.');
            }return $this->overview($uid, $wid);
        } finally {
            ExternalExecution::unlock('seo-locales-site:'.$wid);
        }
    }
}
