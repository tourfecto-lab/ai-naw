<?php

/** Site-bound, reproducible Django/Wagtail connector download. Never executes customer code. */
final class DjangoConnectorBundle
{
    private const PREFIX = 'tourfecto-django-connector/';
    private const MAX_FILE_BYTES = 262144;
    private const MAX_ARCHIVE_BYTES = 4194304;

    /** Explicit production allowlist: test fixtures, local settings and bytecode never enter customer archives. */
    public const SOURCE_FILES = [
        'pyproject.toml',
        'README.md',
        'tourfecto_connector/__init__.py',
        'tourfecto_connector/apps.py',
        'tourfecto_connector/conf.py',
        'tourfecto_connector/rules.py',
        'tourfecto_connector/outcomes.py',
        'tourfecto_connector/html.py',
        'tourfecto_connector/middleware.py',
        'tourfecto_connector/views.py',
        'tourfecto_connector/urls.py',
        'tourfecto_connector/checks.py',
        'tourfecto_connector/management/__init__.py',
        'tourfecto_connector/management/commands/__init__.py',
        'tourfecto_connector/management/commands/tourfecto_refresh.py',
        'tourfecto_connector/templates/tourfecto_connector/article.html',
        'tourfecto_connector/templates/tourfecto_connector/index.html',
    ];

    /**
     * $sourceRoot is a trusted local path, injectable only for packaging tests. No request value selects files.
     * The read token belongs to this website only. Global encryption keys and provider credentials are never bundled.
     *
     * @return array<string,string>
     */
    public static function files(int $websiteId, string $appUrl, string $siteUrl, ?string $sourceRoot = null): array
    {
        if ($websiteId < 1) throw new InvalidArgumentException('A website is required.');
        if (!defined('ENCRYPTION_KEY') || !is_string(ENCRYPTION_KEY) || trim(ENCRYPTION_KEY) === '') {
            throw new RuntimeException('The platform signing key is not configured.');
        }
        $site = self::siteOrigin($siteUrl);
        $platform = self::httpsUrl($appUrl, false);
        $sourceRoot = $sourceRoot ?? dirname(__DIR__, 3) . '/connectors/django';
        $root = realpath($sourceRoot);
        if ($root === false || !is_dir($root) || is_link($sourceRoot)) throw new RuntimeException('Django connector source unavailable.');

        $files = [];
        foreach (self::SOURCE_FILES as $relative) {
            $current = $root;
            foreach (explode('/', $relative) as $part) {
                $current .= DIRECTORY_SEPARATOR . $part;
                if (is_link($current)) throw new RuntimeException('Connector source cannot contain symbolic links.');
            }
            $path = realpath($current);
            if ($path === false || !is_file($path) || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('Django connector source incomplete.');
            }
            $size = filesize($path);
            if ($size === false || $size > self::MAX_FILE_BYTES) throw new RuntimeException('Connector source exceeds the packaging limit.');
            $bytes = file_get_contents($path);
            if ($bytes === false || strlen($bytes) > self::MAX_FILE_BYTES) throw new RuntimeException('Connector source could not be read.');
            $files[self::PREFIX . $relative] = $bytes;
        }

        $settings = ['TOURFECTO_SEO' => [
            'SITE_URL' => $site,
            'RULES_URL' => $platform . '/index.php?__tf_api=%2Fapi%2Fedge%2Frules',
            'TOKEN' => EdgeRules::token($websiteId),
            'CACHE_ALIAS' => 'tourfecto',
            'MAX_STALE_SECONDS' => 900,
            'GUIDES_ENABLED' => false,
            'ARTICLE_TEMPLATE' => '',
            'INDEX_TEMPLATE' => '',
        ]];
        $files[self::PREFIX . 'tourfecto-settings.example.json'] = json_encode($settings, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . "\n";
        $files[self::PREFIX . 'INSTALL-SITE.md'] = self::instructions($site);
        ksort($files);
        $checksums = '';
        foreach ($files as $name => $bytes) $checksums .= hash('sha256', $bytes) . '  ' . substr($name, strlen(self::PREFIX)) . "\n";
        $files[self::PREFIX . 'SHA256SUMS.txt'] = $checksums;
        return $files;
    }

    /** Minimal uncompressed ZIP writer. No ZipArchive extension, shell command or temporary public file is needed. */
    public static function archive(array $files): string
    {
        if ($files === [] || count($files) > 100) throw new InvalidArgumentException('Invalid connector archive.');
        ksort($files);
        $local = '';
        $central = '';
        foreach ($files as $name => $bytes) {
            if (!is_string($name) || !is_string($bytes) || strlen($name) > 240 ||
                !preg_match('~^tourfecto-django-connector/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_][A-Za-z0-9_.-]*$~D', $name) ||
                preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $name) || strlen($bytes) > self::MAX_FILE_BYTES) {
                throw new InvalidArgumentException('Invalid connector archive entry.');
            }
            if (strlen($local) + strlen($central) + strlen($bytes) > self::MAX_ARCHIVE_BYTES) throw new RuntimeException('Connector archive exceeds the packaging limit.');
            $offset = strlen($local);
            $size = strlen($bytes);
            $crc = crc32($bytes);
            // Fixed DOS date 1980-01-01 and UTF-8 names make identical source/config downloads byte-for-byte reproducible.
            $local .= "PK\x03\x04" . pack('vvvvvVVVvv', 20, 0x0800, 0, 0, 0x0021, $crc, $size, $size, strlen($name), 0) . $name . $bytes;
            $central .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', 20, 20, 0x0800, 0, 0, 0x0021, $crc, $size, $size, strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        }
        return $local . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($central), strlen($local), 0);
    }

