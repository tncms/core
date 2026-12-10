<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use App\Filament\Admin\Pages\InstalledPluginsPage;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Extensions\Concerns\PluginDependencyFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsRolePermissionSeeder;
use TheNguyen\CMS\Models\Role;

/**
 * The admin Installed Plugins page uses
 * the same lifecycle service as the CLI: dependency refusals are explained and
 * Delete runs the uninstall lifecycle (keep data by default, purge on request).
 */
final class InstalledPluginsPageLifecycleTest extends TestCase
{
    use PluginDependencyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPluginRoot();
        $GLOBALS['__pdu_uninstall'] = [];

        $this->seed(CmsRolePermissionSeeder::class);
        $user = User::factory()->create();
        Role::query()->where('slug', 'super-admin')->firstOrFail()->users()->syncWithoutDetaching([$user->id]);
        $this->actingAs($user);
        // Lifecycle changes require recent authentication.
        \TheNguyen\CMS\Security\RecentAuthentication::confirm($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        $this->tearDownPluginRoot();
        parent::tearDown();
    }

    public function test_activation_refusal_names_the_unmet_requirement(): void
    {
        $this->writePlugin('addon', ['requires' => ['plugins' => ['does-not-exist' => '*']]]);

        Livewire::test(InstalledPluginsPage::class)
            ->call('activate', 'addon')
            ->assertNotified();

        $this->assertFalse(app('cms.extension')->isPluginActive('addon'));
    }

    public function test_deactivation_refusal_keeps_the_dependency_active(): void
    {
        $this->writePlugin('base');
        $this->writePlugin('addon', ['requires' => ['plugins' => ['base' => '*']]]);
        app('cms.plugin_lifecycle')->activate('base', \Tests\Support\TrustedLifecycle::actor());
        app('cms.plugin_lifecycle')->activate('addon', \Tests\Support\TrustedLifecycle::actor());

        Livewire::test(InstalledPluginsPage::class)->call('deactivate', 'base');

        $this->assertTrue(app('cms.extension')->isPluginActive('base'));
    }

    public function test_delete_runs_the_lifecycle_keeping_data_by_default(): void
    {
        $this->writePlugin('page-keeper', ['uninstall' => 'Plugins\\PageKeeper\\Uninstaller'], ['src/Uninstaller.php' => $this->uninstallerSource('page-keeper')]);

        Livewire::test(InstalledPluginsPage::class)->call('deletePlugin', 'page-keeper');

        $this->assertSame([['page-keeper', false]], $GLOBALS['__pdu_uninstall']);
        $this->assertDirectoryDoesNotExist($this->pluginsRoot.DIRECTORY_SEPARATOR.'page-keeper');
    }

    public function test_delete_with_purge_passes_the_purge_intent(): void
    {
        $this->writePlugin('page-purger', ['uninstall' => 'Plugins\\PagePurger\\Uninstaller'], ['src/Uninstaller.php' => $this->uninstallerSource('page-purger')]);

        Livewire::test(InstalledPluginsPage::class)->call('deletePlugin', 'page-purger', true);

        $this->assertSame([['page-purger', true]], $GLOBALS['__pdu_uninstall']);
    }
}
