<?php

declare(strict_types=1);

namespace Tests\Feature\FaultIsolation;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\FaultIsolation\Concerns\RecoveryHarness;
use Tests\TestCase;
use TheNguyen\CMS\FaultIsolation\CoreOwnedExtensions;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext;

/**
 * P01-C C4: remaining negative acceptance cases (NAT-15, 20, 24, 37, 38, 39, 42) on independent
 * normal / recovery boots of one disposable SQLite file. Themes and published assets live in a
 * temp root; the shipped themes/default and public/ are never written.
 */
final class RecoveryAcceptanceTest extends TestCase
{
    use RecoveryHarness;

    private string $root = '';

    private \App\Models\User $owner;

    /** @var list<string> */
    private array $codes = [];

    protected function setUp(): void
    {
        $this->startRecoveryHarness();
        parent::setUp();
        $this->migrateFresh();
        $this->owner = $this->superAdmin();
        $this->codes = $this->kitFor($this->owner);
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p01c-acc-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->root.'/themes');
        File::ensureDirectoryExists($this->root.'/public-themes');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        try {
            parent::tearDown();
        } finally {
            $this->stopRecoveryHarness(); // never leave a trigger file behind, even if tearDown fails
        }
    }

    private function useRoots(): void
    {
        config(['cms.paths.themes' => $this->root.'/themes', 'cms.paths.theme_assets' => $this->root.'/public-themes']);
        app('cms.theme')->flushRegistry();
    }

    /** A manifest-matching fixture `default` whose PHP and every Blade file throw / write a marker. */
    private function trapDefault(): CoreOwnedExtensions
    {
        $dir = $this->root.'/themes/default';
        $trap = "<?php file_put_contents('".str_replace('\\', '/', $this->root)."/marker', 'ran', FILE_APPEND); throw new \\RuntimeException('trap');";
        foreach (['layouts/master', 'pages/page', 'posts/post', 'archives/index', 'errors/503'] as $view) {
            File::ensureDirectoryExists(dirname($dir.'/views/'.$view));
            File::put($dir.'/views/'.$view.'.blade.php', '@php '.substr($trap, 6).' @endphp');
        }
        File::put($dir.'/functions.php', $trap);
        File::put($dir.'/theme.json', (string) json_encode(['name' => 'Default', 'slug' => 'default', 'version' => '1.0.0', 'author' => 'Core']));

        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $files['themes/default/'.str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1))] = hash_file('sha256', $file->getPathname());
        }
        File::put($this->root.'/'.CoreOwnedExtensions::MANIFEST, (string) json_encode(['ownership' => ['replace_dirs' => ['themes/default']], 'files' => $files]));

        return new CoreOwnedExtensions($this->root);
    }

    private function recoverySession(): string
    {
        $r = $this->recoveryLogin('owner@recovery.test', $this->password, $this->codes[0]);
        $r->assertRedirect('/tncms-recovery');

        return (string) $this->sessionCookie($r);
    }

    public function test_ra5_switches_to_a_verified_default_without_running_theme_code_and_takes_effect_at_next_boot(): void
    {
        \Tests\Support\ProtectedSettingsFixture::set('theme.active', 'broken-x', 'string', ['autoload' => true, 'is_public' => true]);
        $this->enterRecoveryProcess();
        $this->useRoots();
        $this->app->instance('cms.core_owned_extensions', $this->trapDefault());
        $token = $this->recoverySession();

        $this->recoveryPost('/tncms-recovery/theme/fallback', $token)->assertRedirect('/tncms-recovery?r=theme_fallback');

        $this->assertSame('default', settings()->readCommitted('theme.active'));
        $this->assertFileDoesNotExist($this->root.'/marker', 'NAT-37: no theme PHP or Blade ran');
        $this->assertArrayNotHasKey('theme', app('view')->getFinder()->getHints(), 'no theme:: in the recovery process');
        $this->assertNotContains(str_replace('\\', '/', $this->root.'/themes/default/functions.php'), array_map(static fn ($f) => str_replace('\\', '/', $f), get_included_files()));
        $row = DB::table('cms_security_events')->where('action', 'theme.activate')->where('outcome', 'succeeded')->latest('id')->first();
        $state = json_decode((string) $row->after_state, true);
        $this->assertSame('fallback_switch', $state['operation']);
        $this->assertSame('recovery', $state['context']);

        // NAT-38: the next NORMAL boot applies the gate again; still hash-verified, so `default` runs.
        $this->enterNormalProcess();
        $this->useRoots();
        $this->app->instance('cms.core_owned_extensions', $this->trapDefault());
        $this->assertSame('default', app('cms.theme')->active()?->slug);

        // ...and with a modified tree (hash mismatch) the frontend is the Core 503, never unvalidated code.
        File::append($this->root.'/themes/default/theme.json', ' ');
        $this->app->instance('cms.core_owned_extensions', new CoreOwnedExtensions($this->root));
        app('cms.theme')->flushRegistry();
        $this->assertNull(app('cms.theme')->active());
    }

    public function test_ra5_refuses_without_a_release_manifest_and_for_a_modified_default(): void
    {
        $this->enterRecoveryProcess();
        $this->useRoots();
        $core = $this->trapDefault();
        File::append($this->root.'/themes/default/views/pages/page.blade.php', 'x'); // NAT-41: drift
        $this->app->instance('cms.core_owned_extensions', $core);
        $token = $this->recoverySession();
        $before = settings()->readCommitted('theme.active');

        $this->recoveryPost('/tncms-recovery/theme/fallback', $token)->assertRedirect('/tncms-recovery?r=refused');

        $this->app->instance('cms.core_owned_extensions', new CoreOwnedExtensions($this->root.'/none')); // NAT-42
        $this->recoveryPost('/tncms-recovery/theme/fallback', $token)->assertRedirect('/tncms-recovery?r=refused');
        $this->assertSame($before, settings()->readCommitted('theme.active'));
    }

    public function test_recovery_denials_render_only_core_views_even_with_a_throwing_theme_error_view(): void
    {
        $this->enterRecoveryProcess();
        $this->useRoots();
        $this->trapDefault();

        $r = $this->get('/');
        $r->assertStatus(503);
        $this->assertFileDoesNotExist($this->root.'/marker', 'NAT-20');
    }

    public function test_core_writers_cannot_create_the_trigger(): void
    {
        $this->enterNormalProcess();
        $zipPath = $this->root.'/evil.zip';
        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('evil/plugin.json', (string) json_encode(['name' => 'E', 'slug' => 'evil', 'version' => '1', 'author' => 'x']));
        $zip->addFromString('evil/../../.tncms-recovery', 'x');
        $zip->addFromString('../.tncms-recovery', 'x');
        $zip->close();
        config(['cms.paths.plugins' => $this->root.'/plugins']);
        File::ensureDirectoryExists($this->root.'/plugins');

        $result = app('cms.extension_installer')->installPluginFromZip($zipPath, false, actor: \Tests\Support\TrustedLifecycle::actor());

        $this->assertFalse($result->success);
        $this->assertFileDoesNotExist($this->triggerFile(), 'NAT-15: ZIP traversal cannot plant the trigger');
        $this->assertFalse(RecoveryContext::triggerPresent());
        // The trigger lies outside every filesystem disk root and public/.
        foreach (array_keys((array) config('filesystems.disks')) as $disk) {
            $root = (string) config('filesystems.disks.'.$disk.'.root', '');
            if ($root !== '') {
                $this->assertStringStartsNotWith(str_replace('\\', '/', realpath($root) ?: $root), str_replace('\\', '/', $this->triggerFile()));
            }
        }
        $this->assertStringStartsNotWith(str_replace('\\', '/', public_path()), str_replace('\\', '/', $this->triggerFile()));
    }

    public function test_recovery_still_works_after_config_and_event_caches_were_built_in_the_normal_context(): void
    {
        $relative = 'storage/framework/testing/p01c-acc-cache-'.bin2hex(random_bytes(3));
        $abs = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
        File::ensureDirectoryExists($abs);
        foreach (['APP_CONFIG_CACHE' => $relative.'/config.php', 'APP_EVENTS_CACHE' => $relative.'/events.php'] as $k => $v) {
            $this->envBackup[$k] = [$_ENV[$k] ?? null, $_SERVER[$k] ?? null, getenv($k)];
            $_ENV[$k] = $_SERVER[$k] = $v;
            putenv($k.'='.$v);
        }

        try {
            $this->enterNormalProcess();
            $this->assertSame(0, Artisan::call('config:cache'));
            $this->assertSame(0, Artisan::call('event:cache'));
            $this->assertFileExists($abs.'/config.php');

            $this->enterRecoveryProcess(); // NAT-24
            $this->assertTrue(app()->configurationIsCached());
            $this->assertFalse(app()->eventsAreCached(), 'the event cache is ignored in recovery');
            $this->get('/tncms-recovery/login')->assertOk();
            $this->recoverySession();
        } finally {
            File::deleteDirectory($abs);
        }
    }
}
