<?php

declare(strict_types=1);

namespace Tests\Feature\Security\B;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Models\Permission;
use TheNguyen\CMS\Security\Rbac\DelegationPolicy;
use TheNguyen\CMS\Services\PermissionManager;

/**
 * Permission security metadata is durable and
 * Core-owned. A fresh PermissionManager stands in for another request, process,
 * reboot or cache clear (the registry is rebuilt from code; nothing else survives).
 */
final class PermissionSecurityMetadataTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private const EXT = 'demoext.secrets.manage';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    /** A new request / process / reboot: the registry holds only what code registers on boot. */
    private function reboot(?\Closure $boot = null): PermissionManager
    {
        $fresh = new PermissionManager;
        if ($boot !== null) {
            $boot($fresh);
        }
        $this->app->instance('cms.permission', $fresh);
        $this->app->instance(PermissionManager::class, $fresh);

        return $fresh;
    }

    /** Registrations from this test file are attributed to the plugin `demoext` (not Core). */
    private function asExtension(): void
    {
        $this->app->instance('cms.extension_identity', new class
        {
            public function isUnderPluginsRoot(string $file): bool
            {
                return str_ends_with(str_replace('\\', '/', $file), 'PermissionSecurityMetadataTest.php');
            }

            public function ownerOfFile(string $file): ?string
            {
                return 'demoext';
            }
        });
    }

    /** Simulates an extension's trusted registration + lifecycle persistence. */
    private function activateExtensionPermission(bool $nonDelegable): void
    {
        $this->asExtension();
        $pm = app('cms.permission');
        $pm->register(self::EXT, 'Manage demo secrets', 'Demo', null, nonDelegable: $nonDelegable);
        $pm->persist([self::EXT]);
        $pm->flushResolutionCache();
    }

    private function delegableRoleWith(string $slug): int
    {
        $role = $this->customRole('ext-role-'.substr(md5($slug.microtime()), 0, 5), ['admin.access', $slug], delegable: true);

        return (int) $role->id;
    }

    public function test_core_permissions_carry_durable_metadata_after_seeding(): void
    {
        $this->assertSame('non_delegable', DB::table('cms_permissions')->where('slug', 'plugins.install')->value('delegation'));
        $this->assertSame('delegable', DB::table('cms_permissions')->where('slug', 'posts.edit')->value('delegation'));
        $this->assertSame(0, DB::table('cms_permissions')->whereNull('delegation')->count(), 'every Core row classified');
    }

    public function test_extension_restriction_survives_a_reboot_without_the_extension(): void
    {
        $this->activateExtensionPermission(nonDelegable: true);
        $this->assertTrue(app('cms.permission')->isNonDelegable(self::EXT));

        // Extension deactivated, failed to boot, or a CLI process that never registers it.
        $pm = $this->reboot();
        $this->assertNull($pm->ownerOf(self::EXT), 'not registered in this process');
        $this->assertTrue($pm->isNonDelegable(self::EXT), 'restriction is durable');

        $manager = $this->userManager(extra: [self::EXT]);
        $roleId = $this->delegableRoleWith(self::EXT);
        $this->assertRefused(DelegationPolicy::ROLE_HAS_NON_DELEGABLE_CAPABILITY, fn () => $this->identities()->syncRoles($this->plainUser(), [$roleId], $manager));
    }

    public function test_holder_of_a_restricted_extension_permission_stays_protected_after_reboot(): void
    {
        $this->activateExtensionPermission(nonDelegable: true);
        $holder = User::factory()->create();
        $this->customRole('secret-keeper', [self::EXT])->users()->attach($holder->id);

        $this->reboot();
        app('cms.permission')->flushResolutionCache();

        $this->assertTrue($this->identities()->isPrivilegedIdentity($holder));
        $this->assertRefused(DelegationPolicy::TARGET_PRIVILEGED, fn () => $this->identities()->updateAccount($holder, ['name' => 'X'], null, $this->userManager(extra: [self::EXT])));
    }

    public function test_extension_update_registering_without_the_flag_cannot_weaken_the_restriction(): void
    {
        $this->activateExtensionPermission(nonDelegable: true);

        $pm = $this->reboot(fn (PermissionManager $p) => $p->register(self::EXT, 'Manage demo secrets', 'Demo'));
        $pm->persist([self::EXT]);
        $pm->flushResolutionCache();

        $this->assertSame('non_delegable', DB::table('cms_permissions')->where('slug', self::EXT)->value('delegation'));
        $this->assertTrue($pm->isNonDelegable(self::EXT));
        $this->assertSame('non_delegable', $pm->delegationClassOf(self::EXT));
    }

    public function test_extension_metadata_cannot_make_a_core_protected_permission_delegable(): void
    {
        DB::table('cms_permissions')->where('slug', 'roles.manage')->update(['delegation' => 'delegable']);
        $pm = $this->reboot();

        $this->assertTrue($pm->isNonDelegable('roles.manage'), 'Core set N is code, not data');
        $pm->register('roles.manage', 'Hijack', 'X');
        $this->assertTrue($pm->isNonDelegable('roles.manage'));
    }

    public function test_unknown_metadata_never_authorizes_new_delegation(): void
    {
        // A row from an extension that predates metadata and is not active now.
        $id = DB::table('cms_permissions')->insertGetId(['name' => 'Legacy', 'slug' => 'legacyext.do', 'group' => 'Legacy', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNotNull($id);
        $pm = $this->reboot();

        $this->assertSame('unknown', $pm->delegationClassOf('legacyext.do'));
        $this->assertTrue($pm->isNonDelegable('legacyext.do'));
        $this->assertFalse($pm->isRegistrationSafe('legacyext.do'), 'contract for P02-C: unknown is never registration-safe');

        $manager = $this->userManager(extra: ['legacyext.do']);
        $roleId = $this->delegableRoleWith('legacyext.do');
        $this->assertRefused(DelegationPolicy::ROLE_HAS_NON_DELEGABLE_CAPABILITY, fn () => $this->identities()->syncRoles($this->plainUser(), [$roleId], $manager));
    }

    public function test_unknown_metadata_does_not_revoke_permission_usage(): void
    {
        DB::table('cms_permissions')->insert(['name' => 'Legacy', 'slug' => 'legacyext.do', 'created_at' => now(), 'updated_at' => now()]);
        $user = User::factory()->create();
        $this->customRole('legacy-role', ['legacyext.do'])->users()->attach($user->id);
        $pm = $this->reboot();

        $this->assertTrue($pm->userCan($user, 'legacyext.do'), 'usage is not delegation');
        $this->assertSame(1, DB::table('cms_role_permissions')->where('permission_id', Permission::query()->where('slug', 'legacyext.do')->value('id'))->count());
    }

    public function test_explicit_trusted_registration_classifies_a_legacy_row(): void
    {
        DB::table('cms_permissions')->insert(['name' => 'Legacy', 'slug' => 'legacyext.do', 'created_at' => now(), 'updated_at' => now()]);
        $this->asExtension();

        $pm = $this->reboot(fn (PermissionManager $p) => $p->register('legacyext.do', 'Legacy', 'Legacy', null, nonDelegable: false));
        $this->assertSame('unknown', $pm->delegationClassOf('legacyext.do'), 'registration alone is not durable metadata');

        $pm->persist(['legacyext.do']);
        $pm->flushResolutionCache();
        $this->assertSame('delegable', $this->reboot()->delegationClassOf('legacyext.do'));
    }

    public function test_extension_permission_without_a_declaration_stays_unknown_after_persist(): void
    {
        $this->asExtension();
        $pm = $this->reboot(fn (PermissionManager $p) => $p->register('undeclared.do', 'Undeclared', 'X'));
        $pm->persist(['undeclared.do']);

        $fresh = $this->reboot();
        $this->assertNull(DB::table('cms_permissions')->where('slug', 'undeclared.do')->value('delegation'));
        $this->assertSame('unknown', $fresh->delegationClassOf('undeclared.do'));
        $this->assertTrue($fresh->isNonDelegable('undeclared.do'));
        $this->assertFalse($fresh->isRegistrationSafe('undeclared.do'));
    }

    public function test_stale_process_memo_cannot_relax_a_concurrently_tightened_restriction(): void
    {
        $this->asExtension();
        $stale = $this->reboot(fn (PermissionManager $p) => $p->register('race.do', 'Race', 'X', null, nonDelegable: false));
        $stale->persist(['race.do']);
        $this->assertSame('delegable', $stale->delegationClassOf('race.do'), 'memo loaded as delegable');

        // Another process (an extension update declaring the restriction) tightens it.
        DB::table('cms_permissions')->where('slug', 'race.do')->update(['delegation' => 'non_delegable']);

        $stale->persist(['race.do']);
        $this->assertSame('non_delegable', DB::table('cms_permissions')->where('slug', 'race.do')->value('delegation'));
        $this->assertSame('non_delegable', $stale->delegationClassOf('race.do'), 'memo refreshed from the stored value');
    }

    public function test_conflicting_in_process_flag_restricts_until_persisted(): void
    {
        DB::table('cms_permissions')->insert(['name' => 'X', 'slug' => 'confl.do', 'delegation' => 'delegable', 'created_at' => now(), 'updated_at' => now()]);

        $pm = $this->reboot(fn (PermissionManager $p) => $p->register('confl.do', 'X', 'X', null, nonDelegable: true));
        $this->assertSame('non_delegable', $pm->delegationClassOf('confl.do'), 'the stricter value wins');

        $pm->persist(['confl.do']);
        $this->assertSame('non_delegable', $this->reboot()->delegationClassOf('confl.do'), 'tightening persists');
    }

    public function test_unreadable_metadata_fails_closed_for_non_core_permissions(): void
    {
        $this->activateExtensionPermission(nonDelegable: false);
        $this->assertFalse(app('cms.permission')->isNonDelegable(self::EXT));

        \Illuminate\Support\Facades\Schema::table('cms_permissions', fn ($t) => $t->dropColumn('delegation'));
        $pm = $this->reboot();

        $this->assertTrue($pm->isNonDelegable(self::EXT));
        $this->assertTrue($pm->isNonDelegable('plugins.install'));
    }

    public function test_metadata_is_not_mass_assignable(): void
    {
        $this->assertNotContains('delegation', (new Permission)->getFillable());
    }
}
