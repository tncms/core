<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Models\Media;

/**
 * Core stores media as a public URL (`/uploads/Y/m/file`). The admin list
 * thumbnails handed that URL to Filament's ImageColumn, which reads any non-absolute value as a path on
 * the default disk; on `local` (private) it signed `/storage/{path}`, giving `/storage//uploads/...?signature`.
 */
final class AdminThumbnailUrlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        $admin = User::factory()->create(['admin_locale' => 'en']);
        \Tests\Support\SuperAdminFixture::grant($admin);
        $this->actingAs($admin);
    }

    /** @return array<string, array{0:string}> */
    public static function disks(): array
    {
        // `local` is the shipped FILESYSTEM_DISK (signed, private); `public` gave an unsigned /storage//uploads.
        return ['local default disk' => ['local'], 'public default disk' => ['public']];
    }

    /** @return list<string> */
    private function thumbnails(string $url, string $cell): array
    {
        $html = $this->get($url)->assertOk()->getContent();
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $srcs = [];
        foreach ((new DOMXPath($dom))->query("//td[contains(@class,'fi-ta-cell-{$cell}')]//img") as $img) {
            $srcs[] = $img->getAttribute('src');
        }

        return $srcs;
    }

    private function content(string $type, string $image): void
    {
        app('cms.content')->create([
            'type' => $type, 'status' => 'published', 'locale' => 'en', 'title' => 'Guinea pig names',
            'slug' => $type.'-'.substr(md5($image), 0, 8), 'content' => '<p>Body</p>', 'featured_image' => $image,
        ], \Tests\Support\ContentFixtures::context());
    }

    /** @return array<string, array{0:string, 1:string}> */
    public static function lists(): array
    {
        return ['posts' => ['post', '/admin/posts'], 'pages' => ['page', '/admin/pages']];
    }

    /** @return array<string, array{0:string, 1:string, 2:string, 3:string}> */
    public static function cases(): array
    {
        $out = [];
        foreach (self::lists() as $list => [$type, $url]) {
            foreach (self::disks() as $disk => [$name]) {
                $out["{$list}, {$disk}"] = [$type, $url, $name, '/uploads/2026/12/435-cute-funny-guinea-pig-names.webp'];
            }
        }

        return $out;
    }

    #[DataProvider('cases')]
    public function test_a_content_thumbnail_is_the_stored_public_url(string $type, string $url, string $disk, string $stored): void
    {
        config(['filament.default_filesystem_disk' => $disk]);
        $this->content($type, $stored);

        $this->assertSame([url($stored)], $this->thumbnails($url, 'featured-image'));
    }

    #[DataProvider('lists')]
    public function test_absolute_and_legitimate_storage_urls_are_kept_exactly(string $type, string $url): void
    {
        config(['filament.default_filesystem_disk' => 'local']);
        $this->content($type, 'https://cdn.example.test/media/a.jpg?v=3&w=40');
        $this->content($type, '/storage/legacy/b.png');

        $srcs = $this->thumbnails($url, 'featured-image');
        sort($srcs);
        $this->assertSame([url('/storage/legacy/b.png'), 'https://cdn.example.test/media/a.jpg?v=3&w=40'], $srcs);
    }

    /** Values that fail FILTER_VALIDATE_URL even when absolute must not fall back to the disk either. */
    #[DataProvider('lists')]
    public function test_unicode_spaced_and_protocol_relative_urls_are_not_re_resolved(string $type, string $url): void
    {
        config(['filament.default_filesystem_disk' => 'local']);
        $this->content($type, '/uploads/2026/12/ảnh đẹp.webp');
        $this->content($type, '//cdn.example.test/x.jpg');

        $srcs = $this->thumbnails($url, 'featured-image');
        sort($srcs);
        $this->assertSame(['//cdn.example.test/x.jpg', url('/uploads/2026/12/ảnh đẹp.webp')], $srcs);
        foreach ($srcs as $src) {
            $this->assertStringNotContainsString('/storage/', $src);
            $this->assertStringNotContainsString('signature=', $src);
        }
    }

    #[DataProvider('disks')]
    public function test_the_media_library_preview_is_the_stored_public_url(string $disk): void
    {
        config(['filament.default_filesystem_disk' => $disk]);
        Media::query()->create([
            'disk' => 'public', 'folder' => 'uploads/2026/12', 'size' => 1000, 'extension' => 'webp', 'mime_type' => 'image/webp',
            'filename' => 'x.webp', 'original_filename' => 'x.webp', 'path' => 'uploads/2026/12/x.webp', 'url' => '/uploads/2026/12/x.webp',
        ]);

        $this->assertSame([url('/uploads/2026/12/x.webp')], $this->thumbnails('/admin/media', 'preview'));
    }

    /** @return array<string, array{0:string}> values no Core producer stores */
    public static function unsafeValues(): array
    {
        return [
            'data image' => ['data:image/png;base64,iVBORw0KGgo='],
            'data svg' => ['data:image/svg+xml,<svg onload=alert(1)>'],
            'javascript' => ['javascript:alert(1)'],
            'javascript that passes FILTER_VALIDATE_URL' => ['javascript://x/%0Aalert(1)'],
            'uppercase with leading space' => [" 	JaVaScRiPt:alert(1)"],
            'vbscript' => ['vbscript:msgbox(1)'],
            'file' => ['file:///etc/passwd'],
            'blob' => ['blob:https://x.test/1'],
        ];
    }

    /**
     * Core stores media as an http(s), root-relative, protocol-relative or
     * relative URL; any other scheme is not supported. Such a value renders the placeholder, never a
     * malformed `{APP_URL}/data:...` link and never the raw scheme.
     */
    #[DataProvider('unsafeValues')]
    public function test_an_unsupported_scheme_renders_the_placeholder(string $stored): void
    {
        config(['filament.default_filesystem_disk' => 'local']);
        $this->content('post', $stored);

        $srcs = $this->thumbnails('/admin/posts', 'featured-image');
        $this->assertCount(1, $srcs);
        $this->assertStringStartsWith('data:image/svg+xml', $srcs[0], 'the Filament placeholder');
        $this->assertStringNotContainsString('base64,iVBOR', $srcs[0]);
        $this->assertStringNotContainsStringIgnoringCase('script', $srcs[0]);
        $this->assertStringNotContainsString(url('/'), $srcs[0], 'no prefixed malformed URL');
    }

    public function test_signed_and_relative_storage_urls_are_still_kept(): void
    {
        config(['filament.default_filesystem_disk' => 'local']);
        $this->content('post', 'https://cdn.example.test/a.jpg?expires=1&signature=abc');
        $this->content('post', 'uploads/2026/12/rel.webp');

        $srcs = $this->thumbnails('/admin/posts', 'featured-image');
        sort($srcs);
        $this->assertSame([url('uploads/2026/12/rel.webp'), 'https://cdn.example.test/a.jpg?expires=1&signature=abc'], $srcs);
    }

    public function test_a_content_without_image_still_shows_the_placeholder(): void
    {
        $this->content('post', '');

        $srcs = $this->thumbnails('/admin/posts', 'featured-image');
        $this->assertCount(1, $srcs);
        $this->assertStringStartsWith('data:image/svg+xml', $srcs[0]);
    }

    /**
     * The private disk stays private: no signed /storage link (fresh, tampered or expired) serves a
     * private file, and the old defective thumbnail link never served the public image either.
     */
    public function test_signed_private_disk_links_never_serve_files(): void
    {
        Storage::disk('local')->put('h1-private/p.txt', 'private');
        $valid = Storage::disk('local')->temporaryUrl('h1-private/p.txt', now()->addMinutes(5));

        foreach ([
            $valid,
            preg_replace('/signature=[0-9a-f]+/', 'signature='.str_repeat('0', 64), $valid),
            URL::temporarySignedRoute('storage.local', now()->subMinute(), ['path' => 'h1-private/p.txt']),
            URL::temporarySignedRoute('storage.local', now()->addMinutes(5), ['path' => '/uploads/2026/12/x.webp']),
        ] as $link) {
            $response = $this->get($link);
            $this->assertContains($response->status(), [403, 404], $link);
            $this->assertStringNotContainsString('private', (string) $response->headers->get('content-type'));
            $this->assertNotSame('private', $response->getContent());
        }

        Storage::disk('local')->deleteDirectory('h1-private');
    }
}
