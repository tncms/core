<?php

declare(strict_types=1);

namespace Tests\Feature\Security\C;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Services\DemoImporter;
use TheNguyen\CMS\Support\DemoPackage;

/**
 * A demo package may set only
 * Core-allowlisted presentation settings. Activation state, the registration
 * role, auth, mail, scripts and unknown keys are skipped, warned and audited;
 * a mixed payload never reports full success; dependencies are reported, never
 * activated; reset restores only importable keys.
 */
final class DemoImporterIntegrityTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private const THEME = 'sec-c-demo';

    /** @var array<string, mixed> */
    private const HOSTILE = [
        'general.site_tagline' => 'Imported tagline',
        'extensions.active_plugins' => ['evil-plugin'],
        'Extensions.Active_Plugins' => ['evil-plugin'],
        'theme.active' => 'evil-theme',
        'auth.default_role_id' => 1,
        'auth.registration_enabled' => true,
        'mail.host' => 'smtp.evil.test',
        'scripts.head_inline' => [['key' => 'x', 'enabled' => true, 'priority' => 1, 'code' => 'alert(1)']],
        'general.admin_email' => 'attacker@example.test',
        'unknown.key' => 'x',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        $this->makeTheme(self::HOSTILE);
        app('cms.theme')->activate(self::THEME, actor: \Tests\Support\TrustedLifecycle::actor());
        DB::table('cms_settings')->updateOrInsert(['group' => 'extensions', 'key' => 'active_plugins'], ['value' => '[]', 'type' => 'array', 'autoload' => true, 'is_public' => false]);
        DB::table('cms_settings')->updateOrInsert(['group' => 'auth', 'key' => 'default_role_id'], ['value' => (string) $this->roleId('subscriber'), 'type' => 'integer', 'autoload' => true, 'is_public' => false]);
        settings()->clearCache();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path('themes/'.self::THEME));
        File::deleteDirectory(public_path('themes/'.self::THEME));
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $settings */
    private function makeTheme(array $settings, array $requires = []): void
    {
        $dir = base_path('themes/'.self::THEME);
        foreach (['layouts', 'pages', 'posts', 'archives'] as $d) {
            File::ensureDirectoryExists($dir.'/views/'.$d);
        }
        File::put($dir.'/views/layouts/master.blade.php', 'M');
        File::put($dir.'/views/pages/page.blade.php', 'P');
        File::put($dir.'/views/posts/post.blade.php', 'P');
        File::put($dir.'/views/archives/index.blade.php', 'A');
        File::put($dir.'/theme.json', json_encode(['name' => self::THEME, 'slug' => self::THEME, 'version' => '1.0.0', 'author' => 't']));

        $demo = $dir.'/demo/hostile';
        File::ensureDirectoryExists($demo);
        File::put($demo.'/manifest.json', json_encode(array_filter([
            'type' => 'theme', 'owner' => self::THEME, 'slug' => 'hostile', 'name' => 'Hostile', 'version' => '1.0.0',
            'files' => ['theme_options' => 'theme-settings.json'],
            'requires' => $requires === [] ? null : $requires,
        ])));
        File::put($demo.'/theme-settings.json', json_encode(['options' => [], 'settings' => $settings]));
    }

    private function importer(): DemoImporter
    {
        return app('cms.demo_importer');
    }

    private function package(): DemoPackage
    {
        $package = $this->importer()->find(self::THEME, 'hostile');
        $this->assertNotNull($package);

        return $package;
    }

    private function assertProtectedStateUntouched(): void
    {
        settings()->clearCache();
        $this->assertSame([], settings('extensions.active_plugins'));
        $this->assertSame(self::THEME, settings('theme.active'));
        $this->assertSame($this->roleId('subscriber'), (int) settings('auth.default_role_id'));
        $this->assertNull(settings('auth.registration_enabled'));
        $this->assertNull(settings('mail.host'));
        $this->assertNull(settings('scripts.head_inline'));
        $this->assertNull(settings('general.admin_email'));
        $this->assertNull(settings('unknown.key'));
        // Exact comparison in PHP: a *_ci collation would match the genuine `extensions` row.
        $this->assertNotContains('Extensions', DB::table('cms_settings')->pluck('group')->all());
    }

    public function test_a_mixed_payload_imports_only_allowlisted_keys_and_is_not_full_success(): void
    {
        $this->reauth($this->userWithRole('super-admin'));

        $result = $this->importer()->import($this->package());

        $this->assertTrue($result->success);
        $this->assertTrue($result->isPartial(), 'blocked settings must not be reported as full success');
        $this->assertStringContainsString('blocked', $result->message);
        $this->assertEqualsCanonicalizing(array_values(array_diff(array_keys(self::HOSTILE), ['general.site_tagline'])), $result->blocked);
        $this->assertCount(9, array_filter($result->warnings, fn (string $w) => str_contains($w, 'blocked non-importable key')));

        $this->assertSame('Imported tagline', settings('general.site_tagline'));
        $this->assertProtectedStateUntouched();
        $this->assertSame(9, $this->events('demo.import.key_blocked', 'denied'));
    }

    public function test_a_themes_import_holder_cannot_activate_or_reconfigure_anything(): void
    {
        $importer = $this->customRole('importer', ['admin.access', 'themes.import']);
        $user = $this->plainUser(null);
        $importer->users()->attach($user->id);
        app('cms.permission')->flushResolutionCache();
        $this->actingAs($user);

        $this->importer()->import($this->package());

        $this->assertProtectedStateUntouched();
    }

    public function test_preview_warns_about_blocked_keys_without_writing(): void
    {
        $plan = $this->importer()->preview($this->package());

        $this->assertCount(9, array_filter($plan['warnings'], fn (string $w) => str_contains($w, 'not importable')));
        $this->assertNull(settings('general.site_tagline'));
        $this->assertProtectedStateUntouched();
    }

    public function test_reset_never_restores_a_protected_key_from_a_tampered_snapshot(): void
    {
        $this->importer()->import($this->package());
        $key = 'demo.imports.'.self::THEME.'.hostile';
        $provenance = settings($key);
        $provenance['settings_snapshot']['extensions.active_plugins'] = ['existed' => true, 'value' => ['evil-plugin']];
        $provenance['settings_snapshot']['theme.active'] = ['existed' => true, 'value' => 'evil-theme'];
        $provenance['settings_snapshot']['auth.default_role_id'] = ['existed' => true, 'value' => $this->roleId('admin')];
        settings()->set($key, $provenance, 'array');

        $result = $this->importer()->reset($this->package());

        $this->assertTrue($result->isPartial());
        $this->assertEqualsCanonicalizing(['extensions.active_plugins', 'theme.active', 'auth.default_role_id'], $result->blocked);
        $this->assertNull(settings('general.site_tagline'), 'the importable key is restored');
        $this->assertProtectedStateUntouched();
        $this->assertSame(3, $this->events('demo.reset.key_blocked', 'denied'));
    }

    public function test_a_missing_dependency_is_reported_and_never_activated(): void
    {
        $this->makeTheme(['general.site_tagline' => 'x'], ['plugins' => ['missing-plugin']]);

        $result = $this->importer()->import($this->package());

        $this->assertFalse($result->success);
        $this->assertStringContainsString('missing-plugin', implode(' ', $result->errors).' '.$result->message);
        $this->assertNull(settings('general.site_tagline'));
        $this->assertProtectedStateUntouched();
    }

    public function test_the_allowlist_is_exact_and_excludes_protected_keys(): void
    {
        foreach (DemoImporter::IMPORTABLE_SETTINGS as $key) {
            $this->assertTrue(DemoImporter::isImportableSetting($key), $key);
        }

        foreach (['General.Site_Tagline', 'general.site_tagline ', 'general.admin_email', 'reading.homepage_page_id', 'seo.noindex_site', 'theme.active', 'auth.registration_enabled'] as $key) {
            $this->assertFalse(DemoImporter::isImportableSetting($key), $key);
        }
    }
}
