<?php

declare(strict_types=1);

namespace Tests\Feature\Security\C;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Services\PermissionManager;

/**
 * A permission declared without an explicit
 * security classification is never delegable or registration-safe because of its
 * source (plugin, theme, host, trusted PHP, legacy row). Core slugs are classified
 * in code. Delegation and registration safety are independent; non-delegable is
 * never registration-safe. A fresh PermissionManager stands in for a new process.
 */
final class PermissionMetadataPolicyTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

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

    /** Attribute registrations from this file to a plugin, or (null) to non-plugin code (host/theme). */
    private function attributeTo(?string $plugin): void
    {
        $this->app->instance('cms.extension_identity', new class($plugin)
        {
            public function __construct(private readonly ?string $plugin) {}

            public function isUnderPluginsRoot(string $file): bool
            {
                return $this->plugin !== null && str_ends_with(str_replace('\\', '/', $file), 'PermissionMetadataPolicyTest.php');
            }

            public function ownerOfFile(string $file): ?string
            {
                return $this->plugin;
            }
        });
    }

    private function registerAndPersist(string $slug, ?bool $nonDelegable = null, ?bool $registrationSafe = null): PermissionManager
    {
        $pm = app('cms.permission');
        $pm->register($slug, $slug, 'Test', null, nonDelegable: $nonDelegable, registrationSafe: $registrationSafe);
        $pm->persist([$slug]);

        return $this->reboot();
    }

    private function row(string $slug): ?object
    {
        return DB::table('cms_permissions')->where('slug', $slug)->first(['delegation', 'registration']);
    }

    public function test_host_permission_without_metadata_stays_unknown(): void
    {
        $this->attributeTo(null); // host application code resolves to the Core owner
        $pm = $this->registerAndPersist('hostapp.reports.view');

        $this->assertNull($this->row('hostapp.reports.view')->delegation, 'FU-1: the host source no longer implies delegable');
        $this->assertNull($this->row('hostapp.reports.view')->registration);
        $this->assertTrue($pm->isNonDelegable('hostapp.reports.view'));
        $this->assertFalse($pm->isRegistrationSafe('hostapp.reports.view'));
    }

    public function test_theme_permission_without_metadata_stays_unknown(): void
    {
        $this->attributeTo(null); // theme code is outside the plugins root, like the host
        $pm = $this->registerAndPersist('acmetheme.options.edit');

        $this->assertSame('unknown', $pm->delegationClassOf('acmetheme.options.edit'));
        $this->assertSame('unknown', $pm->registrationClassOf('acmetheme.options.edit'));
    }

    public function test_plugin_permission_without_metadata_stays_unknown(): void
    {
        $this->attributeTo('shopx');
        $pm = $this->registerAndPersist('shopx.orders.view');

        $this->assertSame('unknown', $pm->delegationClassOf('shopx.orders.view'));
        $this->assertFalse($pm->isRegistrationSafe('shopx.orders.view'));
    }

    public function test_unknown_legacy_permission_row_is_neither_delegable_nor_registration_safe(): void
    {
        DB::table('cms_permissions')->insert(['slug' => 'legacy.thing', 'name' => 'Legacy', 'created_at' => now(), 'updated_at' => now()]);
        $pm = $this->reboot();

        $this->assertSame('unknown', $pm->delegationClassOf('legacy.thing'));
        $this->assertSame('unknown', $pm->registrationClassOf('legacy.thing'));
    }

    public function test_explicit_classification_from_host_theme_or_plugin_is_honoured(): void
    {
        $this->attributeTo('shopx');
        $pm = $this->registerAndPersist('shopx.wishlist.use', nonDelegable: false, registrationSafe: true);

        $this->assertSame(['delegable', 'safe'], [$this->row('shopx.wishlist.use')->delegation, $this->row('shopx.wishlist.use')->registration]);
        $this->assertTrue($pm->isRegistrationSafe('shopx.wishlist.use'));

        $this->attributeTo(null);
        $pm = $this->registerAndPersist('hostapp.newsletter.subscribe', nonDelegable: false, registrationSafe: true);
        $this->assertTrue($pm->isRegistrationSafe('hostapp.newsletter.subscribe'));
    }

    public function test_delegable_does_not_imply_registration_safe(): void
    {
        $this->attributeTo('shopx');
        $pm = $this->registerAndPersist('shopx.orders.export', nonDelegable: false);

        $this->assertSame('delegable', $pm->delegationClassOf('shopx.orders.export'));
        $this->assertSame('unknown', $pm->registrationClassOf('shopx.orders.export'));
        $this->assertFalse($pm->isRegistrationSafe('shopx.orders.export'));

        // Core: users.edit is delegable but never registration-safe.
        $this->assertSame('delegable', $pm->delegationClassOf('users.edit'));
        $this->assertFalse($pm->isRegistrationSafe('users.edit'));
    }

    public function test_non_delegable_is_never_registration_safe_even_when_declared_safe(): void
    {
        $this->attributeTo('shopx');
        $pm = $this->registerAndPersist('shopx.refunds.issue', nonDelegable: true, registrationSafe: true);

        $this->assertSame('non_delegable', $pm->delegationClassOf('shopx.refunds.issue'));
        $this->assertSame('unsafe', $pm->registrationClassOf('shopx.refunds.issue'));
    }

    public function test_registration_safe_requires_explicit_delegable_classification(): void
    {
        $this->attributeTo('shopx');
        $pm = $this->registerAndPersist('shopx.cart.use', registrationSafe: true);

        $this->assertSame('unknown', $pm->delegationClassOf('shopx.cart.use'));
        $this->assertFalse($pm->isRegistrationSafe('shopx.cart.use'), 'registration-safe never bypasses delegation');
    }

    public function test_protected_core_permission_falsely_declared_registration_safe_stays_unsafe(): void
    {
        $this->attributeTo(null); // host code shares the Core owner and can re-register a Core slug
        $pm = app('cms.permission');
        $pm->register('roles.manage', 'Roles', 'Users', null, nonDelegable: false, registrationSafe: true);
        $pm->register('users.edit', 'Users', 'Users', null, registrationSafe: true);
        $pm->persist(['roles.manage', 'users.edit']);
        $pm = $this->reboot();

        $this->assertSame(['non_delegable', 'unsafe'], [$this->row('roles.manage')->delegation, $this->row('roles.manage')->registration]);
        $this->assertSame('unsafe', $this->row('users.edit')->registration);
        $this->assertFalse($pm->isRegistrationSafe('roles.manage'));
        $this->assertFalse($pm->isRegistrationSafe('users.edit'));
        $this->assertFalse($pm->isRegistrationSafe('admin.access'));
    }

    public function test_extension_slug_in_a_prohibited_namespace_is_never_registration_safe(): void
    {
        $this->attributeTo('shopx');
        $pm = $this->registerAndPersist('users.export_csv', nonDelegable: false, registrationSafe: true);

        $this->assertSame('unsafe', $pm->registrationClassOf('users.export_csv'));
    }

    public function test_conflicting_declarations_resolve_to_the_stricter_class(): void
    {
        $this->attributeTo('shopx');
        $pm = app('cms.permission');
        $pm->register('shopx.coupon.use', 'Coupon', 'Shop', null, nonDelegable: false, registrationSafe: true);
        $pm->persist(['shopx.coupon.use']);
        $this->assertTrue($this->reboot()->isRegistrationSafe('shopx.coupon.use'));

        // Update declares the opposite: unsafe is durable and is never relaxed again.
        $pm = $this->reboot(fn (PermissionManager $p) => $p->register('shopx.coupon.use', 'Coupon', 'Shop', null, nonDelegable: false, registrationSafe: false));
        $pm->persist(['shopx.coupon.use']);
        $pm = $this->reboot(fn (PermissionManager $p) => $p->register('shopx.coupon.use', 'Coupon', 'Shop', null, nonDelegable: false, registrationSafe: true));
        $pm->persist(['shopx.coupon.use']);

        $this->assertSame('unsafe', $this->row('shopx.coupon.use')->registration);
        $this->assertFalse($this->reboot()->isRegistrationSafe('shopx.coupon.use'));
    }

    public function test_stale_process_cannot_weaken_a_concurrently_tightened_registration_restriction(): void
    {
        $this->attributeTo('shopx');
        $stale = app('cms.permission');
        $stale->register('shopx.gift.use', 'Gift', 'Shop', null, nonDelegable: false, registrationSafe: true);
        $stale->persist(['shopx.gift.use']);
        $this->assertSame('safe', $this->row('shopx.gift.use')->registration);

        // Another process tightens the row.
        DB::table('cms_permissions')->where('slug', 'shopx.gift.use')->update(['registration' => 'unsafe']);

        // The stale process (memo still "safe") persists again.
        $stale->persist(['shopx.gift.use']);

        $this->assertSame('unsafe', $this->row('shopx.gift.use')->registration, 'SQL ratchet: unsafe is never relaxed');
    }

    public function test_unavailable_metadata_fails_closed(): void
    {
        $pm = $this->reboot();
        \Illuminate\Support\Facades\Schema::table('cms_permissions', fn ($t) => $t->dropColumn('registration'));
        $pm = $this->reboot();

        $this->assertFalse($pm->isRegistrationSafe('shopx.anything'));
        $this->assertTrue($pm->isRegistrationSafe('media.upload_own'), 'Core classification lives in code');
    }

    public function test_core_registration_safe_set_is_exactly_the_own_media_permissions(): void
    {
        $pm = $this->reboot();
        $safe = array_values(array_filter(array_column($pm->allRegistered(), 'slug'), fn (string $s): bool => $pm->isRegistrationSafe($s)));
        sort($safe);

        $this->assertSame(['media.delete_own', 'media.upload_own', 'media.view_own'], $safe);
    }

    public function test_every_core_registered_permission_has_an_authoritative_classification(): void
    {
        $pm = $this->reboot();
        $unclassified = array_values(array_filter(array_column($pm->allRegistered(), 'slug'), fn (string $s): bool => ! $pm->isCoreClassified($s)));

        $this->assertSame([], $unclassified, 'FU-1: every Core permission is classified in code');
        $this->assertSame([], array_values(array_intersect(PermissionManager::CORE_DELEGABLE, PermissionManager::CORE_NON_DELEGABLE)));
        $this->assertSame(0, DB::table('cms_permissions')->whereNull('registration')->count(), 'every seeded Core row carries registration metadata');
    }
}
