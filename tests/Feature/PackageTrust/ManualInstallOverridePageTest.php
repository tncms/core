<?php

declare(strict_types=1);

namespace Tests\Feature\PackageTrust;

use App\Filament\Admin\Pages\InstallPluginPage;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Support\PackageTrust\BuildsTrustPackages;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsRolePermissionSeeder;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\PackageTrust\ManualInstallTrustGate;

/**
 * The override is an explicit, default-off, per-attempt Super Admin
 * confirmation on the existing Install Plugin page. A plain admin with
 * plugins.install never gets the confirmation; nothing is remembered.
 */
final class ManualInstallOverridePageTest extends TestCase
{
    use BuildsTrustPackages;
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsRolePermissionSeeder::class);
        $this->root = $this->tmpDir().'/site';
        File::ensureDirectoryExists($this->root.'/plugins');
        File::ensureDirectoryExists($this->root.'/trust');
        file_put_contents($this->root.'/trust/bootstrap.json', (string) file_get_contents(__DIR__.'/../../Fixtures/PackageTrust/interop-r1/bootstrap.json'));
        config([
            'cms.paths.plugins' => $this->root.'/plugins',
            'cms.package_trust.mode' => 'test',
            'cms.package_trust.test_bootstrap' => $this->root.'/trust/bootstrap.json',
        ]);
        // Real Super Admin check (auth + PermissionManager); only the store location is isolated.
        $this->app->instance('cms.package_trust_gate', new ManualInstallTrustGate(storageRoot: $this->root.'/trust'));
        $this->app->forgetInstance('cms.extension_installer');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        // Test isolation: the forged-property test makes
        // Livewire throw on purpose, which skips Livewire's own flushState(), so the process-static back-button
        // cache flag stayed on and a later test's public response carried `no-store`. Flush through Livewire's API.
        Livewire::flushState();
        $this->removeTrustTmp();
        parent::tearDown();
    }

    public function test_super_admin_must_confirm_an_unsigned_package_explicitly_once(): void
    {
        $this->actingAs($user = $this->user('super-admin'));
        // Installing code requires recent authentication.
        \TheNguyen\CMS\Security\RecentAuthentication::confirm($user);
        $zip = UploadedFile::fake()->createWithContent('page-plugin.zip', (string) file_get_contents($this->pluginZip('page-plugin', '1.0.0')));

        $page = Livewire::test(InstallPluginPage::class)
            ->fillForm(['zip' => $zip])
            ->call('install');

        $pending = $page->get('pendingOverride');
        $this->assertSame(['UNSIGNED', 'unsigned', 'page-plugin'], [$pending['classification'], $pending['reason'], $pending['slug']]);
        $this->assertDirectoryDoesNotExist($this->root.'/plugins/page-plugin', 'first submit never installs');
        $page->assertSee($pending['sha256'])->assertFormSet(['override_confirm' => false]);

        $page->fillForm(['override_confirm' => true])->call('install');

        $this->assertFileExists($this->root.'/plugins/page-plugin/plugin.json');
        $this->assertNull($page->get('pendingOverride'));
        $this->assertFalse(app('cms.extension')->isPluginActive('page-plugin'));
    }

    /**
     * The Install Plugin page
     * itself is Super Administrator only, so a plain admin no longer reaches the form at all (stronger than .42, where
     * the admin reached the page but never the override). Same intent: the admin gets no override and installs nothing.
     */
    public function test_admin_without_super_admin_cannot_reach_the_override(): void
    {
        $this->actingAs($this->user('admin'));

        $this->assertFalse(InstallPluginPage::canAccess());
        $this->get(InstallPluginPage::getUrl())->assertForbidden();
        $this->assertDirectoryDoesNotExist($this->root.'/plugins/page-plugin');
    }

    public function test_the_pending_override_cannot_be_forged_from_the_client(): void
    {
        // Only a Super Administrator can open the page now, so the
        // locked-property protection is exercised by the one role that can reach the form.
        $this->actingAs($user = $this->user('super-admin'));
        \TheNguyen\CMS\Security\RecentAuthentication::confirm($user);
        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        Livewire::test(InstallPluginPage::class)->set('pendingOverride', ['sha256' => str_repeat('a', 64)]);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        Role::query()->where('slug', $role)->firstOrFail()->users()->syncWithoutDetaching([$user->id]);
        app('cms.permission')->flushResolutionCache();

        return $user;
    }
}
