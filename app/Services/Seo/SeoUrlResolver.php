<?php

/** Resolve public HTTP references without changing query or path identity (RFC 3986). */
final class SeoUrlResolver
{
    public static function resolve(string $base, string $reference): ?string
    {
        $reference = trim(html_entity_decode($reference, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (preg_match('/[\x00-\x20\\\\]/', $reference)) return null;
        $b = parse_url($base);
        $r = parse_url($reference);
        if (!$b || $r === false || empty($b['host']) || !in_array(strtolower($b['scheme'] ?? ''), ['http', 'https'], true)) return null;
        if (isset($r['user']) || isset($r['pass'])) return null;
        if (isset($r['scheme'])) {
            if (!in_array(strtolower($r['scheme']), ['http', 'https'], true) || empty($r['host'])) return null;
            $target = $r;
            $target['path'] = self::removeDotSegments($r['path'] ?? '');
        } elseif (isset($r['host'])) {
            $target = $r + ['scheme' => $b['scheme']];
            $target['path'] = self::removeDotSegments($r['path'] ?? '');
        } else {
            $target = array_intersect_key($b, array_flip(['scheme', 'host', 'port']));
            if (($r['path'] ?? '') === '') {
                $target['path'] = $b['path'] ?? '';
                if (isset($r['query'])) $target['query'] = $r['query'];
                elseif (isset($b['query'])) $target['query'] = $b['query'];
            } else {
                $path = $r['path'];
                if ($path[0] !== '/') {
                    $basePath = $b['path'] ?? '';
                    $path = ($basePath === '' ? '/' : substr($basePath, 0, (int) strrpos($basePath, '/') + 1)) . $path;
                }
                $target['path'] = self::removeDotSegments($path);
                if (isset($r['query'])) $target['query'] = $r['query'];
            }
            if (isset($r['fragment'])) $target['fragment'] = $r['fragment'];
        }
        if (empty($target['host'])) return null;
        return strtolower($target['scheme']) . '://' . $target['host']
            . (isset($target['port']) ? ':' . $target['port'] : '') . ($target['path'] ?? '')
            . (isset($target['query']) ? '?' . $target['query'] : '')
            . (isset($target['fragment']) ? '#' . $target['fragment'] : '');
    }

    private static function removeDotSegments(string $path): string
    {
        $output = '';
        while ($path !== '') {
            if (str_starts_with($path, '../')) $path = substr($path, 3);
            elseif (str_starts_with($path, './')) $path = substr($path, 2);
            elseif (str_starts_with($path, '/./')) $path = substr($path, 2);
            elseif ($path === '/.') $path = '/';
            elseif (str_starts_with($path, '/../') || $path === '/..') {
                $path = substr($path, 3) ?: '/';
                $output = (string) preg_replace('#/?[^/]*$#', '', $output);
            } elseif ($path === '.' || $path === '..') $path = '';
            else {
                preg_match('#^/?[^/]*#', $path, $match);
                $output .= $match[0];
                $path = substr($path, strlen($match[0]));
            }
        }
        return $output;
    }
}
