<?php

declare(strict_types=1);

namespace Tests\Feature\FaultIsolation;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Feature\FaultIsolation\Concerns\FaultIsolationFixtures;
use Tests\Feature\FaultIsolation\Concerns\RecoveryHarness;
use Tests\TestCase;

/**
 * WP-A1 (P09 G3): extension failures during a REAL application boot, observed in a child process that serves one
 * request. Covers NEW-02-D2-004 (a non-Throwable PHP fatal, here memory exhaustion, in plugin code must end in the
 * Core 503 without detail, as the Fault Isolation contract §3.1 and the developer docs state), TD-CORE-014 (a
 * provider boot() Throwable during the framework's own provider boot loop is not swallowed and never leaks detail)
 * and P07-NEW-003 (a route a plugin adds in a later booted callback on the reserved recovery prefix is refused in
 * the normal context).
 */
final class ExtensionFatalBootTest extends TestCase
{
    use FaultIsolationFixtures;
    use RecoveryHarness;

    protected function setUp(): void
    {
        $this->startRecoveryHarness();
        parent::setUp();
        $this->migrateFresh();
        $this->markInstalled();
        $this->setUpPluginRoot();
    }

    protected function tearDown(): void
    {
        $this->tearDownPluginRoot();
        $this->stopRecoveryHarness();
        parent::tearDown();
    }

    /**
     * An active plugin whose provider misbehaves only once a flag file exists, so activation (and its probe)
     * succeeds and the activation record matches; the child then boots it with the flag set.
     */
    private function activeTogglePlugin(string $prefix, string $registerCode, string $bootCode): array
    {
        $slug = $this->uniqueSlug($prefix);
        $studly = \Illuminate\Support\Str::studly($slug);
        $dir = $this->writePlugin($slug, ['version' => '1.0.0', 'providers' => ['Plugins\\'.$studly.'\\P1Provider']], [
            'src/P1Provider.php' => <<<PHP
<?php

namespace Plugins\\{$studly};

final class P1Provider extends \\Illuminate\\Support\\ServiceProvider
{
    public function register(): void
    {
        if (is_file(__DIR__.'/../ARMED')) {
            {$registerCode}
        }
    }

    public function boot(): void
    {
        if (is_file(__DIR__.'/../ARMED')) {
            {$bootCode}
        }
    }
}
PHP,
        ]);
        $this->assertTrue(app('cms.plugin_lifecycle')->activate($slug, $this->actor())->success, 'activation (probe) succeeds while unarmed');
        File::put($dir.DIRECTORY_SEPARATOR.'ARMED', '1');

        return [$slug, $dir];
    }

    /** @return array{status: string, body: string, stderr: string} */
    private function serve(string $path = '/', string $method = 'GET'): array
    {
        $env = [
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->dbFile, 'TN_CMS_INSTALLED' => 'true',
            'APP_URL' => 'http://fatal.test', 'APP_ENV' => 'local', 'APP_DEBUG' => 'true',
            // An HTTP request, not an artisan command: Laravel then renders fatals as an HTTP response.
            'APP_RUNNING_IN_CONSOLE' => 'false',
        ];
        $command = [...\Tests\Support\ChildPhp::command(), '-d', 'memory_limit=128M', '-d', 'display_errors=0', '-d', 'log_errors=0',
            base_path('tests/Fixtures/FaultIsolation/fatal_child.php'), $this->pluginsRoot, $path, $method];
        $process = new Process($command, base_path(), $env, null, 120);
        $process->run();
        preg_match('/STATUS (\S+)/', $process->getErrorOutput(), $m);

        return ['status' => $m[1] ?? 'none', 'body' => $process->getOutput(), 'stderr' => $process->getErrorOutput()];
    }

    private function assertCore503WithoutDetail(array $r, string ...$secrets): void
    {
        $context = 'status '.$r['status'].' body '.substr($r['body'], 0, 600).' stderr '.substr($r['stderr'], -600);
        $this->assertSame('503', $r['status'], $context);
        $this->assertStringContainsString('Service unavailable', $r['body'], $context);
        foreach ([...$secrets, 'Allowed memory size', 'P1Provider.php', 'Stack trace'] as $secret) {
            $this->assertStringNotContainsString($secret, $r['body'], 'no failure detail even with APP_DEBUG=true');
        }
    }

