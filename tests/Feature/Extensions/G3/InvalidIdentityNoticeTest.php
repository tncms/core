<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions\G3;

use App\Filament\Admin\Pages\InstalledPluginsPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\Support\SuperAdminFixture;
use Tests\Support\TrustedLifecycle;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\FaultIsolation\PluginStateNotice;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext;
use TheNguyen\CMS\Services\ExtensionManager;

/**
 * P09 G3 WP-A2: TD-CORE-021 (a configured-active plugin whose identity became invalid after an upgrade was only
 * logged and could be labelled "files missing"), TD-CORE-023 L-1 (that warning repeated on every boot) and the
 * keying finding L3. The admin must be able to tell invalid identity, missing files and unmet requirements apart,
 * without any automatic lifecycle change and without exposing filesystem paths.
 */
final class InvalidIdentityNoticeTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        $this->seedRbac();
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-g3-a2-'.getmypid();
        File::deleteDirectory($this->root);
        File::ensureDirectoryExists($this->root.'/plugins');
        config(['cms.paths.plugins' => $this->root.'/plugins']);
        app('cms.extension')->flushRegistry();
    }

    protected function tearDown(): void
    {
        RecoveryContext::forceForTesting(null);
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    /** A folder copied by hand (no installer). @param array<string, mixed> $extra */
    private function place(string $folder, array $manifest): void
    {
        File::ensureDirectoryExists($this->root.'/plugins/'.$folder);
        File::put($this->root.'/plugins/'.$folder.'/plugin.json', (string) json_encode($manifest));
        app('cms.extension')->flushRegistry();
    }

    private function manifest(string $slug, array $extra = []): array
    {
        return ['name' => 'A2 '.$slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 'Test'] + $extra;
    }

    /** @param list<string> $slugs written straight to the registry, as an older Core left them */
    private function markActive(array $slugs): void
    {
        \Tests\Support\ProtectedSettingsFixture::set('extensions.active_plugins', $slugs, 'array');
        app('cms.extension')->flushRegistry();
    }

    /** @return array<string, string> */
    private function states(): array
    {
        app('cms.extension')->flushRegistry();

        return app('cms.extension')->configuredActiveStates();
    }

    private function superAdmin(): \App\Models\User
    {
        $user = \App\Models\User::factory()->create();
        SuperAdminFixture::grant($user);

        return $user->fresh();
    }

    // --- keying (L3) and labelling ---------------------------------------------------------------

    public function test_an_active_slug_whose_folder_now_fails_identity_is_invalid_not_missing(): void
    {
        $this->place('My_Plugin_v2', $this->manifest('my-plugin'));   // folder differs from slug
        $this->place('acme', $this->manifest('Acme'));                 // manifest slug outside the grammar
        $this->place('bar', $this->manifest('baz', ['version' => null])); // missing field, keyed by manifest slug before
        $this->markActive(['my-plugin', 'Acme', 'bar']);

        $states = $this->states();

        $this->assertSame(ExtensionManager::STATE_INVALID, $states['my-plugin']);
        $this->assertSame(ExtensionManager::STATE_INVALID, $states['Acme']);
        $this->assertSame(ExtensionManager::STATE_INVALID, $states['bar']);
    }

    public function test_entries_keep_the_slug_key_and_add_folder_and_manifest_slug(): void
    {
        $this->place('My_Plugin_v2', $this->manifest('my-plugin'));

        $entry = collect(app('cms.extension')->invalidPlugins())->firstWhere('folder', 'My_Plugin_v2');

        $this->assertIsArray($entry);
        $this->assertSame('My_Plugin_v2', $entry['slug'], 'backward compatible key');
        $this->assertSame('my-plugin', $entry['manifest_slug']);
    }

    public function test_a_case_only_folder_difference_follows_the_filesystem(): void
    {
        $this->place('Shop', $this->manifest('Shop'));
        $this->markActive(['shop']);

        // Windows folders are case-insensitive, so the folder IS the configured plugin; elsewhere it is another folder.
        $this->assertSame(DIRECTORY_SEPARATOR === '\\' ? ExtensionManager::STATE_INVALID : ExtensionManager::STATE_MISSING, $this->states()['shop']);
    }

    /** "needy" was activated while its dependency was present; the dependency's folder then disappeared. */
    private function incompatible(): void
    {
        $this->place('absent-dep', $this->manifest('absent-dep'));
        $this->place('needy', $this->manifest('needy', ['requires' => ['plugins' => ['absent-dep' => '^1.0']]]));
        $this->assertTrue(app('cms.plugin_lifecycle')->activate('absent-dep', TrustedLifecycle::actor())->success);
        app('cms.extension')->flushRegistry();
        $this->assertTrue(app('cms.plugin_lifecycle')->activate('needy', TrustedLifecycle::actor())->success);
        File::deleteDirectory($this->root.'/plugins/absent-dep');
        app('cms.extension')->flushRegistry();
    }

    public function test_valid_missing_and_incompatible_plugins_keep_distinct_states(): void
    {
        $this->place('good', $this->manifest('good'));
        $this->assertTrue(app('cms.plugin_lifecycle')->activate('good', TrustedLifecycle::actor())->success);
        $this->incompatible();
        $this->markActive([...app('cms.extension')->activePluginSlugs(), 'gone']);

        $states = $this->states();

        $this->assertSame(ExtensionManager::STATE_ACTIVE, $states['good']);
        $this->assertSame(ExtensionManager::STATE_MISSING, $states['gone']);
        $this->assertSame(ExtensionManager::STATE_MISSING, $states['absent-dep']);
        $this->assertSame(ExtensionManager::STATE_DEPENDENCY_SKIPPED, $states['needy']);
    }

    public function test_the_installed_plugins_page_labels_each_state(): void
    {
        $this->incompatible();
        $this->place('My_Plugin_v2', $this->manifest('my-plugin'));
        $this->markActive([...app('cms.extension')->activePluginSlugs(), 'my-plugin']);
        $this->actingAs($this->superAdmin());
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));

        Livewire::test(InstalledPluginsPage::class)
            ->call('loadTable')
            ->assertSee(tn_trans('Active, manifest invalid'))
            ->assertSee(tn_trans('Active, files missing'))
            ->assertSee(tn_trans('Active, requirements not met'))
            ->assertDontSee($this->root);
    }

    // --- the notice ---------------------------------------------------------------------------

    public function test_a_super_admin_sees_a_notice_with_a_count_per_state(): void
    {
        $this->place('My_Plugin_v2', $this->manifest('my-plugin'));
        $this->markActive(['my-plugin', 'gone']);
        $owner = $this->superAdmin();

        $message = app(PluginStateNotice::class)->message($owner);

        $this->assertNotNull($message);
        // The site's locale applies (tn_trans); the counts per state are what matters.
        $this->assertSame(tn_trans(':count configured-active plugins are not running: :parts.', [
            'count' => 2,
            'parts' => tn_trans(':count invalid manifest or identity', ['count' => 1]).', '.tn_trans(':count files missing', ['count' => 1]),
        ]), $message);

        $html = $this->actingAs($owner)->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('data-tncms-notice="plugin-state"', (string) $html);
        $this->assertStringContainsString('/admin/plugins', (string) $html);
        $this->assertStringNotContainsString($this->root, (string) $html, 'no filesystem path');
    }

    public function test_the_notice_is_hidden_from_non_super_admins_in_recovery_and_when_all_plugins_run(): void
    {
        $this->markActive(['gone']);

        $this->assertNull(app(PluginStateNotice::class)->message(null));
        $this->assertNull(app(PluginStateNotice::class)->message($this->plainUser()));
        $admin = \App\Models\User::factory()->create();
        $this->customRole('plugin-viewer', ['admin.access', 'plugins.view'])->users()->attach($admin->id);
        app('cms.permission')->flushResolutionCache();
        $this->assertNull(app(PluginStateNotice::class)->message($admin->fresh()));

        $owner = $this->superAdmin();
        RecoveryContext::forceForTesting('cli');
        RecoveryContext::decide(base_path());
        $this->assertTrue(RecoveryContext::active());
        $this->assertNull(app(PluginStateNotice::class)->message($owner));
        RecoveryContext::forceForTesting(null);

        $this->markActive([]);
        $this->assertNull(app(PluginStateNotice::class)->message($owner));
    }

    public function test_the_notice_never_throws(): void
    {
        $owner = $this->superAdmin();
        $broken = \Mockery::mock(ExtensionManager::class);
        $broken->shouldReceive('configuredActiveStates')->andThrow(new \RuntimeException('C:\\secret\\path boom'));
        $this->app->instance('cms.extension', $broken);

        $this->assertNull(app(PluginStateNotice::class)->message($owner));
        $this->assertSame('', app(PluginStateNotice::class)->html($owner));
    }

    // --- no lifecycle side effects ----------------------------------------------------------------

    public function test_showing_states_changes_nothing_and_an_invalid_identity_cannot_be_activated(): void
    {
        $this->place('My_Plugin_v2', $this->manifest('my-plugin'));
        $this->markActive(['my-plugin']);
        $owner = $this->superAdmin();

        $this->actingAs($owner)->get('/admin')->assertOk();
        app(PluginStateNotice::class)->message($owner);
        $this->assertSame(['my-plugin'], app('cms.extension')->activePluginSlugs(), 'no automatic deactivation');

        $this->markActive([]);
        $this->assertFalse(app('cms.plugin_lifecycle')->activate('my-plugin', TrustedLifecycle::actor())->success);
        $this->assertSame([], app('cms.extension')->activePluginSlugs(), 'no automatic activation');
    }

    public function test_deactivate_still_reconciles_an_invalid_identity(): void
    {
        $this->place('My_Plugin_v2', $this->manifest('my-plugin'));
        $this->markActive(['my-plugin']);

        app('cms.plugin_lifecycle')->deactivate('my-plugin', TrustedLifecycle::actor());

        app('cms.extension')->flushRegistry();
        $this->assertSame([], app('cms.extension')->activePluginSlugs());
    }

    // --- TD-CORE-023 L-1: the boot warning ------------------------------------------------------------

    public function test_the_boot_warning_is_logged_once_per_state_change_not_on_every_boot(): void
    {
        $this->place('Upper', $this->manifest('Upper')); // invalid, and keyed the same before and after the fix
        $this->markActive(['Upper']);
        Log::spy();

        foreach ([1, 2, 3] as $_) {
            app('cms.extension')->flushRegistry();
            app('cms.extension')->bootActivePlugins();
        }
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $m): bool => str_contains($m, '"Upper" was not booted: invalid'))->once();

        $this->markActive(['Upper', 'gone']); // the state changed: say so again
        app('cms.extension')->bootActivePlugins();
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $m): bool => str_contains($m, '"gone" was not booted: missing'))->once();
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $m): bool => str_contains($m, '"Upper" was not booted: invalid'))->twice();

        // Review M-1: the same set recurring is said again once the remembered signature expires (a day).
        $this->markActive(['Upper']);
        app('cms.extension')->bootActivePlugins();
        $this->travel(25)->hours();
        app('cms.extension')->flushRegistry();
        app('cms.extension')->bootActivePlugins();
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $m): bool => str_contains($m, '"Upper" was not booted: invalid'))->times(4);
    }
}
