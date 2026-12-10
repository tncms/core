<?php

declare(strict_types=1);

namespace Tests\Feature\Filesystem;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Media\UploadsGuard;
use TheNguyen\CMS\Providers\CmsServiceProvider;
use TheNguyen\CMS\Support\CmsPath;

/**
 * Core ships and installs an execution-denial guard
 * for its public uploads tree, and Core media + the `uploads` disk share CmsPath::uploads().
 */
final class PublicUploadsGuardTest extends TestCase
{
    use RefreshDatabase;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-guard-'.getmypid().'-'.bin2hex(random_bytes(3));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    /** Point CmsPath::uploads() and the Core-registered uploads disk at a temporary root. */
    private function useCustomRoot(): string
    {
        config(['cms.paths.uploads' => $this->tmp]);
        config()->offsetUnset('filesystems.disks.uploads');
        Storage::forgetDisk('uploads');
        $provider = app()->getProvider(CmsServiceProvider::class);
        (fn () => $this->registerUploadsDisk())->call($provider);

        return $this->tmp;
    }

    private function guardSource(): string
    {
        return (string) file_get_contents(base_path('packages/thenguyen/cms-core/resources/uploads-guard/uploads.htaccess'));
    }

    // ---- shipped file ------------------------------------------------------------------------------

    public function test_the_repository_ships_the_guard_identical_to_the_core_source(): void
    {
        $shipped = base_path('public/uploads/.htaccess');

        $this->assertFileExists($shipped);
        $this->assertSame($this->guardSource(), (string) file_get_contents($shipped));

        exec('git -C '.escapeshellarg(base_path()).' ls-files --error-unmatch public/uploads/.htaccess 2>&1', $out, $code);
        $this->assertSame(0, $code, 'public/uploads/.htaccess is tracked (dotfile not ignored)');
        exec('git -C '.escapeshellarg(base_path()).' check-ignore -q public/uploads/2026/11/photo.jpg', $o2, $ignored);
        $this->assertSame(0, $ignored, 'user media stays ignored');
    }

    public function test_the_guard_denies_script_names_and_keeps_static_media(): void
    {
        preg_match('/^\s*RewriteRule (\\\\\.\(\?:php.*?\)\(\?:\\\\\.\|\$\)) - \[F,L,NC\]$/m', $this->guardSource(), $m);
        $this->assertNotEmpty($m, 'script rule present');
        $re = '#'.str_replace('#', '\\#', $m[1]).'#i';

        foreach (['x.php', 'x.PHP', 'x.Php5', 'x.php7', 'x.phtml', 'x.phar', 'x.pht', 'x.php.jpg', 'a/b/x.php.png', 'x.cgi', 'x.pl', 'x.py', 'x.shtml', 'x.asp', 'x.jsp', 'x.sh', 'x.htaccess'] as $evil) {
            $this->assertMatchesRegularExpression($re, $evil, $evil);
        }
        foreach (['x.jpg', 'x.png', 'x.webp', 'x.pdf', 'x.txt', 'x.css', 'x.js', 'x.svg', 'photo-php.jpg', 'phpinfo.png', 'x.json'] as $ok) {
            $this->assertDoesNotMatchRegularExpression($re, $ok, $ok);
        }

        $source = $this->guardSource();
        $this->assertMatchesRegularExpression('/<FilesMatch "\(\?i\)\\\\\.\(\?:php.*?\)\(\?:\\\\\.\|\$\)">\s*SetHandler None\s*ForceType text\/plain\s*<\/FilesMatch>/', $source, 'handler-level layer without mod_rewrite');
        $this->assertStringNotContainsString('php_flag', $source, 'no mod_php-only directive (500 elsewhere)');
        $this->assertDoesNotMatchRegularExpression('/^\s*(Options|Require|Order|Deny|Allow)\b/mi', $source, 'FileInfo override only');
        foreach (['mod_rewrite.c', 'mod_mime.c', 'mod_headers.c'] as $module) {
            $this->assertStringContainsString("<IfModule {$module}>", $source);
        }
    }

    // ---- installer service -------------------------------------------------------------------------

    public function test_ensure_installs_a_missing_guard_and_preserves_a_customised_one(): void
    {
        $root = $this->useCustomRoot();
        $guard = app(UploadsGuard::class);

        $this->assertSame(UploadsGuard::INSTALLED, $guard->ensure());
        $this->assertSame($this->guardSource(), file_get_contents($root.'/.htaccess'));
        $this->assertSame(UploadsGuard::PRESENT, $guard->ensure(), 'idempotent');

        file_put_contents($root.'/.htaccess', "# operator copy\n");
        $this->assertSame(UploadsGuard::CUSTOMISED, $guard->ensure());
        $this->assertSame("# operator copy\n", file_get_contents($root.'/.htaccess'), 'never overwritten without force');
        $this->assertSame(UploadsGuard::INSTALLED, $guard->ensure(force: true));
        $this->assertSame($this->guardSource(), file_get_contents($root.'/.htaccess'));
    }