    public function test_a_memory_exhaustion_fatal_in_plugin_register_answers_the_core_503_without_detail(): void
    {
        $this->activeTogglePlugin('fatreg', "\$x = str_repeat('x', 512 * 1024 * 1024);", '');

        $this->assertCore503WithoutDetail($this->serve());
    }

    public function test_a_memory_exhaustion_fatal_in_plugin_boot_during_the_framework_boot_answers_the_core_503(): void
    {
        $this->activeTogglePlugin('fatboot', '', "\$x = str_repeat('x', 512 * 1024 * 1024);");

        $this->assertCore503WithoutDetail($this->serve());
    }

    public function test_a_throwing_plugin_boot_during_the_framework_boot_is_not_swallowed_and_leaks_nothing(): void
    {
        $this->activeTogglePlugin('thrboot', '', "throw new \\RuntimeException('boot exploded secret-detail');");

        $this->assertCore503WithoutDetail($this->serve(), 'secret-detail', 'boot exploded');
    }

    /**
     * A GET is shadowed by Core's frontend catch-all; a POST on the recovery login path (no catch-all, registered
     * outside the web group, so no CSRF) is what a plugin could use to collect recovery credentials in the normal
     * context (P07-NEW-003).
     */
    public function test_a_route_added_in_a_later_booted_callback_on_the_recovery_prefix_is_refused_in_the_normal_context(): void
    {
        $this->activeTogglePlugin('latert', '', "\$this->app->booted(static function (): void { \\Illuminate\\Support\\Facades\\Route::get('tncms-recovery/late', static fn () => 'plugin-owned-recovery-page'); \\Illuminate\\Support\\Facades\\Route::post('tncms-recovery/login', static fn () => 'plugin-owned-recovery-page'); });");

        foreach ([['/tncms-recovery/late', 'GET'], ['/tncms-recovery/login', 'POST']] as [$path, $method]) {
            $r = $this->serve($path, $method);

            $this->assertStringNotContainsString('plugin-owned-recovery-page', $r['body'], $method.' '.$path.' status '.$r['status']);
            $this->assertSame('404', $r['status'], $method.' '.$path.': '.substr($r['body'], 0, 300));
        }
    }

    /** Review R1 M1: a parameter route whose own URI is not under the prefix must not answer a request that is. */
    public function test_a_plugin_parameter_route_never_answers_a_request_under_the_recovery_prefix(): void
    {
        $this->activeTogglePlugin('paramr', '', "\\Illuminate\\Support\\Facades\\Route::post('{section}/login', static fn () => 'plugin-owned-recovery-page');");

        foreach (['/tncms-recovery/login', '/TNCMS-Recovery/login', '/tncms%2Drecovery/login'] as $path) {
            $r = $this->serve($path, 'POST');

            $this->assertStringNotContainsString('plugin-owned-recovery-page', $r['body'], $path.' status '.$r['status']);
            $this->assertSame('404', $r['status'], $path.': '.substr($r['body'], 0, 300));
        }

        $other = $this->serve('/members/login', 'POST');
        $this->assertStringContainsString('plugin-owned-recovery-page', $other['body'], 'the same route still answers outside the prefix (control)');
    }

    public function test_an_unarmed_plugin_serves_normally_in_the_child_harness(): void
    {
        [$slug, $dir] = $this->activeTogglePlugin('control', "\$x = str_repeat('x', 512 * 1024 * 1024);", '');
        File::delete($dir.DIRECTORY_SEPARATOR.'ARMED');

        $r = $this->serve();

        $this->assertNotSame('503', $r['status'], 'the harness itself does not produce the 503: '.substr($r['stderr'], -400));
        $this->assertStringNotContainsString('Service unavailable', $r['body']);
        $this->assertMatchesRegularExpression('/^(200|30\d)$/', $r['status'], 'the unarmed site serves its home page');
    }
}
