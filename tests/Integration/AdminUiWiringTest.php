<?php

use PHPUnit\Framework\TestCase;

/**
 * فحص ثابت لزراير لوحة الأدمن: أي مسار /api/admin/* مكتوب في JS أو في HTML الكنترولر لازم يكون له
 * مسار فعلي في app/routes (وإلا الزرار بيبان ميت)، ومفيش رفع ملفات/POST بـ fetch() خام من غير توكن CSRF.
 */
final class AdminUiWiringTest extends TestCase
{
    /** @return list<string> */
    private static function routePaths(): array
    {
        $root = dirname(__DIR__, 2);
        $paths = [];
        foreach (['app/routes/api.php', 'app/routes/web.php'] as $file) {
            $inAdmin = false;
            foreach (file($root . '/' . $file) as $line) {
                if (strpos($line, "group('/api/admin'") !== false) {
                    $inAdmin = true;
                } elseif ($inAdmin && preg_match('/^\}/', $line)) {
                    $inAdmin = false;
                }
                if (preg_match('/\$router->(?:get|post|put|patch|delete|any)\(\s*\'([^\']+)\'/', $line, $m)) {
                    $p = $m[1];
                    if ($inAdmin && strpos($p, '/api/') !== 0) {
                        $p = '/api/admin' . $p;
                    }
                    $paths[] = rtrim($p, '/');
                }
            }
        }
        return $paths;
    }

    /** @return list<string> */
    private static function adminSources(): array
    {
        $root = dirname(__DIR__, 2);
        return array_merge(
            glob($root . '/public_html/assets/js/admin-*.js') ?: [],
            glob($root . '/app/Controllers/Admin*.php') ?: []
        );
    }

    public function testEveryAdminApiUrlInTheUiHasARoute(): void
    {
        $routes = self::routePaths();
        $missing = [];
        foreach (self::adminSources() as $file) {
            $src = (string) file_get_contents($file);
            preg_match_all('#[\'"`](/api/admin/[A-Za-z0-9_\-/{}\$\.]*)#', $src, $m);
            foreach (array_unique($m[1]) as $url) {
                $u = rtrim((string) preg_replace('/\$\{[^}]*\}/', '1', $url), '/');
                $ok = false;
                foreach ($routes as $p) {
                    $re = '#^' . preg_replace('/\\\{[a-z_]+\\\}/i', '[^/]+', preg_quote($p, '#')) . '$#';
                    if (preg_match($re, $u) || strpos($p, $u . '/') === 0) {
                        $ok = true;
                        break;
                    }
                }
                if (!$ok) {
                    $missing[] = basename($file) . ' → ' . $url;
                }
            }
        }
        $this->assertSame([], $missing, "مسارات أدمن في الواجهة من غير route:\n" . implode("\n", $missing));
    }

    public function testAdminUploadsGoThroughFetchJsonWithCsrf(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Controllers/AdminController.php');
        $this->assertDoesNotMatchRegularExpression(
            "#await fetch\('/api/admin/branding/#",
            $src,
            'رفع الشعار/الأيقونة لازم يعدّي على fetchJSON (توكن CSRF + رسالة خطأ مفهومة)'
        );
    }

    public function testAdminPagesApiHelperSendsCsrfThroughPanelFetchJson(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public_html/assets/js/admin-pages.js');
        $this->assertStringContainsString('P.fetchJSON(url', $js);
    }
}