    public function test_the_command_installs_and_reports(): void
    {
        $root = $this->useCustomRoot();

        $this->artisan('cms:uploads:guard')->assertSuccessful();
        $this->assertFileExists($root.'/.htaccess');

        file_put_contents($root.'/.htaccess', "# operator copy\n");
        $this->artisan('cms:uploads:guard')->expectsOutputToContain('customised')->assertSuccessful();
        $this->artisan('cms:uploads:guard', ['--force' => true])->assertSuccessful();
        $this->assertSame($this->guardSource(), file_get_contents($root.'/.htaccess'));
    }

    public function test_plugin_disk_writes_and_deletes_never_touch_the_guard(): void
    {
        $root = $this->useCustomRoot();
        app(UploadsGuard::class)->ensure();
        $before = file_get_contents($root.'/.htaccess');

        Storage::disk('uploads')->put('a-plugin/file.txt', 'x');
        Storage::disk('uploads')->deleteDirectory('a-plugin');
        Storage::disk('uploads')->put('a-plugin/again.txt', 'y');

        $this->assertSame($before, file_get_contents($root.'/.htaccess'));
    }

    public function test_core_installs_the_guard_when_it_creates_the_uploads_directory(): void
    {
        $root = $this->useCustomRoot();
        $this->assertDirectoryDoesNotExist($root);

        $provider = app()->getProvider(CmsServiceProvider::class);
        (fn () => $this->ensureDirectoriesExist())->call($provider);

        $this->assertFileExists($root.'/.htaccess');
    }

    public function test_installer_and_upgrade_finalisation_install_the_guard_without_touching_media(): void
    {
        $root = $this->useCustomRoot();
        File::ensureDirectoryExists($root.'/2026/11');
        $photo = random_bytes(512);
        file_put_contents($root.'/2026/11/photo.jpg', $photo);

        // Isolated installer: no real marker file, no .env write, no cache clearing.
        $installer = new class($this->tmp) extends \TheNguyen\CMS\Services\InstallerManager
        {
            public function __construct(private readonly string $tmp) {}

            public function markerPath(): string
            {
                return $this->tmp.DIRECTORY_SEPARATOR.'marker';
            }

            public function writeEnv(array $values): bool
            {
                return true;
            }

            public function clearCaches(): void {}
        };
        $installer->markInstalled();
        $this->assertFileExists($root.'/.htaccess', 'installer');

        File::delete($root.'/.htaccess');
        $this->app->instance('cms.installer', $installer);
        $upgrade = new \TheNguyen\CMS\Upgrade\UpgradeManager($this->tmp.DIRECTORY_SEPARATOR.'site');
        (fn () => $this->refreshCaches([]))->call($upgrade);
        $this->assertFileExists($root.'/.htaccess', 'upgrade finalisation');

        $this->assertSame($photo, file_get_contents($root.'/2026/11/photo.jpg'), 'media byte-identical');
    }

    public function test_the_real_apply_engine_never_touches_public_uploads_and_finalisation_adds_the_guard(): void
    {
        // A site with Core code and existing user media; a package that (like the build
        // output) also carries public/uploads/.htaccess outside its ownership record.
        $site = $this->tmp.DIRECTORY_SEPARATOR.'site';
        $staging = $this->tmp.DIRECTORY_SEPARATOR.'staging';
        File::ensureDirectoryExists($site.'/app');
        File::ensureDirectoryExists($site.'/public/uploads/2026/11');
        File::ensureDirectoryExists($staging.'/app');
        File::ensureDirectoryExists($staging.'/public/uploads');
        file_put_contents($site.'/app/Core.php', 'old');
        $photo = random_bytes(1024);
        file_put_contents($site.'/public/uploads/2026/11/photo.jpg', $photo);
        file_put_contents($staging.'/app/Core.php', 'new');
        file_put_contents($staging.'/public/uploads/.htaccess', 'from-package');

        $model = ['replace_dirs' => ['app'], 'replace_files' => [], 'preserve_prefixes' => ['.env', 'storage/', 'public/uploads/'], 'preserve_siblings' => []];
        $txn = new \TheNguyen\CMS\Upgrade\UpgradeTransaction($site, $this->tmp.DIRECTORY_SEPARATOR.'txn');
        $plan = $txn->plan($staging, $model, ['app/Core.php' => hash('sha256', 'old')], ['app/Core.php' => hash('sha256', 'new')]);

        $this->assertSame([], array_values(array_filter(array_column($plan['ops'], 'rel'), fn ($r) => str_starts_with($r, 'public/uploads'))), 'no planned op under public/uploads');
        $txn->execute($plan);
        $txn->finalize($plan, ['app']);

        $this->assertSame('new', file_get_contents($site.'/app/Core.php'), 'Core file applied');
        $this->assertSame($photo, file_get_contents($site.'/public/uploads/2026/11/photo.jpg'), 'media byte-identical');
        $this->assertFileDoesNotExist($site.'/public/uploads/.htaccess', 'the engine never writes the preserved tree');

        // Finalisation (UpgradeManager::refreshCaches) installs the Core guard there.
        config(['cms.paths.uploads' => $site.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR.'uploads']);
        $installer = new class extends \TheNguyen\CMS\Services\InstallerManager
        {
            public function __construct() {}

            public function clearCaches(): void {}
        };
        $this->app->instance('cms.installer', $installer);
        (fn () => $this->refreshCaches([]))->call(new \TheNguyen\CMS\Upgrade\UpgradeManager($site));

        $this->assertSame($this->guardSource(), file_get_contents($site.'/public/uploads/.htaccess'));
        $this->assertSame($photo, file_get_contents($site.'/public/uploads/2026/11/photo.jpg'));
    }

