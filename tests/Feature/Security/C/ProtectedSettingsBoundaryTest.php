<?php

declare(strict_types=1);

namespace Tests\Feature\Security\C;

use App\Filament\Admin\Pages\ScriptSettingsPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Mail\MailSettingsRepository;
use TheNguyen\CMS\Security\Settings\PrivilegedSettingsService;
use TheNguyen\CMS\Security\Settings\ProtectedSettingException;
use TheNguyen\CMS\Security\Settings\ProtectedSettingGrant;
use TheNguyen\CMS\Security\Settings\ProtectedSettings;
use TheNguyen\CMS\Security\Settings\ScriptSettingsService;
use TheNguyen\CMS\Services\ExtensionManager;
use TheNguyen\CMS\Services\SettingsManager;

/**
 * Protected settings are written only by
 * their owning service; generic paths refuse them before any DB or cache change,
 * for every actor including an effective Super Administrator.
 */
final class ProtectedSettingsBoundaryTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    /** Protected keys the generic paths must refuse. */
    private const PROTECTED = [
        'extensions.active_plugins', 'extensions.install_errors', 'extensions.permission_sync_pending',
        'theme.active', 'auth.default_role_id', 'auth.registration_enabled', 'auth.email_verification_required',
        'mail.host', 'mail.password', 'scripts.head_inline', 'scripts.enabled', 'security.anything',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        $this->rawSet('extensions.active_plugins', ['kept-plugin']);
        $this->rawSet('theme.active', 'default');
        $this->rawSet('auth.default_role_id', $this->roleId('subscriber'));
        settings()->clearCache();
    }

    private function settings(): SettingsManager
    {
        return app('cms.settings');
    }

    /** Fixture-only direct write (outside the application boundary). */
    private function rawSet(string $key, mixed $value): void
    {
        [$group, $name] = explode('.', $key, 2);
        DB::table('cms_settings')->updateOrInsert(['group' => $group, 'key' => $name], [
            'value' => is_array($value) ? json_encode($value) : (string) $value,
            'type' => is_array($value) ? 'array' : (is_int($value) ? 'integer' : 'string'),
            'autoload' => true, 'is_public' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return DB::table('cms_settings')->orderBy('id')->get(['group', 'key', 'value'])->map(fn ($r) => (array) $r)->all();
    }

    private function assertProtectedRefusal(\Closure $write): void
    {
        $before = $this->snapshot();
        $cached = [$this->settings()->get('extensions.active_plugins'), $this->settings()->get('theme.active'), $this->settings()->get('auth.default_role_id')];

        try {
            $write();
            $this->fail('expected a protected-setting refusal');
        } catch (ProtectedSettingException $e) {
            $this->assertContains($e->reasonCode(), ['protected_setting', 'protected_setting_owner', 'protected_setting_scope']);
        }

        $this->assertSame($before, $this->snapshot(), 'a refused write must not change the database');
        $this->assertSame($cached, [$this->settings()->get('extensions.active_plugins'), $this->settings()->get('theme.active'), $this->settings()->get('auth.default_role_id')], 'a refused write must not change the cache');
    }

    public function test_generic_set_forget_and_localized_writes_refuse_every_protected_key(): void
    {
        foreach (self::PROTECTED as $key) {
            $this->assertProtectedRefusal(fn () => $this->settings()->set($key, 'x'));
            $this->assertProtectedRefusal(fn () => $this->settings()->forget($key));
            $this->assertProtectedRefusal(fn () => $this->settings()->setLocalized($key, 'en', 'x'));
            $this->assertProtectedRefusal(fn () => $this->settings()->forgetLocalized($key, 'en'));
        }
    }

    public function test_an_effective_super_administrator_with_recent_authentication_cannot_use_the_generic_path(): void
    {
        $this->reauth($this->userWithRole('super-admin'));

        $this->assertProtectedRefusal(fn () => settings()->set('extensions.active_plugins', ['evil']));
        $this->assertProtectedRefusal(fn () => settings()->set('theme.active', 'evil'));
        $this->assertProtectedRefusal(fn () => settings()->set('auth.default_role_id', $this->roleId('admin')));
        $this->assertProtectedRefusal(fn () => settings()->set('scripts.head_inline', [['code' => 'x']]));
    }

    public function test_collation_equivalent_spellings_are_refused(): void
    {
        foreach ([
            'Extensions.Active_Plugins', 'EXTENSIONS.ACTIVE_PLUGINS', 'extensions.active_plugins ', 'extensions .active_plugins',
            "ext\u{200B}ensions.active_plugins", 'Thème.Active', "theme.active\t", 'AUTH.Default_Role_Id', 'Scripts.Head_Inline',
            "auth.default_role_id\x00",
        ] as $variant) {
            $this->assertSame(ProtectedSettings::SYSTEM, ProtectedSettings::classOf($variant), $variant);
            $this->assertProtectedRefusal(fn () => $this->settings()->set($variant, 'x'));
        }
    }

    /** Review F1: keys whose stored group is falsy are read back under another key. */
    public function test_keys_that_alias_a_protected_key_through_an_empty_or_zero_group_are_refused(): void
    {
        foreach (['.extensions.active_plugins', '..theme.active', '0.theme.active', '.auth.default_role_id', '0.scripts.head_inline', '.mail.host', ' .extensions.install_errors'] as $alias) {
            $this->assertProtectedRefusal(fn () => $this->settings()->set($alias, ['evil-plugin']));
            $this->assertProtectedRefusal(fn () => $this->settings()->forget($alias));
            $this->assertProtectedRefusal(fn () => $this->settings()->setLocalized($alias, 'en', 'x'));
        }

        $this->assertSame(['kept-plugin'], $this->settings()->refresh()['extensions.active_plugins']);
        $this->assertSame('default', $this->settings()->get('theme.active'));
        $this->assertSame(0, DB::table('cms_settings')->whereIn('group', ['', '0'])->count());
    }

    /** Review F2: a write inside a transaction clears the cache again after COMMIT. */
    public function test_a_write_inside_a_transaction_clears_the_cache_again_after_commit(): void
    {
        DB::transaction(function (): void {
            $this->settings()->set('general.site_tagline', 'Inside');
            // A concurrent reader refills the cache before COMMIT.
            $this->settings()->refresh();
            $this->assertTrue($this->settings()->isCached());
        });

        $this->assertFalse($this->settings()->isCached(), 'the cache is cleared once the write commits');
        $this->assertSame('Inside', $this->settings()->get('general.site_tagline'));
    }

    /** Follow-up review N1: a rolled-back write never leaves its uncommitted value cached. */
    public function test_a_rolled_back_write_does_not_leave_its_value_cached(): void
    {
        $this->settings()->set('general.site_tagline', 'Committed');

        try {
            DB::transaction(function (): void {
                $this->settings()->set('general.site_tagline', 'Uncommitted');
                // A later read in the same transaction caches the uncommitted row.
                $this->assertSame('Uncommitted', $this->settings()->refresh()['general.site_tagline']);

                throw new \RuntimeException('roll back');
            });
        } catch (\RuntimeException) {
        }

        $this->assertFalse($this->settings()->isCached(), 'the cache is cleared when the transaction rolls back');
        $this->assertSame('Committed', $this->settings()->get('general.site_tagline'));
    }

    public function test_an_ordinary_key_is_still_writable_and_a_refusal_is_audited(): void
    {
        $this->settings()->set('general.site_tagline', 'Hello');
        $this->assertSame('Hello', $this->settings()->get('general.site_tagline'));

        $this->assertProtectedRefusal(fn () => $this->settings()->set('theme.active', 'evil'));
        $this->assertSame(1, $this->events('settings.protected_write', 'denied'));
    }

    public function test_only_an_owning_service_can_issue_a_grant(): void
    {
        $this->assertProtectedRefusal(fn () => ProtectedSettingGrant::issue());
    }

    public function test_a_grant_covers_only_its_owners_keys(): void
    {
        $extensionGrant = \Closure::bind(static fn () => ProtectedSettingGrant::issue(), null, ExtensionManager::class)();
        $this->assertTrue($extensionGrant->covers('extensions.active_plugins'));
        $this->assertProtectedRefusal(fn () => $this->settings()->writeProtected($extensionGrant, 'theme.active', 'evil'));
        $this->assertProtectedRefusal(fn () => $this->settings()->writeProtected($extensionGrant, 'auth.default_role_id', 1));

        $privileged = \Closure::bind(static fn () => ProtectedSettingGrant::issue(), null, PrivilegedSettingsService::class)();
        $this->assertTrue($privileged->covers('auth.registration_enabled'));
        $this->assertFalse($privileged->covers('auth.default_role_id'), 'the registration role has its own owner');
        $this->assertFalse($privileged->covers('extensions.active_plugins'));

        $this->assertProtectedRefusal(fn () => clone $privileged);
    }

    public function test_privileged_settings_need_a_super_administrator_with_recent_authentication(): void
    {
        $service = app(PrivilegedSettingsService::class);
        $admin = $this->userWithRole('admin');
        $super = $this->userWithRole('super-admin');

        $this->actingAs($admin);
        $this->assertRefused('not_super_admin', fn () => $service->set($admin, 'auth.registration_enabled', false, 'boolean'));

        $this->actingAs($super);
        $this->assertRefused('reauth_required', fn () => $service->set($super, 'auth.registration_enabled', false, 'boolean'));
        $this->assertNull(DB::table('cms_settings')->where('group', 'auth')->where('key', 'registration_enabled')->value('value'));

        $this->reauth($super);
        $service->set($super, 'auth.registration_enabled', false, 'boolean');
        $this->assertFalse((bool) settings('auth.registration_enabled'));
        $this->assertSame(1, $this->events('settings.privileged.update'));
        $this->assertRefused('not_super_admin', fn () => $service->set($admin, 'auth.registration_enabled', true, 'boolean'));
    }

    public function test_mail_repository_rechecks_the_actor_itself(): void
    {
        $repository = app(MailSettingsRepository::class);
        $admin = $this->userWithRole('admin');
        $super = $this->userWithRole('super-admin');
        $input = ['enabled' => true, 'mailer' => 'smtp', 'host' => 'smtp.invalid', 'from_address' => 'site@example.test'];

        $this->actingAs($admin);
        $this->assertRefused('not_super_admin', fn () => $repository->save($input, $admin));
        $this->actingAs($super);
        $this->assertRefused('reauth_required', fn () => $repository->save($input, $super));
        $this->assertNull(settings('mail.host'));

        $this->reauth($super);
        DB::transaction(fn () => $repository->save($input, $super));
        $this->assertSame('smtp.invalid', settings('mail.host'));
    }

    public function test_script_settings_are_super_administrator_only_with_recent_authentication(): void
    {
        $service = app(ScriptSettingsService::class);
        $admin = $this->userWithRole('admin');
        $super = $this->userWithRole('super-admin');
        $values = ['scripts.head_inline' => [[['key' => 'k', 'enabled' => true, 'priority' => 10, 'code' => 'console.log(1)']], 'array']];

        $this->actingAs($admin);
        $this->assertTrue(cms_can('settings.manage'), 'the Administrator holds settings.manage');
        $this->assertFalse(ScriptSettingsPage::canAccess());
        $this->get(ScriptSettingsPage::getUrl())->assertForbidden();
        $this->assertRefused('not_super_admin', fn () => $service->save($admin, $values));

        $this->actingAs($super);
        $this->assertTrue(ScriptSettingsPage::canAccess());
        $this->assertRefused('reauth_required', fn () => $service->save($super, $values));
        $this->assertNull(settings('scripts.head_inline'));

        $this->reauth($super);
        $this->assertRefused('unknown_script_setting', fn () => $service->save($super, ['scripts.evil' => ['x', 'string']]));
        $service->save($super, $values);
        $this->assertCount(1, settings('scripts.head_inline'));
        $this->assertSame(1, $this->events('settings.scripts.update'));
    }

    public function test_lifecycle_owner_writes_through_its_grant(): void
    {
        $this->assertSame(['kept-plugin'], settings('extensions.active_plugins'));

        $writer = \Closure::bind(fn () => $this->storeActive(['other']), app('cms.extension'), ExtensionManager::class);
        $writer();

        $this->assertSame(['other'], settings('extensions.active_plugins'));
    }
}
