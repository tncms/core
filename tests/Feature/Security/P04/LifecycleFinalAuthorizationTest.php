<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\Support\TrustedLifecycle;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Security\LifecycleActor;
use ZipArchive;

/**
 * Every lifecycle mutation re-authorizes the actor at its final
 * boundary, inside the extension operation lock. The demotion is injected deterministically:
 * the actor's role assignment is removed right after the outer check has read it, so only an
 * in-lock re-check (which re-reads the database) can see it.
 */
final class LifecycleFinalAuthorizationTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        $this->seedRbac();

        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-p04-g7-'.getmypid();
        File::deleteDirectory($this->root);
        File::ensureDirectoryExists($this->root.'/plugins');
        File::copyDirectory(base_path('themes/default'), $this->root.'/themes/default');
        File::copyDirectory(base_path('themes/default'), $this->root.'/themes/alt');
        $manifest = json_decode((string) File::get($this->root.'/themes/alt/theme.json'), true);
        File::put($this->root.'/themes/alt/theme.json', (string) json_encode(['slug' => 'alt', 'name' => 'Alt'] + $manifest));
        config(['cms.paths.plugins' => $this->root.'/plugins', 'cms.paths.themes' => $this->root.'/themes']);

        foreach (['pa', 'pd'] as $slug) {
            File::ensureDirectoryExists($this->root.'/plugins/'.$slug);
            File::put($this->root.'/plugins/'.$slug.'/plugin.json', (string) json_encode(['name' => 'P04 '.$slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 'P04']));
        }

        app('cms.extension')->flushRegistry();
        $this->assertTrue(app('cms.theme')->activate('default', TrustedLifecycle::actor()), 'fixture: default theme active');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function owner(): User
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);

        return $owner;
    }

    /** Remove $user's role assignments once, right after the first read of them. */
    private function demoteAfterOuterCheck(User $user): void
    {
        $done = false;
        Event::listen(QueryExecuted::class, static function (QueryExecuted $q) use (&$done, $user): void {
            if ($done || ! str_starts_with(ltrim(strtolower($q->sql)), 'select') || ! str_contains($q->sql, 'cms_role_user')) {
                return;
            }
            $done = true;
            DB::table('cms_role_user')->where('user_id', $user->id)->delete();
        });
    }

    /** @return list<string> "action outcome[/reason]" for $target */
    private function journal(string $target): array
    {
        return DB::table('cms_security_events')->where('target_type', 'extension')->orderBy('id')->get()
            ->filter(fn ($r): bool => (json_decode((string) $r->after_state, true)['target'] ?? null) === $target)
            ->map(fn ($r): string => $r->action.' '.$r->outcome.($r->reason_code ? '/'.$r->reason_code : ''))
            ->values()->all();
    }

    /** @param  array<string, string>  $files */
    private function pluginZip(string $slug, string $version, array $files = ['src/a.php' => 'a']): string
    {
        $path = $this->root.'/'.$slug.'-'.$version.'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString($slug.'/plugin.json', (string) json_encode(['name' => 'Z', 'slug' => $slug, 'version' => $version, 'author' => 'P04']));
        foreach ($files as $rel => $content) {
            $zip->addFromString($slug.'/'.$rel, $content);
        }
        $zip->close();

        return $path;
    }

    private function requireZip(): void
    {
        if (! extension_loaded('zip')) {
            $this->markTestSkipped('The PHP zip extension is not available.');
        }
    }

    public function test_plugin_installation_rechecks_inside_the_lock(): void
    {
        $owner = $this->owner();
        $this->demoteAfterOuterCheck($owner);

        $this->assertRefused('not_super_admin', fn () => app('cms.plugin_lifecycle')->install('pa', LifecycleActor::user($owner)));
    }

    public function test_zip_installation_rechecks_after_the_slug_lock_and_installs_nothing(): void
    {
        $this->requireZip();
        $owner = $this->owner();
        $zip = $this->pluginZip('zp', '1.0.0');
        $this->demoteAfterOuterCheck($owner);

        $this->assertRefused('not_super_admin', fn () => app('cms.extension_installer')->installPluginFromZip($zip, false, LifecycleActor::user($owner)));
        $this->assertDirectoryDoesNotExist($this->root.'/plugins/zp');
        $this->assertSame(['plugin.install started', 'plugin.install failed/no_change'], $this->journal(basename($zip)));
    }

    public function test_zip_update_rechecks_after_the_slug_lock_and_keeps_the_installed_version(): void
    {
        $this->requireZip();
        $this->assertTrue(app('cms.extension_installer')->installPluginFromZip($this->pluginZip('zp', '1.0.0', ['src/v.php' => 'one']), false, TrustedLifecycle::actor())->success);
        $owner = $this->owner();
        $zip = $this->pluginZip('zp', '2.0.0', ['src/v.php' => 'two']);
        $this->demoteAfterOuterCheck($owner);

        $this->assertRefused('not_super_admin', fn () => app('cms.extension_installer')->installPluginFromZip($zip, true, LifecycleActor::user($owner)));
        $this->assertSame('one', File::get($this->root.'/plugins/zp/src/v.php'));
        $this->assertSame(['plugin.update started', 'plugin.update failed/no_change'], $this->journal(basename($zip)));
    }

    public function test_theme_zip_installation_rechecks_after_the_slug_lock(): void
    {
        $this->requireZip();
        $owner = $this->owner();
        $path = $this->root.'/calm.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach (File::allFiles($this->root.'/themes/alt') as $file) {
            $zip->addFromString('calm/'.str_replace('\\', '/', $file->getRelativePathname()), $file->getRelativePathname() === 'theme.json'
                ? (string) json_encode(['slug' => 'calm', 'name' => 'Calm'] + json_decode($file->getContents(), true))
                : $file->getContents());
        }
        $zip->close();
        $this->demoteAfterOuterCheck($owner);

        $this->assertRefused('not_super_admin', fn () => app('cms.extension_installer')->installThemeFromZip($path, false, LifecycleActor::user($owner)));
        $this->assertDirectoryDoesNotExist($this->root.'/themes/calm');
    }

    public function test_plugin_and_theme_deletion_recheck_inside_the_lock_before_the_journal_starts(): void
    {
        $owner = $this->owner();
        $this->demoteAfterOuterCheck($owner);
        $this->assertRefused('not_super_admin', fn () => app('cms.extension_installer')->deletePlugin('pd', LifecycleActor::user($owner)));
        $this->assertDirectoryExists($this->root.'/plugins/pd');
        $this->assertSame([], $this->journal('pd'), 'refused before the journal records started');

        $owner2 = $this->owner();
        $this->demoteAfterOuterCheck($owner2);
        $this->assertRefused('not_super_admin', fn () => app('cms.extension_installer')->deleteTheme('alt', LifecycleActor::user($owner2)));
        $this->assertDirectoryExists($this->root.'/themes/alt');
        $this->assertSame([], $this->journal('alt'));
    }

    public function test_theme_deactivation_rechecks_inside_the_lock(): void
    {
        $owner = $this->owner();
        $this->demoteAfterOuterCheck($owner);

        $this->assertRefused('not_super_admin', fn () => app('cms.theme')->deactivate(LifecycleActor::user($owner)));
        $this->assertSame('default', app('cms.theme')->committedActiveSlug());
        $this->assertSame([], array_values(array_filter($this->journal('default'), fn (string $r): bool => str_starts_with($r, 'theme.deactivate'))));
    }

    public function test_activation_paths_keep_their_in_lock_check(): void
    {
        $owner = $this->owner();
        $this->demoteAfterOuterCheck($owner);
        $this->assertRefused('not_super_admin', fn () => app('cms.plugin_lifecycle')->activate('pa', LifecycleActor::user($owner)));
        $this->assertFalse(app('cms.extension')->isPluginActive('pa'));

        $owner2 = $this->owner();
        $this->demoteAfterOuterCheck($owner2);
        $this->assertRefused('not_super_admin', fn () => app('cms.theme')->activate('alt', LifecycleActor::user($owner2)));
        $this->assertSame('default', app('cms.theme')->committedActiveSlug());
    }

    public function test_a_demoted_actor_is_refused_up_front_on_the_next_request(): void
    {
        $owner = $this->owner();
        DB::table('cms_role_user')->where('user_id', $owner->id)->delete();

        $this->assertRefused('not_super_admin', fn () => app('cms.extension_installer')->deletePlugin('pd', LifecycleActor::user($owner)));
        $this->assertRefused('not_super_admin', fn () => app('cms.plugin_lifecycle')->install('pa', LifecycleActor::user($owner)));
        $this->assertDirectoryExists($this->root.'/plugins/pd');
    }

    public function test_an_authorized_owner_still_completes_every_path(): void
    {
        $owner = $this->owner();
        $actor = LifecycleActor::user($owner);

        $this->assertTrue(app('cms.plugin_lifecycle')->install('pa', $actor)->success);
        $this->assertTrue(app('cms.extension_installer')->deletePlugin('pd', $actor)->success);
        $this->assertTrue(app('cms.theme')->deactivate($actor));
        $this->assertSame('alt', app('cms.theme')->committedActiveSlug());

        if (extension_loaded('zip')) {
            $this->assertTrue(app('cms.extension_installer')->installPluginFromZip($this->pluginZip('zq', '1.0.0'), false, $actor)->success);
            $this->assertTrue(app('cms.extension_installer')->installPluginFromZip($this->pluginZip('zq', '1.1.0'), true, $actor)->success);
        }
    }
}