    // ---- authority convergence ---------------------------------------------------------------------

    public function test_media_and_the_uploads_disk_share_a_custom_root_with_unchanged_urls(): void
    {
        $this->seed(CmsLanguageSeeder::class);
        $root = $this->useCustomRoot();

        $media = app('cms.media')->upload(UploadedFile::fake()->image('Guard Photo.jpg', 4, 4));

        $this->assertStringStartsWith('uploads/', $media->path, 'stored path contract unchanged');
        $this->assertSame('/'.$media->path, $media->url, 'URL contract unchanged');
        $relative = substr($media->path, strlen('uploads/'));
        $this->assertFileExists($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative), 'written under CmsPath::uploads()');
        $this->assertFileDoesNotExist(public_path(str_replace('/', DIRECTORY_SEPARATOR, $media->path)), 'not under public_path');
        $this->assertTrue(Storage::disk('uploads')->exists($relative), 'same authority as the disk');
        $this->assertFileExists($root.'/.htaccess', 'the media write installs a missing guard');

        app('cms.media')->delete($media);
        $this->assertFileDoesNotExist($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative), 'purge uses the same root');
    }

    public function test_the_default_root_is_unchanged(): void
    {
        $this->assertSame(public_path('uploads'), CmsPath::uploads());
        $this->assertSame(public_path('uploads'), config('filesystems.disks.uploads.root'));
        $this->assertSame(public_path('uploads'.DIRECTORY_SEPARATOR.'2026'.DIRECTORY_SEPARATOR.'x.jpg'), CmsPath::uploadsFile('uploads/2026/x.jpg'));
    }

    // ---- post-upgrade lifecycle -----------------------------------------------------

    /** Run the provider's once-per-version boot step, as the first boot of a new Core version does. */
    private function bootGuardStep(): void
    {
        $provider = app()->getProvider(CmsServiceProvider::class);
        (fn () => $this->ensureUploadsGuardOncePerVersion())->call($provider);
    }

    public function test_first_boot_of_a_new_version_installs_a_missing_guard_once(): void
    {
        $root = $this->useCustomRoot();
        File::ensureDirectoryExists($root.'/2026/11');
        File::put($root.'/2026/11/existing.jpg', 'media-bytes');
        settings()->set(CmsServiceProvider::UPLOADS_GUARD_VERSION_KEY, 'previous-core-version', 'string');

        $this->bootGuardStep();

        $this->assertSame($this->guardSource(), (string) file_get_contents($root.'/.htaccess'), 'an upgraded tree gets the guard');
        $this->assertSame('media-bytes', (string) file_get_contents($root.'/2026/11/existing.jpg'), 'media untouched');
        $this->assertSame(\TheNguyen\CMS\Support\CmsInfo::VERSION, settings(CmsServiceProvider::UPLOADS_GUARD_VERSION_KEY));

        File::delete($root.'/.htaccess');
        $this->bootGuardStep();
        $this->assertFileDoesNotExist($root.'/.htaccess', 'same version: no further filesystem work');
    }

    public function test_first_boot_keeps_a_customised_guard(): void
    {
        $root = $this->useCustomRoot();
        File::ensureDirectoryExists($root);
        File::put($root.'/.htaccess', "# operator rules\n");

        $this->bootGuardStep();

        $this->assertSame("# operator rules\n", (string) file_get_contents($root.'/.htaccess'));
        $this->assertSame(\TheNguyen\CMS\Support\CmsInfo::VERSION, settings(CmsServiceProvider::UPLOADS_GUARD_VERSION_KEY));
    }
}