    /** Same origin constraints as the connector's deployment checks. */
    public static function siteOrigin(string $url): string
    {
        return self::httpsUrl($url, true);
    }

    private static function httpsUrl(string $raw, bool $originOnly): string
    {
        if ($raw === '' || preg_match('/[\x00-\x20\x7f<>"\'\\\\]/', $raw)) throw new InvalidArgumentException('HTTPS website and platform URLs are required.');
        $parts = parse_url($raw);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('HTTPS website and platform URLs are required.');
        }
        $host = strtolower($parts['host']);
        if (preg_match('/(?:^|\.)(?:localhost|local|internal)$/iD', $host)) throw new InvalidArgumentException('A public website hostname is required.');
        $publicIp = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if ($publicIp === false && (!str_contains($host, '.') || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
            throw new InvalidArgumentException('A public website hostname is required.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false && $publicIp === false) throw new InvalidArgumentException('A public website hostname is required.');
        $port = (int) ($parts['port'] ?? 443);
        if ($port !== 443) throw new InvalidArgumentException('HTTPS port 443 is required.');
        $url = 'https://' . $host . ($port === 443 ? '' : ':' . $port);
        return $url . ($originOnly ? '' : rtrim((string) ($parts['path'] ?? ''), '/'));
    }

    private static function instructions(string $site): string
    {
        return "# Install the connector for {$site}\n\n"
            . "This private archive contains a read-only token for this website. Keep the JSON settings outside the public web root, readable only by the application owner. Never paste TOKEN into templates, browser JavaScript, a public repository or support logs.\n\n"
            . "1. Read README.md and verify SHA256SUMS.txt before installation. Install this package in the website's Python environment with `python -m pip install .`.\n"
            . "2. Move tourfecto-settings.example.json to a private settings location and load its TOURFECTO_SEO object into Django settings using json.load. Add tourfecto_connector to INSTALLED_APPS. In the request middleware list, place TourfectoSeoMiddleware BEFORE SessionMiddleware/CsrfViewMiddleware/AuthenticationMiddleware and AFTER SecurityMiddleware/GZipMiddleware/ConditionalGetMiddleware if used, as shown in README.md.\n"
            . "3. Configure a shared cache alias named tourfecto. LocMemCache and DummyCache are rejected because the scheduled refresh and website processes must see the same approved rules. For one server, a private FileBasedCache directory shared by every worker is sufficient; use an existing Redis/Memcached shared cache for several servers. Example in settings.py:\n\n"
            . "```python\nimport os\n\nCACHES['tourfecto'] = {\n    'BACKEND': 'django.core.cache.backends.filebased.FileBasedCache',\n    'LOCATION': os.environ['TOURFECTO_CACHE_DIR'],  # private directory outside the web root\n}\n```\n\n"
            . "4. Run `python manage.py check` and `python manage.py tourfecto_refresh`. Schedule the refresh command every minute. Rules are pulled by that command; visitor requests never contact the platform. If approved rules expire, the connector leaves the site's original HTML unchanged.\n"
            . "5. Initially GUIDES_ENABLED is false. To publish approved guides, provide the documented article/index templates extending your site's own base template, mount the documented guides URLs, test that the namespace is free, then explicitly enable guides. This connector does not write Wagtail page records.\n"
            . "6. Verify a public page's raw HTML and then use Check connection in Tourfecto. Test forms, bookings, login, cookies, existing schema and undoing an approved change before enabling production automation. Installation alone publishes no article or metadata rule. If the website serves both www and the bare hostname, explicitly configure its owner-approved ALLOWED_HOST_ALIASES as documented.\n\n"
            . "The archive only configures this website. It does not change Google or Meta OAuth settings, authenticate to Wagtail administration or deploy itself to the website.\n";
    }
}
