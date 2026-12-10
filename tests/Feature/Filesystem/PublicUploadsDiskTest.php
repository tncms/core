<?php

declare(strict_types=1);

namespace Tests\Feature\Filesystem;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\PathTraversalDetected;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Support\CmsPath;

/**
 * Core registers a public `uploads` disk rooted
 * at the existing public uploads tree (CmsPath::uploads(), default public/uploads), with
 * URLs under <app.url>/uploads, so plugins can publish files without `storage:link`.
 *
 * Writes go to the real uploads root inside a unique sub-directory that is removed afterwards.
 */
final class PublicUploadsDiskTest extends TestCase
{
    use RefreshDatabase;

    private string $sub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sub = 'gl10-test-'.getmypid().'-'.bin2hex(random_bytes(3));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(CmsPath::uploads().DIRECTORY_SEPARATOR.$this->sub);
        parent::tearDown();
    }

    private function physical(string $relative): string
    {
        return CmsPath::uploads().DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    public function test_core_registers_a_public_uploads_disk_on_the_existing_uploads_root(): void
    {
        $disk = config('filesystems.disks.uploads');

        $this->assertIsArray($disk, 'Core provides the uploads disk without host config');
        $this->assertSame('local', $disk['driver']);
        $this->assertSame(CmsPath::uploads(), $disk['root']);
        $this->assertSame(public_path('uploads'), $disk['root'], 'default root = the media library tree');
        $this->assertSame(rtrim((string) config('app.url'), '/').'/uploads', $disk['url']);
        $this->assertSame('public', $disk['visibility']);
    }

    public function test_write_read_exists_and_delete_hit_the_canonical_root_without_a_symlink(): void
    {
        $this->assertFileDoesNotExist(public_path('storage'), 'no storage:link in this checkout');
        $path = $this->sub.'/example.txt';

        $this->assertTrue(Storage::disk('uploads')->put($path, 'hello'));

        $this->assertFileExists($this->physical($path));
        $this->assertSame('hello', file_get_contents($this->physical($path)));
        $this->assertSame('hello', Storage::disk('uploads')->get($path));
        $this->assertTrue(Storage::disk('uploads')->exists($path));
        $this->assertTrue(Storage::disk('uploads')->delete($path));
        $this->assertFileDoesNotExist($this->physical($path));
        $this->assertFalse(Storage::disk('uploads')->exists($path));
    }

    public function test_urls_are_public_forward_slash_urls_under_uploads(): void
    {
        $base = rtrim((string) config('app.url'), '/').'/uploads/';

        $this->assertSame($base.$this->sub.'/a/b/c.txt', Storage::disk('uploads')->url($this->sub.'/a/b/c.txt'));

        foreach ([$this->sub.'/with space.txt', $this->sub.'/tiếng-việt.txt', $this->sub.'\\win\\path.txt'] as $name) {
            $url = Storage::disk('uploads')->url($name);
            $this->assertStringStartsWith($base, $url);
            $this->assertStringNotContainsString(CmsPath::uploads(), $url, 'no filesystem path leaks');
        }

        // Laravel's local-disk url() concatenates without percent-encoding (same as the
        // `public` disk); this documents it rather than changing framework semantics.
        $this->assertSame($base.$this->sub.'/with space.txt', Storage::disk('uploads')->url($this->sub.'/with space.txt'));
    }

    public function test_unicode_and_nested_names_round_trip(): void
    {
        $path = $this->sub.'/nested/deeper/tiếng việt.txt';
        Storage::disk('uploads')->put($path, 'xin chào');

        $this->assertSame('xin chào', Storage::disk('uploads')->get($path));
        $this->assertFileExists($this->physical($path));
    }

    public function test_path_traversal_cannot_escape_the_uploads_root(): void
    {
        foreach (['../gl10-escape.txt', '../../gl10-escape.txt', $this->sub.'/../../gl10-escape.txt'] as $evil) {
            try {
                Storage::disk('uploads')->put($evil, 'x');
                $this->fail("traversal accepted: {$evil}");
            } catch (PathTraversalDetected) {
                // Flysystem's path normalizer refuses it before any write.
            }
        }

        $this->assertFileDoesNotExist(public_path('gl10-escape.txt'));
        $this->assertFileDoesNotExist(base_path('gl10-escape.txt'));
    }

    public function test_existing_media_library_files_are_reachable_unchanged_through_the_disk(): void
    {
        $this->seed(CmsLanguageSeeder::class);
        $media = app('cms.media')->upload(UploadedFile::fake()->image('gl10 photo.jpg', 4, 4));

        try {
            $this->assertStringStartsWith('uploads/', $media->path, 'media path unchanged');
            $this->assertSame('/'.$media->path, $media->url, 'media URL unchanged');
            $this->assertSame('public', $media->disk, 'stored disk name unchanged');

            $relative = substr($media->path, strlen('uploads/'));
            $this->assertTrue(Storage::disk('uploads')->exists($relative), 'same physical tree');
            $this->assertSame(url($media->url), Storage::disk('uploads')->url($relative), 'same public URL');
        } finally {
            File::delete(public_path(str_replace('/', DIRECTORY_SEPARATOR, $media->path)));
        }
    }

    public function test_the_laravel_public_disk_is_untouched(): void
    {
        $this->assertSame(storage_path('app/public'), config('filesystems.disks.public.root'));
        $this->assertSame(storage_path('app/public'), config('filesystems.links.'.public_path('storage')));
    }

    public function test_resolving_the_disk_and_urls_runs_no_query(): void
    {
        Storage::forgetDisk('uploads');
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        Storage::disk('uploads')->url($this->sub.'/x.txt');

        $this->assertSame(0, $queries);
    }

    public function test_a_plugin_can_publish_a_public_file_through_the_disk(): void
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-gl10-'.getmypid();
        File::deleteDirectory($root);
        $slug = $this->sub;
        $dir = $root.DIRECTORY_SEPARATOR.$slug;
        File::ensureDirectoryExists($dir.'/src');
        File::put($dir.'/plugin.json', (string) json_encode(['name' => 'GL10 consumer', 'slug' => $slug, 'version' => '1.0.0', 'author' => 'GL10 Tests']));
        $studly = \Illuminate\Support\Str::studly($slug);
        File::put($dir.'/src/Publisher.php', <<<PHP
<?php

namespace Plugins\\{$studly};

use Illuminate\\Support\\Facades\\Storage;

final class Publisher
{
    public static function publish(): string
    {
        Storage::disk('uploads')->put('{$slug}/badge.txt', 'plugin bytes');

        return Storage::disk('uploads')->url('{$slug}/badge.txt');
    }
}

PHP);
        config(['cms.paths.plugins' => $root]);
        app('cms.extension')->flushRegistry();

        try {
            $this->assertTrue(app('cms.extension')->activatePlugin($slug, \Tests\Support\TrustedLifecycle::actor()));
            app('cms.extension')->flushRegistry();
            app('cms.extension')->bootActivePlugins();

            $url = ('Plugins\\'.$studly.'\\Publisher')::publish();

            $this->assertSame(rtrim((string) config('app.url'), '/').'/uploads/'.$slug.'/badge.txt', $url);
            $this->assertSame('plugin bytes', file_get_contents($this->physical($slug.'/badge.txt')));
        } finally {
            File::deleteDirectory($root);
        }
    }
}
