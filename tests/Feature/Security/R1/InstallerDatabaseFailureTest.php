<?php

declare(strict_types=1);

namespace Tests\Feature\Security\R1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DisposableMySql;
use Tests\TestCase;
use TheNguyen\CMS\Security\SystemContext;
use TheNguyen\CMS\Security\SystemContextUnavailableException;

/**
 * With the marker and env flag gone, an installed site whose
 * configured database is unreachable must not reopen the installer or grant the installer
 * context. A genuine fresh install (no usable database configuration) still reaches it.
 */
final class InstallerDatabaseFailureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        @unlink(app('cms.installer')->markerPath());
        $this->default = (string) config('database.default');
        putenv('TN_CMS_INSTALLED');
        unset($_ENV['TN_CMS_INSTALLED'], $_SERVER['TN_CMS_INSTALLED']);
    }

    private string $default;

    protected function tearDown(): void
    {
        config(['database.default' => $this->default]);
        parent::tearDown();
    }

    private function breakConfiguredDatabase(string $database = 'tncms_r1_down', string $port = '1', string $username = 'tncms', string $host = '127.0.0.1', string $password = ''): void
    {
        // A configured server database that refuses connections (closed port).
        config(['database.connections.r1_down' => [
            'driver' => 'mysql', 'host' => $host, 'port' => $port, 'database' => $database,
            'username' => $username, 'password' => $password, 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
        ], 'database.default' => 'r1_down']);
        DB::purge('r1_down');
    }

    public function test_a_configured_database_that_does_not_exist_yet_is_a_fresh_install(): void
    {
        // Only a server the run declared disposable (verified before use); never a default 127.0.0.1:3306.
        $mysql = DisposableMySql::configured(getenv())
            ?? $this->markTestSkipped('No disposable MySQL server declared (TNCMS_TEST_MYSQL_DISPOSABLE unset); the unknown-database case has no default server.');
        DisposableMySql::connect($mysql);
        $this->breakConfiguredDatabase('tncms_r1_never_created_'.getmypid(), $mysql['port'], $mysql['user'], $mysql['host'], $mysql['password']);

        try {
            DB::connection('r1_down')->getPdo();
        } catch (\Throwable $e) {
            if (! str_contains($e->getMessage(), '1049') && ! str_contains($e->getMessage(), 'Unknown database')) {
                $this->markTestSkipped('No reachable MySQL server for the unknown-database case.');
            }
        }

        $this->assertFalse(app('cms.installer')->isInstalled());
    }

    public function test_an_installed_database_keeps_the_installer_locked(): void
    {
        User::factory()->create();

        $this->assertTrue(app('cms.installer')->isInstalled());
        $this->get('/install')->assertRedirect('/');
    }

    public function test_an_unreachable_configured_database_does_not_reopen_the_installer(): void
    {
        User::factory()->create();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('r', 32))]); // a permanent key: installed before
        $this->breakConfiguredDatabase();

        $this->assertTrue(app('cms.installer')->isInstalled(), 'unknown install state must fail closed');
        $this->assertFalse(app('cms.installer')->canRun());

        try {
            SystemContext::installer();
            $this->fail('the installer context must not be granted');
        } catch (SystemContextUnavailableException) {
        }
    }

    public function test_a_fresh_site_with_a_configured_but_unreachable_database_still_reaches_the_wizard(): void
    {
        // A fresh site (no permanent APP_KEY yet; e.g. .env copied from .env.example) whose
        // database server is down or rejects the credentials: the wizard must stay reachable.
        config(['app.key' => '']);
        $this->breakConfiguredDatabase();

        $this->assertFalse(app('cms.installer')->isInstalled());
    }

    public function test_the_ephemeral_installer_key_is_not_evidence_of_an_install(): void
    {
        config(['app.key' => app(\TheNguyen\CMS\Services\InstallerBootstrapKey::class)->resolve()]);
        $this->breakConfiguredDatabase();

        try {
            $this->assertFalse(app('cms.installer')->isInstalled());
        } finally {
            app(\TheNguyen\CMS\Services\InstallerBootstrapKey::class)->forget();
        }
    }

    public function test_a_fresh_install_without_database_configuration_still_reaches_the_wizard(): void
    {
        config(['database.connections.r1_fresh' => ['driver' => 'sqlite', 'database' => storage_path('r1-missing-'.getmypid().'.sqlite'), 'prefix' => ''], 'database.default' => 'r1_fresh']);

        $this->assertFalse(app('cms.installer')->isInstalled());
        $this->assertInstanceOf(SystemContext::class, SystemContext::installer());
    }
}
