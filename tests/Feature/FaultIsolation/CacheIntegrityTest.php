<?php

declare(strict_types=1);

namespace Tests\Feature\FaultIsolation;

use Tests\Feature\FaultIsolation\Concerns\RecoveryHarness;
use Tests\TestCase;
use TheNguyen\CMS\FaultIsolation\CacheFingerprint;

/**
 * P01-C C3: route/config cache integrity (§6, R3, R8, AR-13; NAT-18 cache variant, NAT-24).
 * The cache paths are redirected to a temp directory; the worktree's bootstrap/cache is untouched.
 */
final class CacheIntegrityTest extends TestCase
{
    use RecoveryHarness;

    private string $cacheDir = '';

    protected function setUp(): void
    {
        $this->startRecoveryHarness();
        // Laravel treats only '/'-prefixed cache paths as absolute (not "C:\\"), so use a base-relative path.
        $relative = 'storage/framework/testing/p01c-cache-'.bin2hex(random_bytes(4));
        $this->cacheDir = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
        mkdir($this->cacheDir, 0o777, true);
        foreach (['APP_ROUTES_CACHE' => $relative.'/routes-v7.php', 'APP_CONFIG_CACHE' => $relative.'/config.php'] as $k => $v) {
            $this->envBackup[$k] = [$_ENV[$k] ?? null, $_SERVER[$k] ?? null, getenv($k)];
            $_ENV[$k] = $_SERVER[$k] = $v;
            putenv($k.'='.$v);
        }
        parent::setUp();
        $this->migrateFresh();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->stopRecoveryHarness(); // never leave a trigger file behind, even if tearDown fails
        }
        (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->cacheDir);
    }

    public function test_a_route_cache_without_a_matching_fingerprint_is_never_used(): void
    {
        // A "cached" route table that would serve a removed plugin's closure (E3): must be ignored.
        file_put_contents($this->cacheDir.'/routes-v7.php', "<?php\nthrow new \\RuntimeException('stale route cache loaded');\n");

        $this->enterNormalProcess();

        $this->assertSame(str_replace('\\', '/', $this->cacheDir.'/routes-v7.php'), str_replace('\\', '/', app()->getCachedRoutesPath()));
        $this->assertFalse(app()->routesAreCached());
        $this->assertNotSame(500, $this->get('/')->getStatusCode());
    }

    public function test_the_fingerprint_follows_the_eligible_extension_state(): void
    {
        $this->enterNormalProcess();
        file_put_contents($this->cacheDir.'/routes-v7.php', '<?php return [];');
        CacheFingerprint::record($this->cacheDir.'/routes-v7.php');
        $this->assertTrue(CacheFingerprint::matches($this->cacheDir.'/routes-v7.php'));

        // The committed theme changes (another record): the old fingerprint no longer matches.
        (new \ReflectionMethod(\TheNguyen\CMS\Services\SettingsManager::class, 'write'))->invoke(app('cms.settings'), 'extensions.theme_activation_record', ['slug' => 'default', 'version' => 'x', 'manifest_sha256' => 'y'], 'array', ['autoload' => true, 'is_public' => false]);
        settings()->clearCache();
        app('cms.theme')->flushRegistry();
        $this->assertFalse(CacheFingerprint::matches($this->cacheDir.'/routes-v7.php'));
    }

    public function test_a_recovery_process_never_uses_a_route_cache_even_with_a_matching_fingerprint(): void
    {
        $this->enterNormalProcess();
        file_put_contents($this->cacheDir.'/routes-v7.php', "<?php\nthrow new \\RuntimeException('cache loaded in recovery');\n");
        CacheFingerprint::record($this->cacheDir.'/routes-v7.php');

        $this->enterRecoveryProcess();

        $this->assertFalse(app()->routesAreCached());
        $this->get('/tncms-recovery/login')->assertOk();
    }

    public function test_recovery_cache_reconciliation_removes_only_the_fixed_core_list(): void
    {
        file_put_contents($this->cacheDir.'/routes-v7.php', '<?php return [];');
        file_put_contents($this->cacheDir.'/routes-v7.php'.CacheFingerprint::SUFFIX, 'x');
        file_put_contents($this->cacheDir.'/keep.txt', 'operator file');
        $this->enterNormalProcess();
        // Never touch the worktree's real compiled views or bootstrap/cache: point both at temp paths.
        $views = $this->cacheDir.DIRECTORY_SEPARATOR.'views';
        $bootstrap = $this->cacheDir.DIRECTORY_SEPARATOR.'bootstrap';
        mkdir($views);
        mkdir($bootstrap.DIRECTORY_SEPARATOR.'cache'.DIRECTORY_SEPARATOR.'filament', 0o777, true);
        file_put_contents($views.DIRECTORY_SEPARATOR.'compiled.php', '<?php');
        file_put_contents($bootstrap.DIRECTORY_SEPARATOR.'cache'.DIRECTORY_SEPARATOR.'filament'.DIRECTORY_SEPARATOR.'icons.php', '<?php');
        $realBootstrap = app()->bootstrapPath();
        config(['view.compiled' => $views]);
        app()->useBootstrapPath($bootstrap);

        try {
            $removed = (new \TheNguyen\CMS\FaultIsolation\Recovery\CacheReconciler)->run();
        } finally {
            app()->useBootstrapPath($realBootstrap);
        }

        $this->assertFileDoesNotExist($views.DIRECTORY_SEPARATOR.'compiled.php');
        $this->assertFileDoesNotExist($bootstrap.DIRECTORY_SEPARATOR.'cache'.DIRECTORY_SEPARATOR.'filament'.DIRECTORY_SEPARATOR.'icons.php');
        $this->assertContains('routes-v7.php', $removed);
        $this->assertFileDoesNotExist($this->cacheDir.'/routes-v7.php');
        $this->assertFileExists($this->cacheDir.'/keep.txt');
    }
}
