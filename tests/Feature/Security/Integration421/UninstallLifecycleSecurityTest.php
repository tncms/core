<?php

declare(strict_types=1);

namespace Tests\Feature\Security\Integration421;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Security\LifecycleActor;

/**
 * The plugin uninstall lifecycle added on .42 under the
 * .41.1 lifecycle security contract: an uninstall (with or without purging data) is the `plugin.delete` operation —
 * Super Administrator or trusted command, journaled, and the dependency
 * refusal of a deactivation is decided under the plugin's operation lock and journaled as no change.
 */
final class UninstallLifecycleSecurityTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private function root(): string
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-421-uninstall-'.getmypid();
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
        $GLOBALS['__421_hooks'] = [];
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root());
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $manifest */
    private function writePlugin(string $slug, array $manifest = []): string
    {
        $dir = $this->root().DIRECTORY_SEPARATOR.$slug;
        File::ensureDirectoryExists($dir);
        File::put($dir.'/plugin.json', (string) json_encode(['name' => 'P '.$slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => '421 Tests'] + $manifest, JSON_PRETTY_PRINT));
        app('cms.extension')->flushRegistry();

        return $dir;
    }

    private function superAdmin(): LifecycleActor
    {
        $sa = $this->userWithRole('super-admin');
        $this->reauth($sa);

        return LifecycleActor::user($sa);
    }

    /** @return list<string> "action outcome[/reason]" for the extension journal */
    private function journal(): array
    {
        return DB::table('cms_security_events')->where('target_type', 'extension')->orderBy('id')->get()
            ->map(static fn ($r): string => $r->action.' '.$r->outcome.($r->reason_code !== null ? '/'.$r->reason_code : ''))
            ->all();
    }

    /** @return array<string, mixed> */
    private function lastState(): array
    {
        return json_decode((string) DB::table('cms_security_events')->where('target_type', 'extension')->orderByDesc('id')->value('after_state'), true) ?: [];
    }

    public function test_uninstall_without_an_actor_is_refused_and_removes_nothing(): void
    {
        $dir = $this->writePlugin('u-noactor');

        $this->assertRefused('lifecycle_actor_required', fn () => app('cms.plugin_lifecycle')->uninstall('u-noactor'));
        $this->assertRefused('lifecycle_actor_required', fn () => app('cms.plugin_lifecycle')->uninstall('u-noactor', true));
        $this->assertRefused('lifecycle_actor_required', fn () => app('cms.extension_installer')->deletePlugin('u-noactor'));

        $this->assertDirectoryExists($dir);
        // Refused before the journal starts: only the (rate-limited) security denial is recorded.
        $this->assertSame(['plugin.delete denied/lifecycle_actor_required'], $this->journal());
    }

    public function test_an_administrator_without_super_admin_cannot_uninstall_or_purge(): void
    {
        $dir = $this->writePlugin('u-admin');
        $admin = $this->userWithRole('admin');
        $this->reauth($admin);
        $actor = LifecycleActor::user($admin);

        $this->assertRefused('not_super_admin', fn () => app('cms.plugin_lifecycle')->uninstall('u-admin', false, $actor));
        $this->assertRefused('not_super_admin', fn () => app('cms.plugin_lifecycle')->uninstall('u-admin', true, $actor));
        $this->assertRefused('not_super_admin', fn () => app('cms.extension_installer')->deletePlugin('u-admin', $actor));

        $this->assertDirectoryExists($dir);
    }

    public function test_a_super_admin_without_recent_authentication_cannot_uninstall(): void
    {
        $dir = $this->writePlugin('u-stale');
        $sa = $this->userWithRole('super-admin');

        $this->assertRefused('reauth_required', fn () => app('cms.plugin_lifecycle')->uninstall('u-stale', false, LifecycleActor::user($sa)));
        $this->assertDirectoryExists($dir);
    }

    public function test_uninstall_is_journaled_as_plugin_delete_with_the_purge_intent(): void
    {
        $dir = $this->writePlugin('u-journal');

        $result = app('cms.plugin_lifecycle')->uninstall('u-journal', false, $this->superAdmin());

        $this->assertTrue($result->success, $result->message);
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertSame(['plugin.delete started', 'plugin.delete succeeded'], $this->journal());
        $this->assertFalse($this->lastState()['details']['purge_data'] ?? $this->lastState()['purge_data'] ?? null);
    }

    public function test_a_refused_uninstall_is_journaled_as_no_change(): void
    {
        $result = app('cms.plugin_lifecycle')->uninstall('u-not-installed', false, $this->superAdmin());

        $this->assertFalse($result->success);
        $this->assertSame(['plugin.delete started', 'plugin.delete failed/no_change'], $this->journal());
    }

    public function test_the_uninstall_command_runs_as_a_trusted_console_actor_and_is_journaled(): void
    {
        $dir = $this->writePlugin('u-cli');

        $this->artisan('plugin:uninstall', ['slug' => 'u-cli'])->assertSuccessful();

        $this->assertDirectoryDoesNotExist($dir);
        $this->assertSame(['plugin.delete started', 'plugin.delete succeeded'], $this->journal());
    }

    public function test_a_deactivation_blocked_by_an_active_dependent_fires_no_hook_and_is_journaled_as_no_change(): void
    {
        $this->writePlugin('u-base');
        $this->writePlugin('u-addon', ['requires' => ['plugins' => ['u-base' => '*']]]);
        $actor = $this->superAdmin();
        $this->assertTrue(app('cms.plugin_lifecycle')->activate('u-base', $actor)->success);
        $this->assertTrue(app('cms.plugin_lifecycle')->activate('u-addon', $actor)->success);
        add_action('cms.plugin.before_deactivate', static function (): void {
            $GLOBALS['__421_hooks'][] = 'before_deactivate';
        });

        $this->assertFalse(app('cms.plugin_lifecycle')->deactivate('u-base', $actor));

        $this->assertTrue(app('cms.extension')->isPluginActive('u-base'));
        $this->assertSame([], $GLOBALS['__421_hooks']);
        $this->assertSame('plugin.deactivate failed/no_change', array_slice($this->journal(), -1)[0]);
    }
}
