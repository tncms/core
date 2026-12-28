<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Filament\Admin\Resources\MediaResource\Pages\EditMedia;
use App\Filament\Admin\Resources\MediaResource\Pages\ListMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Feature\Media\Concerns\InteractsWithFrontendMedia;
use Tests\TestCase;
use TheNguyen\CMS\Models\Media;

/**
 * Security: admin media actions must honour the media permission contract
 * (media.delete for deletes, media.edit for metadata changes) on every entry point:
 * row actions, bulk actions, custom bulk actions, edit-page header actions and direct
 * Livewire action calls. Denied calls must leave the database row and the file untouched.
 */
final class AdminMediaActionAuthorizationTest extends TestCase
{
    use InteractsWithFrontendMedia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFrontendMedia();
    }

    protected function tearDown(): void
    {
        $this->tearDownFrontendMedia();
        parent::tearDown();
    }

    /** A media row with a real file under the swapped uploads root. */
    private function mediaWithFile(?\App\Models\User $owner = null, array $overrides = []): Media
    {
        $media = $this->mediaRow($owner, array_merge(['caption' => 'Cap', 'description' => 'Desc'], $overrides));
        $file = $this->absolute($media);
        File::ensureDirectoryExists(dirname($file));
        File::put($file, 'victim-bytes-'.$media->id);

        return $media;
    }

    private function absolute(Media $media): string
    {
        return $this->mediaPublicPath.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, (string) $media->path);
    }

    /** Row, metadata and file are exactly as before. */
    private function assertUntouched(Media $media): void
    {
        $fresh = Media::withTrashed()->findOrFail($media->id);
        $this->assertNull($fresh->deleted_at, "media #{$media->id} must not be deleted");
        $this->assertSame($media->alt, $fresh->alt);
        $this->assertSame($media->title, $fresh->title);
        $this->assertSame($media->caption, $fresh->caption);
        $this->assertSame($media->description, $fresh->description);
        $this->assertFileExists($this->absolute($media));
        $this->assertSame('victim-bytes-'.$media->id, File::get($this->absolute($media)));
    }

    /** Row action denied: hidden in the UI AND a forged direct Livewire call has no effect. */
    private function attemptRowDelete(Media $media): void
    {
        Livewire::test(ListMedia::class)->assertTableActionHidden('delete', $media);
        Livewire::test(ListMedia::class)
            ->call('mountTableAction', 'delete', (string) $media->getKey())
            ->call('callMountedAction');
    }

    /** Bulk action denied: hidden in the UI AND a forged direct Livewire call has no effect. */
    private function attemptBulk(string $action, array $ids): void
    {
        Livewire::test(ListMedia::class)->assertTableBulkActionHidden($action);
        Livewire::test(ListMedia::class)
            ->call('mountTableBulkAction', $action, array_map('strval', $ids))
            ->call('callMountedAction');
    }

    private function author(): \App\Models\User
    {
        $user = $this->userWithRole('author');
        $this->actingAs($user);
        $this->assertTrue(cms_can('media.view', $user));
        $this->assertFalse(cms_can('media.delete', $user));
        $this->assertFalse(cms_can('media.edit', $user));

        return $user;
    }

    public function test_author_with_media_view_cannot_delete_through_row_action(): void
    {
        $this->author();
        $media = $this->mediaWithFile();

        $this->attemptRowDelete($media);

        $this->assertUntouched($media);
    }

    public function test_author_cannot_delete_through_direct_livewire_action_call(): void
    {
        $this->author();
        $media = $this->mediaWithFile();

        Livewire::test(ListMedia::class)
            ->call('mountTableAction', 'delete', (string) $media->id)
            ->call('callMountedAction');

        $this->assertUntouched($media);
    }

    public function test_author_cannot_bulk_delete(): void
    {
        $this->author();
        $a = $this->mediaWithFile();
        $b = $this->mediaWithFile();

        $this->attemptBulk('delete', [$a->id, $b->id]);

        $this->assertUntouched($a);
        $this->assertUntouched($b);
    }

    public function test_author_cannot_bulk_clear_or_generate_metadata(): void
    {
        $this->author();
        $a = $this->mediaWithFile();
        $b = $this->mediaWithFile(null, ['alt' => null]);

        $this->attemptBulk('clear_metadata', [$a->id]);
        $this->attemptBulk('generate_alt', [$b->id]);

        $this->assertUntouched($a);
        $this->assertUntouched($b);
    }

    public function test_author_cannot_open_edit_page_to_modify_metadata(): void
    {
        $this->author();
        $media = $this->mediaWithFile();

        $this->get('/admin/media/'.$media->id.'/edit')->assertForbidden();
        $this->assertUntouched($media);
    }

    public function test_mixed_ownership_bulk_delete_is_denied_per_record_without_library_permission(): void
    {
        $author = $this->author();
        $this->assertTrue(cms_can('media.delete_own', $author));
        $own = $this->mediaWithFile($author);
        $other = $this->mediaWithFile();

        $this->attemptBulk('delete', [$own->id, $other->id]);

        // Admin library deletes need media.delete; media.delete_own is the frontend own-media contract.
        $this->assertUntouched($own);
        $this->assertUntouched($other);
    }

    public function test_edit_only_role_cannot_delete_from_edit_page_header(): void
    {
        $user = $this->userWithPermissions(['admin.access', 'media.view', 'media.edit'], 'media-editor-only');
        $this->actingAs($user);
        $media = $this->mediaWithFile();

        Livewire::test(EditMedia::class, ['record' => $media->getRouteKey()])->assertActionHidden('delete');
        Livewire::test(EditMedia::class, ['record' => $media->getRouteKey()])
            ->call('mountAction', 'delete')
            ->call('callMountedAction');

        $this->assertUntouched($media);
    }

    public function test_edit_only_role_cannot_delete_from_list(): void
    {
        $user = $this->userWithPermissions(['admin.access', 'media.view', 'media.edit'], 'media-editor-only');
        $this->actingAs($user);
        $media = $this->mediaWithFile();

        $this->attemptRowDelete($media);
        $this->attemptBulk('delete', [$media->id]);

        $this->assertUntouched($media);
    }

    public function test_delete_only_role_cannot_modify_metadata(): void
    {
        $user = $this->userWithPermissions(['admin.access', 'media.view', 'media.delete'], 'media-delete-only');
        $this->actingAs($user);
        $media = $this->mediaWithFile();
        $blank = $this->mediaWithFile(null, ['alt' => null]);

        $this->attemptBulk('clear_metadata', [$media->id]);
        $this->attemptBulk('generate_alt', [$blank->id]);

        $this->assertUntouched($media);
        $this->assertUntouched($blank);
    }

    public function test_editor_keeps_all_intended_media_operations(): void
    {
        $editor = $this->userWithRole('editor');
        $this->actingAs($editor);
        $this->assertTrue(cms_can('media.delete', $editor));
        $this->assertTrue(cms_can('media.edit', $editor));

        $clear = $this->mediaWithFile();
        $blank = $this->mediaWithFile(null, ['alt' => null, 'original_filename' => 'sunny-beach.jpg']);
        $row = $this->mediaWithFile();
        $bulkA = $this->mediaWithFile();
        $bulkB = $this->mediaWithFile();
        $header = $this->mediaWithFile();

        Livewire::test(ListMedia::class)->callTableBulkAction('clear_metadata', [$clear->id])->assertHasNoTableBulkActionErrors();
        Livewire::test(ListMedia::class)->callTableBulkAction('generate_alt', [$blank->id])->assertHasNoTableBulkActionErrors();
        Livewire::test(ListMedia::class)->callTableAction('delete', $row);
        Livewire::test(ListMedia::class)->callTableBulkAction('delete', [$bulkA->id, $bulkB->id]);
        Livewire::test(EditMedia::class, ['record' => $header->getRouteKey()])->callAction('delete');

        $this->assertNull($clear->fresh()->alt);
        $this->assertNull($clear->fresh()->caption);
        $this->assertSame('Sunny beach', $blank->fresh()->alt);
        foreach ([$row, $bulkA, $bulkB, $header] as $gone) {
            $this->assertNotNull(Media::withTrashed()->find($gone->id)->deleted_at, "media #{$gone->id} should be deleted");
            $this->assertFileDoesNotExist($this->absolute($gone));
        }
    }
}
