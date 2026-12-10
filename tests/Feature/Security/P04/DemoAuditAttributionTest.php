<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Console\Commands\AbstractDemoCommand;

/**
 * Blocked-setting audit rows of the demo commands name the
 * operator command (system actor `console:<command>`), never a guest; a web import names the
 * signed-in user. Exit code 3 for a partial import, the allowlist and protected-setting
 * refusals are unchanged.
 */
final class DemoAuditAttributionTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    public const THEME = 'sec-p04-demo-actor';

    public static ?int $jobExit = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        $dir = base_path('themes/'.self::THEME);
        File::ensureDirectoryExists($dir.'/demo/d');
        File::put($dir.'/theme.json', (string) json_encode(['name' => self::THEME, 'slug' => self::THEME, 'version' => '1.0.0', 'author' => 't']));
        File::put($dir.'/demo/d/manifest.json', (string) json_encode(['type' => 'theme', 'owner' => self::THEME, 'slug' => 'd', 'name' => 'D', 'version' => '1.0.0', 'files' => ['theme_options' => 'theme-settings.json']]));
        File::put($dir.'/demo/d/theme-settings.json', (string) json_encode(['options' => [], 'settings' => ['general.site_tagline' => 'P04', 'theme.active' => 'evil-theme']]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path('themes/'.self::THEME));
        File::deleteDirectory(public_path('themes/'.self::THEME));
        parent::tearDown();
    }

    /** @return list<array{kind: string, id: ?int, system: ?string}> */
    private function blockedRows(string $action): array
    {
        return DB::table('cms_security_events')->where('action', $action)->where('outcome', 'denied')->orderBy('id')->get()
            ->map(fn ($r): array => ['kind' => $r->actor_kind, 'id' => $r->actor_id === null ? null : (int) $r->actor_id, 'system' => json_decode((string) $r->after_state, true)['system'] ?? null])
            ->all();
    }

    public function test_command_import_and_reset_attribute_blocked_keys_to_the_command(): void
    {
        $this->artisan('tncms:demo:import', ['owner' => self::THEME, 'slug' => 'd'])->assertExitCode(AbstractDemoCommand::PARTIAL);
        $this->assertSame([['kind' => 'system', 'id' => null, 'system' => 'console:tncms:demo:import']], $this->blockedRows('demo.import.key_blocked'));
        $this->assertNotSame('evil-theme', settings('theme.active'));

        // A tampered snapshot entry for a protected key is refused on reset, attributed to the reset command.
        $provenance = settings()->get('demo.imports.'.self::THEME.'.d');
        $this->assertIsArray($provenance);
        $provenance['settings_snapshot']['theme.active'] = ['existed' => true, 'value' => 'evil-theme'];
        DB::table('cms_settings')->where('group', 'demo')->where('key', 'imports.'.self::THEME.'.d')->update(['value' => json_encode($provenance)]);
        settings()->clearCache();

        $this->artisan('tncms:demo:reset', ['owner' => self::THEME, 'slug' => 'd', '--force' => true]);
        $rows = $this->blockedRows('demo.reset.key_blocked');
        $this->assertNotSame([], $rows, 'the reset refused the protected key');
        $this->assertSame(['system'], array_values(array_unique(array_column($rows, 'kind'))));
        $this->assertSame(['console:tncms:demo:reset'], array_values(array_unique(array_column($rows, 'system'))));
        $this->assertSame(0, DB::table('cms_security_events')->where('actor_kind', 'guest')->where('action', 'like', 'demo.%')->count(), 'never a guest');
    }

    public function test_a_web_import_attributes_blocked_keys_to_the_signed_in_user(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->actingAs($owner);

        // The call ImportDemoPage::dispatchAction() makes (no explicit actor); the page itself also
        // requires the theme to be active, which this fixture theme cannot be.
        $importer = app('cms.demo_importer');
        $importer->import($importer->discover()['theme:'.self::THEME.':d']);

        $this->assertSame([['kind' => 'user', 'id' => (int) $owner->id, 'system' => null]], $this->blockedRows('demo.import.key_blocked'));
    }

    public function test_a_demo_command_run_from_a_queued_job_completes_without_operator_attribution(): void
    {
        config(['queue.default' => 'sync']);
        self::$jobExit = null;
        dispatch(static function (): void { // serialized: report through a static, not a reference
            DemoAuditAttributionTest::$jobExit = \Illuminate\Support\Facades\Artisan::call('tncms:demo:import', ['owner' => DemoAuditAttributionTest::THEME, 'slug' => 'd']);
        });

        $this->assertSame(AbstractDemoCommand::PARTIAL, self::$jobExit, 'review MEDIUM-1: no crash inside a job');
        $this->assertSame([], array_values(array_filter(array_column($this->blockedRows('demo.import.key_blocked'), 'system'))), 'a job is never attributed to the operator command');
    }

    /** A partial import is listed as partial, not as a plain "Imported". */
    public function test_a_partial_import_is_listed_as_partial(): void
    {
        $this->artisan('tncms:demo:import', ['owner' => self::THEME, 'slug' => 'd'])->assertExitCode(AbstractDemoCommand::PARTIAL);

        $entry = collect((new \App\Filament\Admin\Pages\ImportDemoPage)->packages())->firstWhere('id', 'theme:'.self::THEME.':d');
        $this->assertNotNull($entry);
        $this->assertTrue($entry['imported']);
        $this->assertTrue($entry['partial']);
        $this->assertSame(1, settings()->get('demo.imports.'.self::THEME.'.d')['blocked_settings'], 'a count, no key names');
    }
}
