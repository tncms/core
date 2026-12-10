<?php

declare(strict_types=1);

namespace Tests\Feature\Integration;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Providers\CmsServiceProvider;
use TheNguyen\CMS\Support\Plugin;

/**
 * The public-line contracts (plugin activation,
 * package-trust manual install, uploads disk) and the transplanted plugin `requires`/uninstall contracts hold TOGETHER.
 *
 *  - activatePlugin(B) with B requiring an absent/inactive A reaches the canonical
 *        lifecycle and is refused before migrate, seed, hooks and the registry write.
 *  - satisfied dependencies: migrate/seed/hooks/active exactly once, idempotent.
 *  - an active dependent blocks deactivation and removal of its requirement.
 *  - package trust decides before extraction; an allowed install stays inactive; activation
 *        then goes through the lifecycle and the `requires` check.
 *  - a plugin activated through the integrated lifecycle uses Storage::disk('uploads').
 */
final class Core42CrossContractTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, int> */
    private array $hooks = [];

    private string $root;

    /** Per-test slug token: plugin seeder classes would collide across tests in one process. */
    private string $token;

    private function s(string $name): string
    {
        return 'i42'.$this->token.'-'.$name;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        $this->token = bin2hex(random_bytes(3));
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-i42-'.getmypid().'-'.bin2hex(random_bytes(3));
        File::ensureDirectoryExists($this->root.'/plugins');
        File::ensureDirectoryExists($this->root.'/public-vendor');
        File::ensureDirectoryExists($this->root.'/uploads');
        config([
            'cms.paths.plugins' => $this->root.'/plugins',
            'cms.paths.plugin_assets' => $this->root.'/public-vendor',
            'cms.paths.uploads' => $this->root.'/uploads',
        ]);
        // Re-register the Core uploads disk on the per-test root (as a boot with that config would).
        config(['filesystems.disks.uploads' => null]);
        Storage::forgetDisk('uploads');
        (fn () => $this->registerUploadsDisk())->call($this->app->getProvider(CmsServiceProvider::class));
        app('cms.extension')->flushRegistry();
        $this->app->forgetInstance('cms.extension_installer');

        foreach (['before_activate', 'after_activate', 'before_deactivate', 'before_uninstall'] as $event) {
            add_action('cms.plugin.'.$event, function (Plugin $plugin) use ($event): void {
                $this->hooks[$plugin->slug.':'.$event] = ($this->hooks[$plugin->slug.':'.$event] ?? 0) + 1;
            });
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    // ---- §34 RELEASE-BLOCKING: facade → lifecycle → A-1 refusal before any mutation ----------------

    public function test_activate_plugin_with_a_missing_requirement_is_refused_before_any_side_effect(): void
    {
        $table = $this->writePlugin($this->s('b'), [$this->s('a') => '^1.0']);

        $this->assertFalse(app('cms.extension')->activatePlugin($this->s('b'), \Tests\Support\TrustedLifecycle::actor()));

        $this->assertNothingHappened($this->s('b'), $table);
        $reason = app('cms.plugin_lifecycle')->activate($this->s('b'), \Tests\Support\TrustedLifecycle::actor());
        $this->assertFalse($reason->success);
        $this->assertStringContainsString('requires the plugin "'.$this->s('a').'"', (string) $reason->error, 'refused for the dependency itself');
        $this->assertNothingHappened($this->s('b'), $table);
    }

    public function test_activate_plugin_with_an_installed_but_inactive_requirement_is_refused(): void
    {
        $this->writePlugin($this->s('a'));
        $table = $this->writePlugin($this->s('b'), [$this->s('a') => '^1.0']);

        $this->assertFalse(\TheNguyen\CMS\Facades\Extension::activatePlugin($this->s('b'), \Tests\Support\TrustedLifecycle::actor()));
        $this->artisan('plugin:activate', ['slug' => $this->s('b')])->assertFailed();

        $this->assertNothingHappened($this->s('b'), $table);
        $this->assertFalse($this->isActive($this->s('a')), 'a requirement is never activated implicitly');
        $this->assertStringContainsString('installed but not active', (string) app('cms.plugin_lifecycle')->activate($this->s('b'), \Tests\Support\TrustedLifecycle::actor())->error);
    }

    public function test_tncms_and_php_constraints_refuse_through_the_facade_too(): void
    {
        $t1 = $this->writePlugin($this->s('core'), [], ['tncms' => '^99.0']);
        $t2 = $this->writePlugin($this->s('php'), [], ['php' => '>=99.0']);

        $this->assertFalse(app('cms.extension')->activatePlugin($this->s('core'), \Tests\Support\TrustedLifecycle::actor()));
        $this->assertFalse(app('cms.extension')->activatePlugin($this->s('php'), \Tests\Support\TrustedLifecycle::actor()));
        $this->assertStringContainsString('TN CMS', (string) app('cms.plugin_lifecycle')->activate($this->s('core'), \Tests\Support\TrustedLifecycle::actor())->error);
        $this->assertStringContainsString('PHP', (string) app('cms.plugin_lifecycle')->activate($this->s('php'), \Tests\Support\TrustedLifecycle::actor())->error);
        $this->assertNothingHappened($this->s('core'), $t1);
        $this->assertNothingHappened($this->s('php'), $t2);
    }

    // ---- §35 satisfied dependencies: exactly once, idempotent -------------------------------------

    public function test_satisfied_dependencies_run_the_lifecycle_exactly_once(): void
    {
        $tableA = $this->writePlugin($this->s('a'));
        $tableB = $this->writePlugin($this->s('b'), [$this->s('a') => '^1.0']);

        $this->assertTrue(app('cms.extension')->activatePlugin($this->s('a'), \Tests\Support\TrustedLifecycle::actor()));
        $this->assertTrue(app('cms.extension')->activatePlugin($this->s('b'), \Tests\Support\TrustedLifecycle::actor()));
        $this->assertTrue(app('cms.extension')->activatePlugin($this->s('b'), \Tests\Support\TrustedLifecycle::actor()));
        $this->assertTrue(app('cms.plugin_lifecycle')->activate($this->s('b'), \Tests\Support\TrustedLifecycle::actor())->alreadyActive);
        $this->artisan('plugin:activate', ['slug' => $this->s('b')])->assertSuccessful();

        foreach ([$this->s('a') => $tableA, $this->s('b') => $tableB] as $slug => $table) {
            $this->assertTrue($this->isActive($slug));
            $this->assertSame(1, DB::table($table)->count(), "$slug seeded once");
            $this->assertSame(1, DB::table('migrations')->where('migration', 'like', '%create_'.$table)->count(), "$slug migrated once");
            $this->assertSame(1, $this->hooks[$slug.':before_activate'] ?? 0);
            $this->assertSame(1, $this->hooks[$slug.':after_activate'] ?? 0);
        }
        $this->assertSame(1, count(array_keys(app('cms.extension')->activePluginSlugs(), $this->s('b'))), 'active once');
    }

    // ---- §36 an active dependent protects its requirement ------------------------------------------

    public function test_an_active_dependent_blocks_deactivation_and_removal_of_its_requirement(): void
    {
        $this->writePlugin($this->s('a'));
        $this->writePlugin($this->s('b'), [$this->s('a') => '^1.0']);
        $this->assertTrue(app('cms.extension')->activatePlugin($this->s('a'), \Tests\Support\TrustedLifecycle::actor()));
        $this->assertTrue(app('cms.extension')->activatePlugin($this->s('b'), \Tests\Support\TrustedLifecycle::actor()));

        $this->assertFalse(app('cms.plugin_lifecycle')->deactivate($this->s('a'), \Tests\Support\TrustedLifecycle::actor()));
        $this->assertFalse(app('cms.extension')->deactivatePlugin($this->s('a'), \Tests\Support\TrustedLifecycle::actor()), 'the registry facade honours the same protection');
        $this->assertTrue($this->isActive($this->s('a')));
        $this->assertSame(0, $this->hooks[$this->s('a').':before_deactivate'] ?? 0);

        // Removal of an inactive requirement while its dependent is active: force A inactive
        // in the registry only, as a broken earlier state would, then try every removal path.
        $active = array_values(array_diff(app('cms.extension')->activePluginSlugs(), [$this->s('a')]));
        (fn () => $this->storeActive($active))->call(app('cms.extension'));
        app('cms.extension')->flushRegistry();

        $uninstall = app('cms.plugin_lifecycle')->uninstall($this->s('a'), true, \Tests\Support\TrustedLifecycle::actor());
        $this->assertFalse($uninstall->success);
        $this->assertStringContainsString($this->s('b'), (string) $uninstall->message);
        $this->assertFalse(extension_installer()->deletePlugin($this->s('a'), \Tests\Support\TrustedLifecycle::actor())->success);
        $this->artisan('plugin:uninstall', ['slug' => $this->s('a'), '--purge-data' => true])->assertFailed();
        $this->assertDirectoryExists($this->root.'/plugins/'.$this->s('a'));
        $this->assertSame(0, $this->hooks[$this->s('a').':before_uninstall'] ?? 0);
    }

    // ---- §37 C-3 before extraction; install leaves inactive; activation via lifecycle + A-1 --------

    public function test_c3_decides_before_extraction_and_an_allowed_install_activates_only_through_the_lifecycle(): void
    {
        if (! extension_loaded('zip')) {
            $this->markTestSkipped('zip extension required');
        }
        $zipB = $this->zip($this->s('b'), [$this->s('a') => '^1.0']);
        $zipA = $this->zip($this->s('a'));

        // Enforced without a production root fails closed BEFORE extraction (no residue).
        config(['cms.package_trust.mode' => 'enforced']);
        $this->app->forgetInstance('cms.extension_installer');
        $denied = extension_installer()->installPluginFromZip($zipB, false, \Tests\Support\TrustedLifecycle::actor());
        $this->assertFalse($denied->success);
        $this->assertSame('deny', $denied->trust?->outcome->value);
        $this->assertDirectoryDoesNotExist($this->root.'/plugins/'.$this->s('b'));
        $this->assertNull(app('cms.extension')->findPlugin($this->s('b')));

        // Legacy (compatibility default): installs, never activates.
        config(['cms.package_trust.mode' => 'legacy']);
        $this->app->forgetInstance('cms.extension_installer');
        $this->assertTrue(extension_installer()->installPluginFromZip($zipB, false, \Tests\Support\TrustedLifecycle::actor())->success);
        app('cms.extension')->flushRegistry();
        $this->assertNotNull(app('cms.extension')->findPlugin($this->s('b')));
        $this->assertFalse($this->isActive($this->s('b')), 'install leaves the plugin inactive');
        $this->assertSame(0, $this->hooks[$this->s('b').':before_activate'] ?? 0);

        // Activation is the lifecycle + A-1: refused while A is absent, accepted once A is active.
        $this->assertFalse(app('cms.extension')->activatePlugin($this->s('b'), \Tests\Support\TrustedLifecycle::actor()));
        $this->assertTrue(extension_installer()->installPluginFromZip($zipA, false, \Tests\Support\TrustedLifecycle::actor())->success);
        app('cms.extension')->flushRegistry();
        $this->assertFalse($this->isActive($this->s('a')));
        $this->assertFalse(app('cms.extension')->activatePlugin($this->s('b'), \Tests\Support\TrustedLifecycle::actor()), 'installed-but-inactive requirement');
        $this->assertTrue(app('cms.extension')->activatePlugin($this->s('a'), \Tests\Support\TrustedLifecycle::actor()));
        $this->assertTrue(app('cms.extension')->activatePlugin($this->s('b'), \Tests\Support\TrustedLifecycle::actor()));
        $this->assertSame(1, $this->hooks[$this->s('b').':before_activate'] ?? 0);
        $this->assertSame('legacy', config('cms.package_trust.mode'));
    }

    // ---- §38 uploads consumer through the integrated lifecycle -------------------------------------

    public function test_a_plugin_activated_through_the_lifecycle_publishes_on_the_uploads_disk(): void
    {
        $this->writePlugin($this->s('a'));
        $table = $this->writePlugin($this->s('media'), [$this->s('a') => '^1.0'], [], uploadsWrite: true);

        $this->assertFalse(app('cms.extension')->activatePlugin($this->s('media'), \Tests\Support\TrustedLifecycle::actor()));
        $this->assertFileDoesNotExist($this->root.'/uploads/'.$this->s('media').'/seeded.txt', 'refused activation ran no plugin code');

        $this->assertTrue(app('cms.extension')->activatePlugin($this->s('a'), \Tests\Support\TrustedLifecycle::actor()));
        $this->assertTrue(app('cms.extension')->activatePlugin($this->s('media'), \Tests\Support\TrustedLifecycle::actor()));

        $this->assertSame('seeded', file_get_contents($this->root.'/uploads/'.$this->s('media').'/seeded.txt'), 'plugin seeder wrote through Storage::disk(uploads)');
        $this->assertSame(rtrim((string) config('app.url'), '/').'/uploads/'.$this->s('media').'/seeded.txt', Storage::disk('uploads')->url($this->s('media').'/seeded.txt'));
        $this->assertSame(1, DB::table($table)->count());
    }

    // ---- helpers ----------------------------------------------------------------------------------

    private function assertNothingHappened(string $slug, string $table): void
    {
        $this->assertFalse($this->isActive($slug), "$slug not active");
        $this->assertFalse(Schema::hasTable($table), "$slug not migrated");
        $this->assertSame(0, DB::table('migrations')->where('migration', 'like', '%create_'.$table)->count(), "$slug no migration row");
        $this->assertSame(0, $this->hooks[$slug.':before_activate'] ?? 0, "$slug before_activate not fired");
        $this->assertSame(0, $this->hooks[$slug.':after_activate'] ?? 0, "$slug after_activate not fired");
    }

    private function isActive(string $slug): bool
    {
        app('cms.extension')->flushRegistry();

        return app('cms.extension')->isPluginActive($slug);
    }

    /**
     * A plugin with one migration and one seeder (optionally writing to the uploads disk).
     *
     * @param  array<string, string>  $plugins  requires.plugins
     * @param  array<string, string>  $other  other requires keys (tncms, php)
     */
    private function writePlugin(string $slug, array $plugins = [], array $other = [], bool $uploadsWrite = false): string
    {
        $dir = $this->root.'/plugins/'.$slug;
        foreach ($this->files($slug, $plugins, $other, $uploadsWrite) as $rel => $content) {
            File::ensureDirectoryExists(dirname($dir.'/'.$rel));
            File::put($dir.'/'.$rel, $content);
        }

        return str_replace('-', '_', $slug).'_rows';
    }

    /** @return array<string, string> */
    private function files(string $slug, array $plugins = [], array $other = [], bool $uploadsWrite = false): array
    {
        $table = str_replace('-', '_', $slug).'_rows';
        $studly = Str::studly($slug);
        $requires = $other + ($plugins !== [] ? ['plugins' => $plugins] : []);
        $manifest = ['name' => 'I42 '.$slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 'I42 Tests'] + ($requires !== [] ? ['requires' => $requires] : []);
        $upload = $uploadsWrite ? "\\Illuminate\\Support\\Facades\\Storage::disk('uploads')->put('{$slug}/seeded.txt', 'seeded');" : '';

        return [
            'plugin.json' => (string) json_encode($manifest, JSON_PRETTY_PRINT),
            "database/migrations/2026_11_21_000001_create_{$table}.php" => <<<PHP
<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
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

PHP,
            "database/seeders/{$studly}Seeder.php" => <<<PHP
<?php

namespace Plugins\\{$studly}\\Database\\Seeders;

use Illuminate\\Database\\Seeder;
use Illuminate\\Support\\Facades\\DB;

class {$studly}Seeder extends Seeder
{
    public function run(): void
    {
        DB::table('{$table}')->insert(['label' => 'seeded']);
        {$upload}
    }
}

PHP,
        ];
    }

    private function zip(string $slug, array $plugins = []): string
    {
        $path = $this->root.'/'.$slug.'.zip';
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($this->files($slug, $plugins) as $rel => $content) {
            $zip->addFromString($slug.'/'.$rel, $content);
        }
        $zip->close();

        return $path;
    }
}
