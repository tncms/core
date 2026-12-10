<?php

declare(strict_types=1);

namespace Tests\Feature\Security\A;

use App\Filament\Admin\Pages\ConfirmPasswordPage;
use App\Filament\Admin\Resources\UserResource\Pages\EditUser;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityService;
use TheNguyen\CMS\Security\RecentAuthentication;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Security\SecurityRevision;

/**
 * Recent authentication for Super Admin identity changes
 *
 */
final class RecentAuthenticationTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        app('cms.language')->create(['code' => 'en', 'name' => 'English', 'is_default' => true, 'is_active' => true, 'sort_order' => 1]);
        app('cms.language')->setCurrent('en');
        $this->seedRbac();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function grantRefusedWith(string $reason, User $actor, User $target): void
    {
        try {
            app(PrivilegedIdentityService::class)->grantSuperAdmin($target, $actor);
            $this->fail('grant accepted');
        } catch (SecurityInvariantViolation $e) {
            $this->assertSame($reason, $e->reasonCode());
        }

        $this->assertFalse($this->isSuper($target));
    }

    public function test_grant_without_recent_authentication_is_refused_and_audited(): void
    {
        $owner = $this->userWithRole('super-admin');
        $editor = $this->userWithRole('editor');
        $this->actingAs($owner);

        $this->grantRefusedWith('reauth_required', $owner, $editor);
        $this->assertSame(1, DB::table('cms_security_events')->where('outcome', 'denied')->where('reason_code', 'reauth_required')->count());
    }

    public function test_confirmation_expires_after_fifteen_minutes(): void
    {
        $owner = $this->userWithRole('super-admin');
        $editor = $this->userWithRole('editor');
        $this->reauth($owner);

        $this->travel(RecentAuthentication::WINDOW_SECONDS + 1)->seconds();

        $this->grantRefusedWith('reauth_required', $owner, $editor);
    }

    public function test_password_change_invalidates_the_confirmation(): void
    {
        $owner = $this->userWithRole('super-admin');
        $editor = $this->userWithRole('editor');
        $this->reauth($owner);

        SecurityRevision::bump((int) $owner->id);

        $this->grantRefusedWith('reauth_required', $owner, $editor);
    }

    public function test_confirmation_is_bound_to_the_session_id(): void
    {
        $owner = $this->userWithRole('super-admin');
        $editor = $this->userWithRole('editor');
        $this->reauth($owner);

        $this->app['session.store']->setId(str_repeat('a', 40));

        $this->grantRefusedWith('reauth_required', $owner, $editor);
    }

    public function test_confirmation_of_another_user_does_not_count(): void
    {
        $owner = $this->userWithRole('super-admin');
        $other = $this->userWithRole('super-admin');
        $editor = $this->userWithRole('editor');
        $this->reauth($other);
        $this->actingAs($owner);

        $this->grantRefusedWith('reauth_required', $owner, $editor);
    }

    public function test_request_input_cannot_supply_the_proof(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->actingAs($owner);
        request()->merge([RecentAuthentication::SESSION_KEY => ['user_id' => (string) $owner->id, 'at' => time()], 'password_confirmed_at' => time()]);

        $this->assertFalse(RecentAuthentication::isValidFor($owner));
    }

    public function test_confirm_page_accepts_the_right_password_only_and_rate_limits(): void
    {
        $owner = $this->userWithRole('super-admin', ['password' => 'long-password-1']);
        $this->actingAs($owner);
        RateLimiter::clear('tncms-reauth:'.$owner->id);

        Livewire::test(ConfirmPasswordPage::class)
            ->set('data.password', 'wrong-password')
            ->call('confirm')
            ->assertHasErrors(['data.password']);
        $this->assertSame(1, DB::table('cms_security_events')->where('action', 'identity.reauth')->where('outcome', 'denied')->count());

        Livewire::test(ConfirmPasswordPage::class)
            ->set('data.password', 'long-password-1')
            ->call('confirm')
            ->assertHasNoErrors();
        $this->assertTrue(RecentAuthentication::isValidFor($owner->fresh()));

        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit('tncms-reauth:'.$owner->id, 60);
        }

        Livewire::test(ConfirmPasswordPage::class)
            ->set('data.password', 'long-password-1')
            ->call('confirm')
            ->assertHasErrors(['data.password']);
    }

    public function test_return_target_is_limited_to_admin_paths(): void
    {
        $admin = url('/admin');

        $this->assertSame($admin, ConfirmPasswordPage::safeIntended('https://attacker.example/admin/users'));
        $this->assertSame($admin, ConfirmPasswordPage::safeIntended('/administrator'));
        $this->assertSame($admin, ConfirmPasswordPage::safeIntended('//attacker.example/admin'));
        $this->assertSame($admin, ConfirmPasswordPage::safeIntended('/account'));
        $this->assertSame($admin, ConfirmPasswordPage::safeIntended(null));
        $this->assertSame(url('/admin/users/5/edit'), ConfirmPasswordPage::safeIntended(url('/admin/users/5/edit')));
    }

    public function test_deleting_a_super_admin_without_recent_authentication_is_a_notification_not_an_error(): void
    {
        $owner = $this->userWithRole('super-admin');
        $target = $this->userWithRole('super-admin');
        $this->actingAs($owner);

        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->callAction('delete')
            ->assertNotified();

        $this->assertNotNull(User::query()->find($target->id));
        $this->assertTrue($this->isSuper($target));

        $this->reauth($owner);

        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->callAction('delete');

        $this->assertNull(User::query()->find($target->id));
    }

    public function test_granting_super_admin_on_edit_saves_nothing_without_recent_authentication(): void
    {
        $owner = $this->userWithRole('super-admin');
        $editor = $this->userWithRole('editor', ['name' => 'Before']);
        $this->actingAs($owner);

        Livewire::test(EditUser::class, ['record' => $editor->getRouteKey()])
            ->set('data.name', 'After')
            ->set('data.roles', [$this->roleId('super-admin')])
            ->call('save');

        $this->assertSame('Before', $editor->fresh()->name);
        $this->assertFalse($this->isSuper($editor));
    }

    public function test_editing_a_super_admin_account_requires_recent_authentication(): void
    {
        $owner = $this->userWithRole('super-admin');
        $target = $this->userWithRole('super-admin', ['name' => 'Before']);
        $this->actingAs($owner);

        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->set('data.name', 'After')
            ->call('save');

        $this->assertSame('Before', $target->fresh()->name);

        $this->reauth($owner);

        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->set('data.name', 'After')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('After', $target->fresh()->name);
    }
}
