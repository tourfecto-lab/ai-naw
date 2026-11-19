<?php

/** Bounded crawl evidence, never a claim of complete coverage or Google indexing. */
final class SeoTechnicalGraph
{
    public static function key(string $url): ?string
    {
        $p = parse_url($url);
        if (!$p || !in_array($p['scheme'] ?? '', ['https','http'], true) || empty($p['host']) || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])) {
            return null;
        }
        return strtolower($p['scheme']).'://'.strtolower($p['host']).(isset($p['port']) ? ':'.$p['port'] : '').($p['path'] ?? '/').(isset($p['query']) ? '?'.$p['query'] : '');
    }
    public static function canonical(string $reference, string $page): ?string
    {
        if (trim($reference) === '') {
            return null;
        }
        $absolute = SeoUrlResolver::resolve($page, $reference);
        return $absolute === null ? null : self::key($absolute);
    }
    /**
     * sitemap.xml.gz (مسموح من جوجل) بيتفك هنا بحد أقصى 2MB بعد الفك (ضد ملفات gzip المنفوخة).
     * أي محتوى مش gzip بيرجع زي ما هو؛ gzip بايظ أو أكبر من الحد = null.
     */
    public static function sitemapXml(string $raw): ?string
    {
        if (strncmp($raw, "\x1f\x8b", 2) !== 0) {
            return $raw;
        }
        if (!function_exists('gzdecode')) {
            return null;
        }
        $xml = @gzdecode($raw, 2000001);
        return is_string($xml) && strlen($xml) <= 2000000 ? $xml : null;
    }
    public static function sitemap(string $xml): array
    {
        $xml = self::sitemapXml($xml);
        if ($xml === null) {
            return ['state' => 'invalid','pages' => [],'sitemaps' => []];
        }
        if (strlen($xml) > 2000000 || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            return ['state' => 'invalid','pages' => [],'sitemaps' => []];
        }
        $old = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        try {
            $ok = $doc->loadXML($xml, LIBXML_NONET);
            if (!$ok) {
                return ['state' => 'invalid','pages' => [],'sitemaps' => []];
            }$root = $doc->documentElement;
            if (!$root || !in_array($root->localName, ['urlset','sitemapindex'], true)) {
                return ['state' => 'invalid','pages' => [],'sitemaps' => []];
            }$xp = new DOMXPath($doc);
            $nodes = $xp->query('/*/*[local-name()="'.($root->localName === 'urlset' ? 'url' : 'sitemap').'"]/*[local-name()="loc"]');
            $urls = [];
            foreach ($nodes as $node) {
                $u = trim($node->textContent);
                if (!self::key($u)) {
                    return ['state' => 'invalid','pages' => [],'sitemaps' => []];
                }$urls[$u] = true;
                if (count($urls) > 50000) {
                    return ['state' => 'limit','pages' => [],'sitemaps' => []];
                }
            }return ['state' => 'valid','pages' => $root->localName === 'urlset' ? array_keys($urls) : [],'sitemaps' => $root->localName === 'sitemapindex' ? array_keys($urls) : []];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
    }
    public static function analyze(array $snapshot, ?array $previous = null): array
    {
        $pages = $snapshot['pages'] ?? [];
        $coverage = $snapshot['coverage'] ?? [];
        $rows = [];
        $edges = [];
        $inbound = [];
        $currentPages = [];
        foreach ($pages as $p) {
            $url = self::key((string)($p['url'] ?? ''));
            if (!$url) {
                continue;
            }$currentPages[$url] = $p;
            $known = !empty($p['ok']);
            $robots = (string)($p['robots'] ?? '').' '.($p['robots_header'] ?? '');
            $restricted = (bool)preg_match('/\b(noindex|none)\b/i', $robots);
            $canonical = self::canonical((string)($p['canonical'] ?? ''), (string)($p['final_url'] ?? $url));
            $final = self::key((string)($p['final_url'] ?? ''));
            $issues = [];
            if ($restricted) {
                $issues[] = 'review_noindex_intent';
            }if (!$canonical) {
                $issues[] = 'canonical_not_observed';
            } elseif ($canonical !== $url) {
                $issues[] = 'review_alternate_canonical';
                $edges[$url] = $canonical;
            }
            if ($final && $final !== $url) {
                $issues[] = 'redirect_observed';
            }
            $rows[$url] = ['url' => $url,'http' => $p['http_status'] ?? $p['http'] ?? null,'title' => $p['title'] ?? '','canonical' => $canonical,'final_url' => $final,'indexability' => $known ? ($restricted ? 'restricted' : 'no_restriction_observed') : 'unknown','google_indexing' => 'not_measured','sitemap_membership' => 'unknown','issues' => $issues];
            foreach ($p['internal_links'] ?? $p['discovery_links'] ?? array_column($p['links'] ?? [], 'url') as $link) {
                $k = self::key((string)$link);
                if ($k && $k !== $url) {
                    $inbound[$k] = ($inbound[$k] ?? 0) + 1;
                }
            }
        }
        foreach ($rows as $url => $row) {
            $path = rtrim((string)parse_url($url, PHP_URL_PATH), '/') ?: '/';
            $sample = $snapshot['inbound'][$url] ?? $snapshot['inbound'][$path] ?? 0;
            $inbound[$url] = max($inbound[$url] ?? 0, (int)$sample);
        }
        $sitemapPages = $snapshot['discovery']['sitemap_pages'] ?? [];
        foreach ($sitemapPages as $url) {
            $key = self::key((string)$url);
            if ($key && isset($rows[$key])) {
                $rows[$key]['sitemap_membership'] = 'observed_in_sitemap';
            }
        }
        $cycles = [];
        foreach ($edges as $from => $to) {
            $seen = [];
            $path = [];
            $cursor = $from;
            while (isset($edges[$cursor]) && count($path) < 1000) {
                if (isset($seen[$cursor])) {
                    $cycle = array_slice($path, $seen[$cursor]);
                    $sort = $cycle;
                    sort($sort);
                    $cycles[implode('|', $sort)] = $cycle;
                    foreach ($cycle as $u) {
                        if (isset($rows[$u])) {
                            $rows[$u]['issues'][] = 'canonical_cycle';
                        }
                    }break;
                }$seen[$cursor] = count($path);
                $path[] = $cursor;
                $cursor = $edges[$cursor];
            }if (count($path) > 1 && isset($rows[$from])) {
                $rows[$from]['issues'][] = 'canonical_chain_observed';
            }
        }
        foreach ($rows as $u => &$r) {
            $r['observed_inbound_links'] = $inbound[$u] ?? 0;
            if (!$r['observed_inbound_links']) {
                $r['issues'][] = 'no_inbound_link_observed_in_sample';
            }if (isset($edges[$u],$rows[$edges[$u]]) && $rows[$edges[$u]]['indexability'] === 'restricted') {
                $r['issues'][] = 'canonical_target_restricted';
            }$r['issues'] = array_values(array_unique($r['issues']));
        }unset($r);
        $changes = [];
        if ($previous) {
            $old = [];
            foreach ($previous['pages'] ?? [] as $p) {
                if ($u = self::key((string)($p['url'] ?? ''))) {
                    $old[$u] = $p;
                }
            }
            foreach ($rows as $u => $r) {
                if (!isset($old[$u])) {
                    $changes[] = ['url' => $u,'change' => 'newly_observed'];
                    continue;
                }foreach (['title','canonical','robots','http_status','robots_header','final_url'] as $f) {
                    $before = $old[$u][$f] ?? null;
                    $current = $currentPages[$u][$f] ?? null;
                    if ($before !== $current) {
                        $changes[] = ['url' => $u,'change' => $f,'before' => $before,'after' => $current];
                    }
                }
            }
            foreach ($old as $u => $p) {
                if (!isset($rows[$u])) {
                    $changes[] = ['url' => $u,'change' => 'not_in_current_sample'];
                }
            }
        }
        return ['scope' => 'audited_sample','complete_site_coverage_proven' => ($coverage['complete_site_coverage_proven'] ?? false) === true,'audited' => count($rows),'coverage' => $coverage,'rows' => array_values($rows),'canonical_cycles' => array_values($cycles),'changes' => array_slice($changes, 0, 1000),'note' => 'Noindex and alternate canonicals need intent review. Missing sample links or URLs do not prove site-wide absence. Indexability observations do not establish Google indexing.'];
    }
}
