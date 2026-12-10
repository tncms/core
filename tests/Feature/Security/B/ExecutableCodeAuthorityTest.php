<?php

declare(strict_types=1);

namespace Tests\Feature\Security\B;

use App\Filament\Admin\Pages\InstalledPluginsPage;
use App\Filament\Admin\Pages\MailSettingsPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\SystemContext;

/**
 * Executable-code lifecycle, SMTP and the
 * Plugin Editor are Super Administrator only, enforced at the service
 * and on every HTTP / Livewire request — not by hidden buttons.
 */
final class ExecutableCodeAuthorityTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private const PLUGIN = 'hello-world';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        $this->assertFalse(app('cms.extension')->isPluginActive(self::PLUGIN), 'fixture plugin starts inactive');
    }

    protected function tearDown(): void
    {
        if (app('cms.extension')->isPluginActive(self::PLUGIN)) {
            app('cms.extension')->deactivatePlugin(self::PLUGIN, LifecycleActor::system(SystemContext::console('phpunit')));
        }

        parent::tearDown();
    }

    public function test_administrator_holding_plugins_activate_is_refused_at_the_service(): void
    {
        $admin = $this->userWithRole('admin');
        $this->assertTrue(app('cms.permission')->userCan($admin, 'plugins.activate'), 'the slug alone no longer suffices');
        $this->reauth($admin);

        $this->assertRefused('not_super_admin', fn () => app('cms.plugin_lifecycle')->activate(self::PLUGIN, LifecycleActor::user($admin)));
        $this->assertRefused('not_super_admin', fn () => app('cms.extension')->activatePlugin(self::PLUGIN, LifecycleActor::user($admin)));
        $this->assertRefused('not_super_admin', fn () => app('cms.theme')->activate('default', LifecycleActor::user($admin)));
        $this->assertRefused('not_super_admin', fn () => app('cms.extension_installer')->deletePlugin(self::PLUGIN, LifecycleActor::user($admin)));
        $this->assertFalse(app('cms.extension')->isPluginActive(self::PLUGIN));
        $this->assertTrue(is_dir(base_path('plugins/'.self::PLUGIN)), 'files untouched');
    }

    public function test_a_missing_actor_is_refused(): void
    {
        $this->assertRefused('lifecycle_actor_required', fn () => app('cms.plugin_lifecycle')->activate(self::PLUGIN));
        $this->assertRefused('lifecycle_actor_required', fn () => app('cms.extension_installer')->installPluginFromZip(base_path('missing.zip')));
        $this->assertFalse(app('cms.extension')->isPluginActive(self::PLUGIN));
    }

    public function test_super_admin_needs_recent_authentication(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->actingAs($owner);

        $this->assertRefused('reauth_required', fn () => app('cms.plugin_lifecycle')->activate(self::PLUGIN, LifecycleActor::user($owner)));

        $this->reauth($owner);
        $this->assertTrue(app('cms.plugin_lifecycle')->activate(self::PLUGIN, LifecycleActor::user($owner))->success);
        $this->assertTrue(app('cms.extension')->isPluginActive(self::PLUGIN));
    }

    public function test_installer_and_migration_contexts_carry_no_lifecycle_capability(): void
    {
        $this->assertRefused('system_context_not_allowed', fn () => app('cms.plugin_lifecycle')->activate(self::PLUGIN, LifecycleActor::system(SystemContext::migration('x'))));
    }

    public function test_livewire_action_by_an_administrator_changes_nothing(): void
    {
        $admin = $this->userWithRole('admin');
        $this->reauth($admin);

        Livewire::test(InstalledPluginsPage::class)->call('activate', self::PLUGIN);

        $this->assertFalse(app('cms.extension')->isPluginActive(self::PLUGIN));
    }

    public function test_mail_settings_are_super_admin_only_and_need_recent_authentication(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);
        $this->get(MailSettingsPage::getUrl())->assertForbidden();

        $owner = $this->userWithRole('super-admin');
        $this->actingAs($owner);
        $this->get(MailSettingsPage::getUrl())->assertOk();

        Livewire::test(MailSettingsPage::class)->call('save');
        $this->assertSame(0, $this->events('settings.mail.update'), 'no write without recent authentication');
    }

    /**
     * Real HTTP requests against the panel with built assets: a
     * 500 is never accepted as evidence of enforcement.
     *
     * @return array<string, array{0: ?string, 1: array<string, int>}>
     */
    public static function actorMatrix(): array
    {
        $paths = ['plugins/editor', 'plugins/install', 'themes/install', 'mail-settings', 'roles', 'users'];

        return [
            'subscriber' => ['subscriber', array_fill_keys($paths, 403)],
            'author' => ['author', array_fill_keys($paths, 403)],
            'editor' => ['editor', array_fill_keys($paths, 403)],
            'administrator' => ['admin', ['plugins/editor' => 403, 'plugins/install' => 403, 'themes/install' => 403, 'mail-settings' => 403, 'roles' => 403, 'users' => 200]],
            'roles.manage holder' => ['@roles.manage', array_fill_keys($paths, 403)],
            'super admin' => ['super-admin', array_fill_keys($paths, 200)],
        ];
    }

    /**
     * @param  array<string, int>  $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('actorMatrix')]
    public function test_http_actor_matrix(string $actor, array $expected): void
    {
        if ($actor === '@roles.manage') {
            $user = User::factory()->create();
            $this->customRole('role-keeper', ['admin.access', 'roles.manage'])->users()->attach($user->id);
            app('cms.permission')->flushResolutionCache();
        } else {
            $user = $this->userWithRole($actor);
        }

        $this->actingAs($user);
        $actual = [];

        foreach (array_keys($expected) as $path) {
            $actual[$path] = $this->get('/admin/'.$path)->getStatusCode();
        }

        $this->assertSame($expected, $actual);
    }

    public function test_guest_is_sent_to_login(): void
    {
        foreach (['plugins/editor', 'mail-settings', 'roles', 'users'] as $path) {
            $this->get('/admin/'.$path)->assertRedirect();
        }
    }
}
