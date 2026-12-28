<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use App\Filament\Admin\Pages\InstalledPluginsPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Services\ExtensionManager;
use TheNguyen\CMS\Services\PluginDatabaseManager;
use TheNguyen\CMS\Services\PluginInstallationGuard;
use TheNguyen\CMS\Services\PluginLifecycleManager;
use TheNguyen\CMS\Support\Plugin;

/**
 * Every supported activation entry
 * point (extension()->activatePlugin(), the Extension facade, plugin:activate, the
 * admin Installed Plugins action) runs ONE lifecycle — migrate → seed → verify →
 * mark active → hooks — and a failed lifecycle never leaves the plugin active.
 *
 * Fixture plugins are real directories under a temp plugins root.
 */
final class PluginActivationContractTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, int> lifecycle hook calls by event */
    private array $hooks = [];

    private function root(): string
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-gl11-'.getmypid();
        File::ensureDirectoryExists($root);

        return $root;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        File::deleteDirectory($this->root());
        config(['cms.paths.plugins' => $this->root()]);
        app('cms.extension')->flushRegistry();

        foreach (['before_activate', 'after_activate'] as $event) {
            add_action('cms.plugin.'.$event, function (Plugin $plugin) use ($event): void {
                $key = $plugin->slug.':'.$event;
                $this->hooks[$key] = ($this->hooks[$key] ?? 0) + 1;
            });
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root());
        parent::tearDown();
    }

    /**
     * A plugin with one migration (creates `<table>`) and one seeder (inserts a row).
     *
     * @param  'ok'|'migration_fails'|'seeder_fails'  $mode
     */
    private function writePlugin(string $slug, string $mode = 'ok'): string
    {
        $dir = $this->root().DIRECTORY_SEPARATOR.$slug;
        $table = str_replace('-', '_', $slug).'_rows';
        $studly = Str::studly($slug);
        File::ensureDirectoryExists($dir.'/database/migrations');
        File::ensureDirectoryExists($dir.'/database/seeders');
        File::put($dir.'/plugin.json', (string) json_encode(['name' => 'GL11 '.$slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 'GL11 Tests'], JSON_PRETTY_PRINT));

        $fail = $mode === 'migration_fails' ? "throw new \\RuntimeException('gl11 migration failure');" : '';
        File::put($dir.'/database/migrations/2026_11_21_000001_create_'.$table.'.php', <<<PHP
<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        {$fail}
        Schema::create('{$table}', function (Blueprint \$t): void {
            \$t->id();
            \$t->string('label');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('{$table}');
    }
};

PHP);

        $seedFail = $mode === 'seeder_fails' ? "throw new \\RuntimeException('gl11 seeder failure');" : '';
        File::put($dir.'/database/seeders/'.$studly.'Seeder.php', <<<PHP
<?php

namespace Plugins\\{$studly}\\Database\\Seeders;

use Illuminate\\Database\\Seeder;
use Illuminate\\Support\\Facades\\DB;

class {$studly}Seeder extends Seeder
{
    public function run(): void
    {
        {$seedFail}
        DB::table('{$table}')->insert(['label' => 'seeded']);
    }
}

PHP);

        return $table;
    }

    private function isActive(string $slug): bool
    {
        app('cms.extension')->flushRegistry();

        return app('cms.extension')->isPluginActive($slug);
    }

    private function hookCount(string $slug, string $event): int
    {
        return $this->hooks[$slug.':'.$event] ?? 0;
    }

    // ---- RED: the public facade (§35) --------------------------------------------------------------

    public function test_the_public_activate_plugin_api_runs_the_full_lifecycle(): void
    {
        $table = $this->writePlugin('gl11-facade');

        $this->assertTrue(app('cms.extension')->activatePlugin('gl11-facade', \Tests\Support\TrustedLifecycle::actor()));

        $this->assertTrue($this->isActive('gl11-facade'));
        $this->assertTrue(Schema::hasTable($table), 'migration ran before the plugin is reported active');
        $this->assertSame(1, DB::table($table)->count(), 'seeder ran once');
        $this->assertSame(1, $this->hookCount('gl11-facade', 'before_activate'));
        $this->assertSame(1, $this->hookCount('gl11-facade', 'after_activate'));
    }

    public function test_the_extension_helper_and_facade_are_the_same_safe_contract(): void
    {
        $table = $this->writePlugin('gl11-helper');

        $this->assertTrue(\TheNguyen\CMS\Facades\Extension::activatePlugin('gl11-helper', \Tests\Support\TrustedLifecycle::actor()));
        $this->assertTrue(Schema::hasTable($table));
        $this->assertTrue($this->isActive('gl11-helper'));
    }

    // ---- idempotence (§13–16) ----------------------------------------------------------------------

    public function test_repeated_activation_runs_nothing_twice_across_entry_points(): void
    {
        $table = $this->writePlugin('gl11-again');

        $this->assertTrue(app('cms.plugin_lifecycle')->activate('gl11-again', \Tests\Support\TrustedLifecycle::actor())->success);
        $this->assertTrue(app('cms.extension')->activatePlugin('gl11-again', \Tests\Support\TrustedLifecycle::actor()));
        $again = app('cms.plugin_lifecycle')->activate('gl11-again', \Tests\Support\TrustedLifecycle::actor());
        $this->artisan('plugin:activate', ['slug' => 'gl11-again'])->assertSuccessful();

        $this->assertTrue($again->alreadyActive);
        $this->assertSame(1, DB::table($table)->count(), 'seeder once');
        $this->assertSame(1, DB::table('migrations')->where('migration', 'like', '%create_gl11_again_rows')->count(), 'migration once');
        $this->assertSame(1, $this->hookCount('gl11-again', 'before_activate'));
        $this->assertSame(1, $this->hookCount('gl11-again', 'after_activate'));
        $this->assertSame(['gl11-again'], array_values(array_filter(app('cms.extension')->activePluginSlugs(), fn ($s) => $s === 'gl11-again')));
    }

    // ---- failure state (§7, §18–21) ----------------------------------------------------------------

    public function test_a_failing_migration_leaves_the_plugin_inactive(): void
    {
        $this->writePlugin('gl11-badmig', 'migration_fails');

        $this->assertFalse(app('cms.extension')->activatePlugin('gl11-badmig', \Tests\Support\TrustedLifecycle::actor()));
        $this->assertFalse($this->isActive('gl11-badmig'));
        $this->assertSame(0, $this->hookCount('gl11-badmig', 'after_activate'), 'no success hook');
        $this->assertNotNull(app(PluginInstallationGuard::class)->error('gl11-badmig'), 'error recorded for the UI');
    }

    public function test_a_failing_seeder_leaves_the_plugin_inactive(): void
    {
        $table = $this->writePlugin('gl11-badseed', 'seeder_fails');

        $this->assertFalse(app('cms.extension')->activatePlugin('gl11-badseed', \Tests\Support\TrustedLifecycle::actor()));
        $this->assertFalse($this->isActive('gl11-badseed'));
        $this->assertSame(0, $this->hookCount('gl11-badseed', 'after_activate'));
        // Residual (documented): the migration that already ran is not rolled back.
        $this->assertTrue(Schema::hasTable($table));
    }

    public function test_a_failed_verification_leaves_the_plugin_inactive(): void
    {
        $this->writePlugin('gl11-unverified');
        $database = new class(app('migrator')) extends PluginDatabaseManager
        {
            public function pendingMigrations(Plugin $plugin): array
            {
                return ['still_pending_migration'];
            }
        };
        $this->app->instance('cms.plugin_lifecycle', new PluginLifecycleManager(app('cms.extension'), $database, app('cms.plugin_installation_guard')));

        $this->assertFalse(app('cms.extension')->activatePlugin('gl11-unverified', \Tests\Support\TrustedLifecycle::actor()));
        $this->assertFalse($this->isActive('gl11-unverified'));
    }

    public function test_a_throwing_before_activate_listener_aborts_without_state_change_and_taints(): void
    {
        // Fault Isolation §3.2 (NF-7i) replaces "a broken listener must never break activation":
        // a `before_activate` listener failure aborts with no state change (journal no_change) and
        // taints the process.
        $table = $this->writePlugin('gl11-noisy');
        add_action('cms.plugin.before_activate', function (): void {
            throw new \RuntimeException('listener failure');
        });

        try {
            app('cms.extension')->activatePlugin('gl11-noisy', \Tests\Support\TrustedLifecycle::actor());
            $this->fail('A throwing lifecycle listener must not be swallowed.');
        } catch (\TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed) {
        }

        $this->assertTrue(\TheNguyen\CMS\FaultIsolation\ExtensionTaint::isTainted());
        $this->assertFalse(Schema::hasTable($table));
        $this->assertFalse($this->isActive('gl11-noisy'));
        $row = \Illuminate\Support\Facades\DB::table('cms_security_events')->where('action', 'plugin.activate')->where('outcome', 'failed')->orderByDesc('id')->first();
        $this->assertSame('no_change', $row->reason_code);
    }

    public function test_missing_and_malformed_plugins_are_rejected_without_state(): void
    {
        $before = app('cms.extension')->activePluginSlugs();

        $this->assertFalse(app('cms.extension')->activatePlugin('gl11-does-not-exist', \Tests\Support\TrustedLifecycle::actor()));

        File::ensureDirectoryExists($this->root().'/gl11-broken');
        File::put($this->root().'/gl11-broken/plugin.json', '{ not json');
        app('cms.extension')->flushRegistry();
        $this->assertFalse(app('cms.extension')->activatePlugin('gl11-broken', \Tests\Support\TrustedLifecycle::actor()));

        $this->assertSame($before, app('cms.extension')->activePluginSlugs());
    }

    // ---- supported callers converge (§22, §23) -----------------------------------------------------

    public function test_cli_activation_runs_the_lifecycle(): void
    {
        $table = $this->writePlugin('gl11-cli');

        $this->artisan('plugin:activate', ['slug' => 'gl11-cli'])->assertSuccessful();

        $this->assertTrue($this->isActive('gl11-cli'));
        $this->assertTrue(Schema::hasTable($table));

        $this->writePlugin('gl11-cli-bad', 'migration_fails');
        $this->artisan('plugin:activate', ['slug' => 'gl11-cli-bad'])->assertFailed();
        $this->assertFalse($this->isActive('gl11-cli-bad'));
    }

    public function test_admin_activation_runs_the_lifecycle(): void
    {
        $table = $this->writePlugin('gl11-admin');
        $admin = User::factory()->create();
        // An e-mail-configured owner is no longer a Super Administrator;
        // the role is granted and the password recently confirmed, as code changes require.
        \Tests\Support\SuperAdminFixture::grant($admin);
        $this->actingAs($admin);
        \TheNguyen\CMS\Security\RecentAuthentication::confirm($admin);

        Livewire::test(InstalledPluginsPage::class)->call('activate', 'gl11-admin');

        $this->assertTrue($this->isActive('gl11-admin'));
        $this->assertTrue(Schema::hasTable($table));
        $this->assertSame(1, $this->hookCount('gl11-admin', 'after_activate'));
    }

    public function test_an_unloadable_plugin_follows_the_same_contract_on_every_entry_point(): void
    {
        // Fault Isolation §3.1 (T10): a declared provider that does not resolve to a file refuses
        // activation before any plugin code, migration or state change. Both entry points agree.
        foreach (['gl11-noprov-a', 'gl11-noprov-b'] as $slug) {
            $table = $this->writePlugin($slug);
            $manifest = json_decode((string) File::get($this->root().'/'.$slug.'/plugin.json'), true);
            $manifest['providers'] = ['Plugins\Missing\NopeProvider'];
            File::put($this->root().'/'.$slug.'/plugin.json', (string) json_encode($manifest));
        }
        app('cms.extension')->flushRegistry();

        $viaFacade = app('cms.extension')->activatePlugin('gl11-noprov-a', \Tests\Support\TrustedLifecycle::actor());
        $viaLifecycle = app('cms.plugin_lifecycle')->activate('gl11-noprov-b', \Tests\Support\TrustedLifecycle::actor())->success;

        $this->assertSame($viaLifecycle, $viaFacade);
        $this->assertFalse($viaFacade);
        $this->assertFalse(Schema::hasTable('gl11_noprov_a_rows'));
        $this->assertFalse($this->isActive('gl11-noprov-a'));
        $this->assertFalse($this->isActive('gl11-noprov-b'));
    }

    // ---- the internal primitive (§10) --------------------------------------------------------------

    public function test_the_registry_primitive_is_separate_and_not_the_public_api(): void
    {
        $extension = new \ReflectionClass(ExtensionManager::class);
        $this->assertTrue($extension->hasMethod('markPluginActive'));
        $this->assertStringContainsString('@internal', (string) $extension->getMethod('markPluginActive')->getDocComment());

        $lifecycle = (string) file_get_contents((new \ReflectionClass(PluginLifecycleManager::class))->getFileName());
        $this->assertStringNotContainsString('extensions->activatePlugin(', $lifecycle, 'the lifecycle never calls the public facade (no recursion)');
    }
}
