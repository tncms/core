<?php

declare(strict_types=1);

namespace Tests\Feature\Security\G3;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\PackageTrust\BuildsTrustPackages;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsRolePermissionSeeder;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\PackageTrust\ManualInstallTrustGate;
use TheNguyen\CMS\Security\LifecycleActor;

/**
 * P09 G3 WP-A4, TD-CORE-035 / REV-H-04: the package-trust override (installing an UNSIGNED or UNKNOWN_SIGNER package
 * after confirming its sha256) is decided by the LIFECYCLE ACTOR that runs the install, not by whoever happens to be
 * signed in to the web session. The documented rule is "console or system actors cannot override (fail closed)".
 * Real gate (no injected Super Admin check), real PermissionManager.
 */
final class TrustOverrideActorTest extends TestCase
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
        file_put_contents($this->root.'/trust/bootstrap.json', (string) file_get_contents(__DIR__.'/../../../Fixtures/PackageTrust/interop-r1/bootstrap.json'));
        config([
            'cms.paths.plugins' => $this->root.'/plugins',
            'cms.package_trust.mode' => 'test',
            'cms.package_trust.test_bootstrap' => $this->root.'/trust/bootstrap.json',
        ]);
        $this->app->instance('cms.package_trust_gate', new ManualInstallTrustGate(storageRoot: $this->root.'/trust'));
        $this->app->forgetInstance('cms.extension_installer');
        app('cms.extension')->flushRegistry();
    }

    protected function tearDown(): void
    {
        $this->removeTrustTmp();
        parent::tearDown();
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        Role::query()->where('slug', $role)->firstOrFail()->users()->syncWithoutDetaching([$user->id]);
        app('cms.permission')->flushResolutionCache();

        return $user;
    }

    private function install(string $slug, LifecycleActor $actor): \TheNguyen\CMS\Support\InstallResult
    {
        $zip = $this->pluginZip($slug, '1.0.0');

        return app('cms.extension_installer')->installPluginFromZip($zip, false, $actor, null, hash_file('sha256', $zip));
    }

    public function test_a_system_actor_cannot_use_the_override_even_while_a_super_admin_is_signed_in(): void
    {
        $this->actingAs($this->user('super-admin'));

        $r = $this->install('ovr-system', \Tests\Support\TrustedLifecycle::actor());

        $this->assertFalse($r->success, $r->message);
        $this->assertSame('override_requires_super_admin', $r->trust?->reason, $r->message);
        $this->assertDirectoryDoesNotExist($this->root.'/plugins/ovr-system');
    }

    public function test_a_super_admin_actor_can_use_the_confirmed_override(): void
    {
        $this->actingAs($sa = $this->user('super-admin'));
        \TheNguyen\CMS\Security\RecentAuthentication::confirm($sa);

        $r = $this->install('ovr-admin', LifecycleActor::user($sa));

        $this->assertTrue($r->success, $r->message);
        $this->assertSame('UNSIGNED', $r->trust?->result->classification->value);
        $this->assertFileExists($this->root.'/plugins/ovr-admin/plugin.json');
    }
}
