<?php

/** Combine applicable robots meta and HTTP directives; restrictive rules take precedence. */
final class SeoIndexability
{
    /** @return array{noindex:bool,nofollow:bool,sources:array} */
    public static function inspect(string $html, array $headers = [], string $agent = 'googlebot'): array
    {
        $values = []; $sources = []; $doc = new DOMDocument();
        $old = libxml_use_internal_errors(true);
        try {
            if ($html !== '' && $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET)) {
                foreach ($doc->getElementsByTagName('meta') as $meta) {
                    $name = strtolower(trim($meta->getAttribute('name')));
                    if ($name === 'robots' || $name === strtolower($agent)) {
                        $values[] = $meta->getAttribute('content'); $sources[] = 'meta:' . $name;
                    }
                }
            }
        } finally { libxml_clear_errors(); libxml_use_internal_errors($old); }
        foreach ($headers as $name => $header) {
            if (strtolower((string) $name) !== 'x-robots-tag') continue;
            $lines = [];
            foreach ((array) $header as $value) $lines = array_merge($lines, preg_split('/\R/', (string) $value) ?: []);
            foreach ($lines as $line) {
                $scope = null;
                foreach (explode(',', (string) $line) as $directive) {
                    $directive = trim($directive);
                    if (preg_match('/^([a-z0-9_*.-]+)\s*:\s*(.*)$/i', $directive, $m) && !in_array(strtolower($m[1]), ['unavailable_after', 'max-snippet', 'max-video-preview', 'max-image-preview'], true)) {
                        $scope = strtolower($m[1]); $directive = $m[2];
                    }
                    if ($scope === null || $scope === '*' || $scope === strtolower($agent)) { $values[] = $directive; $sources[] = 'header:x-robots-tag'; }
                }
            }
        }
        $directives = preg_split('/[\s,;]+/', strtolower(implode(',', $values)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return ['noindex' => in_array('noindex', $directives, true) || in_array('none', $directives, true), 'nofollow' => in_array('nofollow', $directives, true) || in_array('none', $directives, true), 'sources' => array_values(array_unique($sources))];
    }
}
