<?php

declare(strict_types=1);

namespace Tests\Feature\Installer;

use Dotenv\Dotenv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Database\Seeders\CmsSettingsSeeder;
use TheNguyen\CMS\Services\InstallerManager;
use TheNguyen\CMS\Upgrade\UpgradeTransaction;

/**
 * A fresh installation is named "TN CMS" and starts in
 * English; an explicit Vietnamese choice, a custom site name and every existing
 * site's name and language configuration are preserved.
 */
final class InstallDefaultsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $paths = [];

    private string|false $origKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->origKey = getenv('APP_KEY');
    }

    protected function tearDown(): void
    {
        if ($this->origKey === false) {
            putenv('APP_KEY');
            unset($_ENV['APP_KEY'], $_SERVER['APP_KEY']);
        } else {
            putenv('APP_KEY='.$this->origKey);
            $_ENV['APP_KEY'] = $this->origKey;
            $_SERVER['APP_KEY'] = $this->origKey;
        }

        foreach ($this->paths as $p) {
            @unlink($p);
            @unlink($p.'.bak');
        }

        parent::tearDown();
    }

    #[Test]
    public function the_shipped_env_template_names_the_site_tn_cms_in_english(): void
    {
        $env = Dotenv::parse((string) file_get_contents(base_path('.env.example')));

        $this->assertSame('TN CMS', $env['APP_NAME']);
        $this->assertSame('en', $env['APP_LOCALE']);
        $this->assertSame('en', $env['APP_FALLBACK_LOCALE']);
    }

    #[Test]
    public function the_config_fallback_name_is_tn_cms(): void
    {
        $this->assertStringContainsString("env('APP_NAME', 'TN CMS')", (string) file_get_contents(config_path('app.php')));
    }

    #[Test]
    public function the_installer_offers_english_and_tn_cms_by_default(): void
    {
        $this->bindInstaller();
        config(['app.name' => 'TN CMS']);

        $html = $this->get('/install/database')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<option value="en"\s+selected/', (string) $html);
        $this->assertDoesNotMatchRegularExpression('/<option value="vi"\s+selected/', (string) $html);
        $this->assertStringContainsString('value="TN CMS"', (string) $html);
    }

    #[Test]
    public function an_explicit_vietnamese_choice_and_a_custom_name_are_kept_by_the_wizard(): void
    {
        // The wizard renders its step-2 choice back (the pinned installer session is
        // not reachable through withSession, so the step view is rendered directly).
        $html = view('install.database', ['errors' => new ViewErrorBag, 'step' => 3, 'defaults' => [
            'app_name' => 'Nhà sách Hà Nội', 'app_url' => 'https://example.test', 'app_timezone' => 'UTC',
            'default_language' => 'vi', 'admin_path' => 'admin', 'db_host' => '127.0.0.1', 'db_port' => '3306',
            'db_database' => '', 'db_username' => 'root',
        ]])->render();

        $this->assertMatchesRegularExpression('/<option value="vi"\s+selected/', (string) $html);
        $this->assertStringContainsString('value="Nhà sách Hà Nội"', (string) $html);
    }

    /** @return iterable<string, array{string}> */
    public static function siteNames(): iterable
    {
        yield 'default' => ['TN CMS'];
        yield 'plain' => ['MySite'];
        yield 'unicode' => ['Nhà sách Hà Nội'];
        yield 'quotes and hash' => ['Café "Q" #1'];
        yield 'dollar backreference' => ['Shop $1 and $0'];
        yield 'backslash' => ['A\\B Store'];
        yield 'bare backslash' => ['A\\B'];
        yield 'variable syntax stays literal' => ['${TN_PROBE}'];
        yield 'variable syntax with space' => ['My ${TN_PROBE} site'];
    }

    #[Test]
    #[DataProvider('siteNames')]
    public function the_committed_env_parses_back_to_the_exact_site_name(string $name): void
    {
        $path = sys_get_temp_dir().'/tncms-defaults-'.uniqid('', true).'.env';
        $this->paths[] = $path;

        $this->manager($path)->commitEnvironment($this->config($name, 'en'));

        // A variable defined ahead of APP_NAME (as a server environment would be) must not be interpolated.
        $env = Dotenv::parse("TN_PROBE=leaked\n".(string) file_get_contents($path));
        $this->assertSame($name, $env['APP_NAME']);
        $this->assertSame('en', $env['APP_LOCALE']);
        $this->assertSame($name, config('app.name'));
    }

    #[Test]
    public function a_fresh_english_install_sets_language_authoring_and_admin_defaults_to_english(): void
    {
        $this->seedLanguages();

        app(InstallerManager::class)->applyDefaultLanguage('en');

        $this->assertSame('en', app('cms.language')->defaultCode());
        $this->assertSame('en', settings('language.default'));
        $this->assertSame('en', settings('writing.default_language'));
        $this->assertSame('en', app('cms.locale_preference')->resolveAdminLocale(Request::create('/admin')));
        $this->assertTrue((bool) app('cms.language')->find('vi')?->is_active, 'Vietnamese stays available.');
    }

    #[Test]
    public function an_explicit_vietnamese_install_keeps_vietnamese(): void
    {
        $this->seedLanguages();

        app(InstallerManager::class)->applyDefaultLanguage('vi');

        $this->assertSame('vi', app('cms.language')->defaultCode());
        $this->assertSame('vi', settings('writing.default_language'));
        $this->assertSame('vi', app('cms.locale_preference')->resolveAdminLocale(Request::create('/admin')));
    }

    #[Test]
    public function reseeding_an_existing_site_never_changes_its_language_configuration(): void
    {
        $this->seedLanguages();
        app(InstallerManager::class)->applyDefaultLanguage('vi');
        settings()->set('writing.default_language', 'vi', 'string', ['is_public' => true]);

        $this->seedLanguages();

        $this->assertSame('vi', app('cms.language')->defaultCode());
        $this->assertSame('vi', settings('writing.default_language'));
        $this->assertSame(['en', 'vi'], app('cms.language')->active()->pluck('code')->sort()->values()->all());
    }

    #[Test]
    public function an_unknown_language_changes_nothing(): void
    {
        $this->seedLanguages();
        app(InstallerManager::class)->applyDefaultLanguage('en');

        app(InstallerManager::class)->applyDefaultLanguage('xx');

        $this->assertSame('en', app('cms.language')->defaultCode());
        $this->assertSame('en', settings('writing.default_language'));
    }

    #[Test]
    public function the_upgrade_engine_never_claims_the_site_env(): void
    {
        $floor = (new \ReflectionClassConstant(UpgradeTransaction::class, 'PRESERVE_FLOOR'))->getValue();

        $this->assertContains('.env', $floor, 'An upgrade must never replace the site .env (APP_NAME, locale).');
    }

    private function seedLanguages(): void
    {
        $this->seed(CmsLanguageSeeder::class);
        $this->seed(CmsSettingsSeeder::class);
    }

    private function bindInstaller(): void
    {
        $this->app->instance('cms.installer', new class extends InstallerManager
        {
            public function requirementsPassed(): bool
            {
                return true;
            }
        });
    }

    private function manager(string $envPath): InstallerManager
    {
        return new class($envPath) extends InstallerManager
        {
            public function __construct(private readonly string $envPathOverride) {}

            protected function envPath(): string
            {
                return $this->envPathOverride;
            }
        };
    }

    /** @return array{app_name: string, app_url: string, app_timezone: string, default_language: string, admin_path: string, db: array{host: string, port: string, database: string, username: string, password: string}} */
    private function config(string $name, string $language): array
    {
        return [
            'app_name' => $name,
            'app_url' => 'https://example.test',
            'app_timezone' => 'UTC',
            'default_language' => $language,
            'admin_path' => 'admin',
            'db' => ['host' => '127.0.0.1', 'port' => '3306', 'database' => 'site_db', 'username' => 'u', 'password' => 'p'],
        ];
    }
}
