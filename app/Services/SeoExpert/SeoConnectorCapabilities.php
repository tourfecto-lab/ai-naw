<?php

/** Public connector observations describe capabilities, never authentication or successful publication. */
final class SeoConnectorCapabilities
{
    public static function observed(array $page): bool
    {
        return !empty($page['ok']) && ($page['connector_version'] ?? '') === '4';
    }

    public static function platform(array $page): string
    {
        if (!self::observed($page)) return 'unknown';
        $explicit = $page['connector_platform'] ?? null;
        if (array_key_exists('connector_platform', $page) && !in_array($explicit, ['django', 'php', 'wordpress'], true)) return 'unknown';
        // Imported WordPress images or legacy asset paths do not override a current Django adapter.
        if ($explicit === 'django') return 'django';
        if (!empty($page['wordpress'])) return 'wordpress';
        // Older PHP connectors predate the platform marker. Preserve their existing protocol.
        return $explicit ?? 'php';
    }

    public static function features(array $page): array
    {
        $raw = $page['connector_features'] ?? '';
        if (!is_string($raw) || strlen($raw) > 200) return [];
        $tokens = preg_split('/\s+/', trim($raw)) ?: [];
        return array_values(array_unique(array_intersect($tokens, ['body', 'links', 'guides'])));
    }

    public static function canPublishGuides(array $page): bool
    {
        if (!self::observed($page)) return false;
        $platform = self::platform($page);
        if ($platform === 'php') return true;
        return $platform === 'django'
            && in_array('guides', self::features($page), true)
            && in_array($page['guide_layout'] ?? '', ['site', 'configured'], true);
    }

    public static function publishingObservation(array $page): array
    {
        $platform = self::platform($page);
        if ($platform !== 'django') return ['state' => 'not_connected'];
        return [
            'state' => self::canPublishGuides($page) ? 'publicly_observed' : 'needs_configuration',
            'platform' => 'django',
            'transport' => 'connector',
            'authenticated' => false,
            'note' => self::canPublishGuides($page)
                ? 'The public Django connector advertises themed /guides/ pages. This is a capability observation, not authentication or proof that an article is published. Each approved article is verified at its public URL.'
                : self::missingGuidesReason(),
        ];
    }

    public static function missingGuidesReason(): string
    {
        return 'The Django connector can apply metadata, but article publishing needs its explicit /guides/ URL include and configured site article/index templates. Enable and test those routes, refresh the rules, then request another execution. No article was published.';
    }
}
