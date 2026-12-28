<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Filament\Admin\Resources\MediaResource\Pages\ListMedia;
use App\Filament\Admin\Resources\PostResource\Pages\ListPosts;
use App\Filament\Admin\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Feature\Media\Concerns\InteractsWithFrontendMedia;
use Tests\Support\SuperAdminFixture;
use Tests\TestCase;
use TheNguyen\CMS\ContentAuthority\ContentWriteContext;
use TheNguyen\CMS\Models\Media;

/**
 * Security: Filament built-in actions (modal EditAction / CreateAction / DeleteAction) must be
 * authorized by the resource's canX() contract, not by absent model policies. Each test forges the
 * Livewire calls an attacker can send even when the UI hides or links the action.
 */
final class FilamentActionAuthorizationTest extends TestCase
{
    use InteractsWithFrontendMedia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFrontendMedia(); // seeds Core roles/permissions; swaps public path
    }

    protected function tearDown(): void
    {
        $this->tearDownFrontendMedia();
        parent::tearDown();
    }

    private function superAdmin(): User
    {
        $user = User::query()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => bcrypt('owner-original-pass')]);
        SuperAdminFixture::grant($user);
        $this->flushPermissions();

        return $user->fresh();
    }

    /** Forge a modal action on a table row: mount, fill, submit. */
    private function forgeTableModal(string $component, string $action, string $recordKey, array $data): void
    {
        $lw = Livewire::test($component)->call('mountTableAction', $action, $recordKey);
        foreach ($data as $field => $value) {
            $lw->set('mountedActions.0.data.'.$field, $value);
        }
        $lw->call('callMountedAction');
    }

    public function test_administrator_cannot_take_over_super_admin_through_list_edit_modal(): void
    {
        $owner = $this->superAdmin();
        $before = $owner->only(['email', 'password', 'name']);
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);
        $this->assertTrue(cms_can('users.edit', $admin));

        $this->get('/admin/users/'.$owner->id.'/edit')->assertForbidden(); // page already denied
        Livewire::test(ListUsers::class)->assertTableActionHidden('edit', $owner);
        $this->forgeTableModal(ListUsers::class, 'edit', (string) $owner->id, [
            'email' => 'takeover@example.test',
            'password' => 'Takeover-Pass-2026',
            'password_confirmation' => 'Takeover-Pass-2026',
            'name' => 'Pwned',
        ]);

        $fresh = $owner->fresh();
        $this->assertSame($before['email'], $fresh->email);
        $this->assertSame($before['name'], $fresh->name);
        $this->assertSame($before['password'], $fresh->password);
        $this->assertTrue(Hash::check('owner-original-pass', $fresh->password));
    }

    public function test_view_only_role_cannot_create_users_through_list_create_modal(): void
    {
        $viewer = $this->userWithPermissions(['admin.access', 'users.view'], 'users-viewer');
        $this->actingAs($viewer);
        $count = User::query()->count();

        Livewire::test(ListUsers::class)->assertActionHidden('create');
        $lw = Livewire::test(ListUsers::class)->call('mountAction', 'create');
        foreach (['name' => 'Ghost', 'email' => 'ghost@example.test', 'password' => 'Ghost-Pass-2026', 'password_confirmation' => 'Ghost-Pass-2026'] as $f => $v) {
            $lw->set('mountedActions.0.data.'.$f, $v);
        }
        $lw->call('callMountedAction');

        $this->assertSame($count, User::query()->count());
        $this->assertNull(User::query()->where('email', 'ghost@example.test')->first());
    }

    public function test_administrator_cannot_delete_own_account_through_list_action(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);

        Livewire::test(ListUsers::class)->assertTableActionHidden('delete', $admin);
        Livewire::test(ListUsers::class)
            ->call('mountTableAction', 'delete', (string) $admin->id)
            ->call('callMountedAction');

        $this->assertNotNull(User::query()->find($admin->id));
    }

    public function test_administrator_keeps_editing_ordinary_users(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);
        $target = $this->userWithRole('author');

        $this->get('/admin/users/'.$target->id.'/edit')->assertOk();
        Livewire::test(ListUsers::class)->assertTableActionVisible('edit', $target);
    }

    public function test_author_cannot_modify_media_metadata_through_list_edit_modal(): void
    {
        $author = $this->userWithRole('author');
        $this->actingAs($author);
        $media = $this->mediaRow(null);

        $this->forgeTableModal(ListMedia::class, 'edit', (string) $media->id, ['alt' => 'AUTHOR-EDIT', 'title' => 'AUTHOR-EDIT']);

        $fresh = Media::query()->findOrFail($media->id);
        $this->assertSame($media->alt, $fresh->alt);
        $this->assertSame($media->title, $fresh->title);
    }

    public function test_author_cannot_bypass_content_authority_through_list_edit_modal_on_own_published_post(): void
    {
        $author = $this->userWithRole('author');
        $this->assertFalse(cms_can('posts.publish', $author));
        $post = app('cms.content')->create([
            'type' => 'post', 'title' => 'Own published', 'slug' => 'own-published-sec', 'body' => '<p>x</p>',
            'status' => 'published', 'published_at' => now()->subDay(), 'author_id' => $author->id,
        ], ContentWriteContext::system('install_seed', $author));
        $before = $post->fresh();
        $this->actingAs($author);

        // The row Edit action is a plain link: a forged modal submit has no form and no handler.
        $this->forgeTableModal(ListPosts::class, 'edit', (string) $post->id, ['seo_robots' => 'noindex,nofollow', 'featured_image' => null]);

        $fresh = $post->fresh();
        $this->assertSame($before->seo_robots, $fresh->seo_robots);
        $this->assertSame((int) $before->revision, (int) $fresh->revision);
    }

    public function test_administrator_cannot_save_ordinary_user_through_list_modal_bypassing_account_service(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);
        $target = $this->userWithRole('author');
        $email = $target->email;

        // Authorized users still only get a link; the edit page (and its service) remains the save path.
        Livewire::test(ListUsers::class)->assertTableActionVisible('edit', $target);
        $this->forgeTableModal(ListUsers::class, 'edit', (string) $target->id, ['email' => 'modal-bypass@example.test']);

        $this->assertSame($email, $target->fresh()->email);
    }

    public function test_create_header_actions_are_links_without_a_save_handler(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);
        $count = User::query()->count();

        Livewire::test(ListUsers::class)->assertActionVisible('create');
        $lw = Livewire::test(ListUsers::class)->call('mountAction', 'create');
        foreach (['name' => 'Modal', 'email' => 'modal-create@example.test', 'password' => 'Modal-Pass-2026', 'password_confirmation' => 'Modal-Pass-2026'] as $f => $v) {
            $lw->set('mountedActions.0.data.'.$f, $v);
        }
        $lw->call('callMountedAction');

        $this->assertSame($count, User::query()->count());
    }

    /** Review M1: the trait's terminating canView()/canDeleteAny() never recurse. */
    public function test_resource_abilities_terminate_for_every_trait_user(): void
    {
        $this->actingAs($this->userWithRole('editor'));
        $resources = [
            \App\Filament\Admin\Resources\CategoryResource::class, \App\Filament\Admin\Resources\TagResource::class,
            \App\Filament\Admin\Resources\LanguageResource::class, \App\Filament\Admin\Resources\MediaResource::class,
            \App\Filament\Admin\Resources\MenuResource::class, \App\Filament\Admin\Resources\PageResource::class,
            \App\Filament\Admin\Resources\PostResource::class, \App\Filament\Admin\Resources\RoleResource::class,
            \App\Filament\Admin\Resources\TaxonomyResource::class, \App\Filament\Admin\Resources\UserResource::class,
            \TheNguyen\CMS\Filament\Admin\Resources\ProfileFieldResource::class,
            \TheNguyen\CMS\Filament\Admin\Resources\ProfileFieldGroupResource::class,
        ];
        foreach ($resources as $resource) {
            $record = new ($resource::getModel());
            $this->assertIsBool($resource::canView($record), $resource);
            $this->assertIsBool($resource::canDeleteAny(), $resource);
            $this->assertIsBool($resource::getViewAuthorizationResponse($record)->allowed(), $resource);
            $this->assertIsBool($resource::getDeleteAnyAuthorizationResponse()->allowed(), $resource);
        }
    }

    /** Review L2: profile field list "create" is a link without a save handler. */
    public function test_profile_field_create_header_action_is_link_only(): void
    {
        $this->actingAs($this->superAdmin());
        $model = \TheNguyen\CMS\Filament\Admin\Resources\ProfileFieldResource::getModel();
        $count = $model::query()->count();

        $lw = Livewire::test(\TheNguyen\CMS\Filament\Admin\Resources\ProfileFieldResource\Pages\ListProfileFields::class)
            ->call('mountAction', 'create');
        $lw->set('mountedActions.0.data.key', 'modal_bypass_field')->set('mountedActions.0.data.label', 'Bypass');
        $lw->call('callMountedAction');

        $this->assertSame($count, $model::query()->count());
    }

    /** Relation manager audit: menu item actions need menus.manage even when the RM is mounted directly. */
    public function test_menu_item_relation_manager_denies_users_without_menus_manage(): void
    {
        $author = $this->userWithRole('author');
        $this->assertFalse(cms_can('menus.manage', $author));
        $this->actingAs($author);
        $menu = \TheNguyen\CMS\Models\Menu::query()->create(['slug' => 'rm-audit', 'location' => 'rm-audit', 'status' => 'published', 'is_system' => false, 'sort_order' => 0]);

        $this->assertFalse(\App\Filament\Admin\Resources\MenuResource\RelationManagers\MenuItemsRelationManager::canViewForRecord($menu, \App\Filament\Admin\Resources\MenuResource\Pages\EditMenu::class));

        try {
            Livewire::test(\App\Filament\Admin\Resources\MenuResource\RelationManagers\MenuItemsRelationManager::class, [
                'ownerRecord' => $menu, 'pageClass' => \App\Filament\Admin\Resources\MenuResource\Pages\EditMenu::class,
            ])->call('mountTableAction', 'create')
                ->set('mountedActions.0.data.title', 'Injected')->set('mountedActions.0.data.type', 'custom')->set('mountedActions.0.data.url', '/x')
                ->call('callMountedAction');
        } catch (\Throwable) {
            // Unauthorized relation managers may refuse to render at all; either way nothing may be written.
        }

        $this->assertSame(0, \TheNguyen\CMS\Models\MenuItem::query()->where('menu_id', $menu->id)->count());
    }
}
