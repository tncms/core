<?php

declare(strict_types=1);

namespace Tests\Feature\Security\Integration421;

use App\Filament\Admin\Pages\InstalledPluginsPage;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Services\ExtensionInstallTransaction;

/**
 * Adversarial coverage of the integrated uninstall lifecycle and of the legacy plugin
 * lifecycle API callers (fail closed, no implicit actor, no insecure fallback).
 */
final class UninstallAdversarialTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private function root(): string
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-421-adv-'.getmypid();
        File::ensureDirectoryExists($root);

        return $root;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        $this->seedRbac();
        File::deleteDirectory($this->root());
        config(['cms.paths.plugins' => $this->root()]);
        app('cms.extension')->flushRegistry();
        $GLOBALS['__421_purged'] = [];
    }

    protected function tearDown(): void
    {
        \Livewire\Livewire::flushState();
        File::deleteDirectory($this->root());
        parent::tearDown();
    }

    /** A plugin whose own uninstaller records every purge request it receives. */
    private function purgeablePlugin(string $slug): string
    {
        $studly = str_replace(' ', '', ucwords(str_replace('-', ' ', $slug)));
        $dir = $this->root().DIRECTORY_SEPARATOR.$slug;
        File::ensureDirectoryExists($dir.'/src');
        File::put($dir.'/plugin.json', (string) json_encode(['name' => 'Adv '.$slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => '421',
            'uninstall' => 'Plugins\\'.$studly.'\\Uninstaller', 'autoload' => ['psr-4' => ['Plugins\\'.$studly.'\\' => 'src/']]], JSON_PRETTY_PRINT));
        File::put($dir.'/src/Uninstaller.php', "<?php\nnamespace Plugins\\{$studly};\nfinal class Uninstaller implements \\TheNguyen\\CMS\\Contracts\\PluginUninstaller\n{\n    public function uninstall(\\TheNguyen\\CMS\\Support\\Plugin \$plugin, bool \$purgeData): void\n    {\n        \$GLOBALS['__421_purged'][] = [\$plugin->slug, \$purgeData];\n    }\n}\n");
        app('cms.extension')->flushRegistry();

        return $dir;
    }

    private function superAdmin(): LifecycleActor
    {
        $sa = $this->userWithRole('super-admin');
        $this->reauth($sa);

        return LifecycleActor::user($sa);
    }

    public function test_a_purge_request_from_an_administrator_page_call_is_refused_and_runs_no_plugin_code(): void
    {
        $dir = $this->purgeablePlugin('adv-purge');
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);
        $this->reauth($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        // A forged Livewire call straight to the page method (no UI button involved).
        Livewire::test(InstalledPluginsPage::class)->call('deletePlugin', 'adv-purge', true);

        $this->assertDirectoryExists($dir);
        $this->assertSame([], $GLOBALS['__421_purged'], 'the plugin uninstaller never ran');
        $this->assertSame(0, DB::table('cms_security_events')->where('action', 'plugin.delete')->where('outcome', 'started')->count());
    }

    public function test_a_super_admin_purge_runs_the_plugin_cleanup_once_and_is_journaled_with_the_purge_intent(): void
    {
        $dir = $this->purgeablePlugin('adv-purge-ok');

        $result = app('cms.plugin_lifecycle')->uninstall('adv-purge-ok', true, $this->superAdmin());

        $this->assertTrue($result->success, $result->message);
        $this->assertTrue($result->purgedData);
        $this->assertSame([['adv-purge-ok', true]], $GLOBALS['__421_purged']);
        $this->assertDirectoryDoesNotExist($dir);
        $state = json_decode((string) DB::table('cms_security_events')->where('action', 'plugin.delete')->where('outcome', 'succeeded')->value('after_state'), true);
        $this->assertTrue((bool) ($state['details']['purge_data'] ?? $state['purge_data'] ?? false), json_encode($state));
    }

    public function test_an_uninstall_while_another_operation_holds_the_plugin_lock_is_refused_as_busy_and_changes_nothing(): void
    {
        $dir = $this->purgeablePlugin('adv-busy');
        $lock = fopen(ExtensionInstallTransaction::lockPathFor($this->root(), 'adv-busy'), 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB), 'test holds the plugin operation lock');

        try {
            $result = app('cms.plugin_lifecycle')->uninstall('adv-busy', true, $this->superAdmin());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $this->assertFalse($result->success);
        $this->assertDirectoryExists($dir);
        $this->assertSame([], $GLOBALS['__421_purged']);
        $this->assertSame(0, DB::table('cms_security_events')->where('action', 'plugin.delete')->where('outcome', 'started')->count(), 'a busy refusal never opens a started row');
    }

    public function test_path_traversal_and_foreign_slugs_are_refused_without_touching_anything(): void
    {
        $this->purgeablePlugin('adv-victim');
        $actor = $this->superAdmin();

        foreach (['../adv-victim', 'adv-victim/..', '..\\adv-victim', 'ADV-VICTIM', '', '.', '/etc'] as $slug) {
            $result = app('cms.plugin_lifecycle')->uninstall($slug, true, $actor);
            $this->assertFalse($result->success, "slug [{$slug}] must be refused");
        }

        $this->assertDirectoryExists($this->root().DIRECTORY_SEPARATOR.'adv-victim');
        $this->assertSame([], $GLOBALS['__421_purged']);
    }

    public function test_when_the_audit_cannot_record_the_start_nothing_is_removed(): void
    {
        $dir = $this->purgeablePlugin('adv-noaudit');
        $actor = $this->superAdmin();
        $fail = true;
        $this->failAuditInserts($fail);

        $result = app('cms.plugin_lifecycle')->uninstall('adv-noaudit', true, $actor);

        $this->assertFalse($result->success);
        $this->assertStringContainsString('security audit is unavailable', $result->message);
        $this->assertDirectoryExists($dir);
        $this->assertSame([], $GLOBALS['__421_purged']);
    }

    public function test_legacy_positional_install_callers_fail_closed(): void
    {
        $zip = $this->root().DIRECTORY_SEPARATOR.'legacy.zip';
        $archive = new \ZipArchive;
        $archive->open($zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $archive->addFromString('legacy/plugin.json', (string) json_encode(['name' => 'L', 'slug' => 'legacy', 'version' => '1.0.0', 'author' => '421']));
        $archive->close();

        // .41-style: no actor at all.
        $this->assertRefused('lifecycle_actor_required', fn () => app('cms.extension_installer')->installPluginFromZip($zip));
        $this->assertRefused('lifecycle_actor_required', fn () => app('cms.extension_installer')->installThemeFromZip($zip, true));
        // .42-style: attestation JSON in the third position is a type error, never an install.
        foreach (['installPluginFromZip', 'installThemeFromZip'] as $method) {
            try {
                app('cms.extension_installer')->{$method}($zip, false, '{"attestation":"x"}', str_repeat('a', 64));
                $this->fail("{$method} accepted a string where the actor belongs");
            } catch (\TypeError) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertDirectoryDoesNotExist($this->root().DIRECTORY_SEPARATOR.'legacy');
        $this->assertSame(0, DB::table('cms_security_events')->where('outcome', 'started')->count());
    }

    public function test_legacy_lifecycle_and_registry_callers_without_an_actor_fail_closed(): void
    {
        $this->purgeablePlugin('adv-legacy');
        $calls = [
            'lifecycle activate' => fn () => app('cms.plugin_lifecycle')->activate('adv-legacy'),
            'lifecycle deactivate' => fn () => app('cms.plugin_lifecycle')->deactivate('adv-legacy'),
            'lifecycle install' => fn () => app('cms.plugin_lifecycle')->install('adv-legacy'),
            'lifecycle uninstall' => fn () => app('cms.plugin_lifecycle')->uninstall('adv-legacy'),
            'lifecycle uninstall purge' => fn () => app('cms.plugin_lifecycle')->uninstall('adv-legacy', true),
            'extension activatePlugin' => fn () => app('cms.extension')->activatePlugin('adv-legacy'),
            'extension markPluginActive' => fn () => app('cms.extension')->markPluginActive('adv-legacy'),
            'extension deactivatePlugin' => fn () => app('cms.extension')->deactivatePlugin('adv-legacy'),
            'installer deletePlugin' => fn () => app('cms.extension_installer')->deletePlugin('adv-legacy'),
            'facade activatePlugin' => fn () => \TheNguyen\CMS\Facades\Extension::activatePlugin('adv-legacy'),
        ];

        foreach ($calls as $label => $call) {
            try {
                $call();
                $this->fail("{$label} ran without an actor");
            } catch (\TheNguyen\CMS\Security\SecurityInvariantViolation $e) {
                $this->assertSame('lifecycle_actor_required', $e->reasonCode(), $label);
            }
        }

        $this->assertFalse(app('cms.extension')->isPluginActive('adv-legacy'));
        $this->assertDirectoryExists($this->root().DIRECTORY_SEPARATOR.'adv-legacy');
        $this->assertSame([], $GLOBALS['__421_purged']);
    }

    /** The raw removal step is public; it must not be a way around lifecycle authorization. */
    public function test_the_raw_directory_removal_step_refuses_without_an_authorized_actor(): void
    {
        $dir = $this->purgeablePlugin('adv-raw');
        $editor = $this->userWithRole('editor');
        $this->reauth($editor);

        $this->assertRefused('lifecycle_actor_required', fn () => app('cms.extension_installer')->deletePluginDirectory('adv-raw'));
        $this->assertRefused('not_super_admin', fn () => app('cms.extension_installer')->deletePluginDirectory('adv-raw', LifecycleActor::user($editor)));
        $this->assertDirectoryExists($dir);
    }

    public function test_the_registry_primitive_refuses_a_non_super_admin_actor_even_when_called_directly(): void
    {
        $this->purgeablePlugin('adv-registry');
        $editor = $this->userWithRole('editor');
        $this->reauth($editor);

        $this->assertRefused('not_super_admin', fn () => app('cms.extension')->markPluginActive('adv-registry', LifecycleActor::user($editor)));
        $this->assertFalse(app('cms.extension')->isPluginActive('adv-registry'));
    }
}
