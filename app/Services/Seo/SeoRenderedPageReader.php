<?php
require_once __DIR__ . '/../../Security/SafeHttp.php';

/** Optional local renderer. Publication verification always uses the original server HTML. */
final class SeoRenderedPageReader
{
    private $runner;
    public function __construct(?callable $runner = null) { $this->runner = $runner; }

    public function read(string $url): array
    {
        $fallback = ['ok' => false, 'state' => 'disabled', 'http' => 0, 'html' => '',
            'headers' => [], 'final_url' => $url, 'blocked_requests' => 0, 'error' => null];
        if (getenv('SEO_JS_RENDER_ENABLED') !== '1') return $fallback;
        $parts = parse_url($url);
        if (strlen($url) > 1800 || isset($parts['user']) || isset($parts['pass']) || !SafeHttp::check($url)['ok']) {
            return array_replace($fallback, ['state' => 'blocked', 'error' => 'unsafe_url']);
        }
        try {
            $raw = $this->runner ? ($this->runner)($url) : $this->process($url);
            if (!is_string($raw) || strlen($raw) > 1500000) throw new RuntimeException('renderer_output');
            $result = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            $final = is_string($result['final_url'] ?? null) ? $result['final_url'] : '';
            $target = parse_url($final);
            if (empty($result['ok']) || !is_string($result['html'] ?? null) || $result['html'] === ''
                || strlen($result['html']) > 1400000 || (int) ($result['http'] ?? 0) !== 200
                || !$target || isset($target['user']) || isset($target['pass'])
                || strtolower($target['host'] ?? '') !== strtolower($parts['host'] ?? '')
                || ($target['scheme'] ?? '') !== ($parts['scheme'] ?? '')
                || ($target['port'] ?? null) !== ($parts['port'] ?? null)
                || !SafeHttp::check($final)['ok']) throw new RuntimeException('renderer_response');
            $headers = [];
            foreach ((array) ($result['headers'] ?? []) as $name => $value) {
                if (is_string($value) && preg_match('/^[a-z0-9-]+$/i', (string) $name)
                    && strlen($value) < 8000 && !str_contains($value, "\r")) $headers[strtolower($name)] = $value;
            }
            return ['ok' => true, 'state' => 'rendered', 'http' => 200, 'html' => $result['html'],
                'headers' => $headers, 'final_url' => $final,
                'blocked_requests' => max(0, (int) ($result['blocked_requests'] ?? 0)), 'error' => null];
        } catch (Throwable $e) {
            return array_replace($fallback, ['state' => 'unavailable', 'error' => 'renderer_unavailable']);
        }
    }

    private function process(string $url): string
    {
        if (!function_exists('proc_open')) throw new RuntimeException('process_unavailable');
        $node = getenv('SEO_JS_RENDER_NODE') ?: 'node';
        if ($node !== 'node' && (!str_starts_with($node, '/') || !is_executable($node))) throw new RuntimeException('node_unavailable');
        $script = dirname(__DIR__, 3) . '/tools/seo-render/render.mjs';
        // Do not pass application/database/provider credentials to the renderer or browser.
        $environment = [];
        foreach (['PATH','HOME','TMPDIR','HTTP_PROXY','HTTPS_PROXY','ALL_PROXY','NO_PROXY','http_proxy','https_proxy','all_proxy','no_proxy',
            'SSL_CERT_FILE','CURL_CA_BUNDLE','NODE_EXTRA_CA_CERTS','PLAYWRIGHT_BROWSERS_PATH','SEO_RENDER_CHROMIUM_PATH'] as $key) {
            $value = getenv($key); if ($value !== false) $environment[$key] = $value;
        }
        $process = proc_open([$node, $script], [0 => ['pipe','r'],1 => ['pipe','w'],2 => ['pipe','w']], $pipes, dirname($script), $environment);
        if (!is_resource($process)) throw new RuntimeException('process_unavailable');
        $output = ''; $deadline = microtime(true) + 18;
        try {
            fwrite($pipes[0], json_encode(['url' => $url], JSON_THROW_ON_ERROR)); fclose($pipes[0]);
            stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
            do {
                $output .= stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);
                if (strlen($output) > 1500000 || microtime(true) >= $deadline) throw new RuntimeException('renderer_budget');
                $status = proc_get_status($process);
                if (!$status['running']) { $output .= stream_get_contents($pipes[1]); break; }
                usleep(10000);
            } while (true);
            if (strlen($output) > 1500000) throw new RuntimeException('renderer_budget');
            return $output;
        } finally {
            $status = proc_get_status($process);
            if ($status['running']) proc_terminate($process, 9);
            foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
            proc_close($process);
        }
    }
}
