<?php

use PHPUnit\Framework\TestCase;

/** كل endpoint وصفات الأتمتة: لازم تسجيل دخول، والتعديل لازم CSRF، وكل الراوتس والـ cron متسجّلين. */
final class AutomationRecipesEndpointsTest extends TestCase
{
    private function body(string $method): string
    {
        $r = new ReflectionMethod(AutomationRecipesController::class, $method);
        $lines = file($r->getFileName());
        return implode('', array_slice($lines, $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1));
    }

    public function testEveryApiEndpointRequiresAuthAndMutationsRequireCsrf(): void
    {
        foreach (['overview', 'dryRun', 'runs', 'why'] as $m) {
            $this->assertStringContainsString('isAuthenticated()', $this->body($m), $m);
            $this->assertStringNotContainsString('verifyCsrf', $this->body($m), "$m is read-only");
        }
        foreach (['toggle', 'saveContent', 'resume', 'saveSettings'] as $m) {
            $b = $this->body($m);
            $this->assertStringContainsString('isAuthenticated()', $b, $m);
            $this->assertStringContainsString('verifyCsrf()', $b, "$m must verify CSRF");
            $this->assertStringContainsString('$this->uid()', $b, "$m must scope to the account");
        }
    }

    public function testRoutesAndCronAreRegistered(): void
    {
        $api = (string) file_get_contents(dirname(__DIR__, 2) . '/app/routes/api.php');
        $web = (string) file_get_contents(dirname(__DIR__, 2) . '/app/routes/web.php');
        foreach (["'/api/automation/recipes'", "'/api/automation/recipes/{key}/toggle'", "'/api/automation/recipes/{key}/content'", "'/api/automation/recipes/{key}/resume'",
            "'/api/automation/recipes/{key}/dry-run'", "'/api/automation/settings'", "'/api/automation/runs'", "'/api/automation/why'"] as $route) {
            $this->assertStringContainsString($route, $api);
        }
        $this->assertStringContainsString("'/automation/recipes'", $web);
        $this->assertStringContainsString("'/automation/runs'", $web);
        $this->assertStringNotContainsString('/api/automation/{key}', $api);
        $sched = (string) file_get_contents(dirname(__DIR__, 2) . '/cron/schedule.php');
        $this->assertStringContainsString("process_automation_recipes.php", $sched);
        $this->assertFileExists(dirname(__DIR__, 2) . '/cron/process_automation_recipes.php');
    }

    public function testNoRecipeCanSendMetaMessagesOrPost(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Services/Automation/AutomationRecipeEngine.php');
        foreach (['WhatsApp', 'Messenger', 'MetaSocialAPI', 'Instagram', 'GoogleBusiness'] as $bad) {
            $this->assertStringNotContainsString($bad, $src, "recipe engine must not touch $bad");
        }
    }
}
