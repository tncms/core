<?php

declare(strict_types=1);

namespace Tests\Feature\Security\A0;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsRolePermissionSeeder;
use TheNguyen\CMS\Models\Role;

/**
 * Installed runtime fails closed and security
 * revisions invalidate other sessions.
 */
final class FailClosedAndRevisionTest extends TestCase
{
    use RefreshDatabase;

    private function pm(): \TheNguyen\CMS\Services\PermissionManager
    {
        $pm = app('cms.permission');
        $pm->flushResolutionCache();

        return $pm;
    }

    public function test_unseeded_rbac_denies_instead_of_failing_open(): void
    {
        $user = User::factory()->create();

        $this->assertSame(0, DB::table('cms_roles')->count());
        $this->assertFalse($this->pm()->userCan($user, 'admin.access'));
        $this->assertFalse($this->pm()->isSuperAdmin($user));
        $this->assertFalse($this->pm()->rbacAvailable());
    }

    public function test_roles_without_the_super_admin_role_are_inconsistent_and_deny(): void
    {
        $this->seed(CmsRolePermissionSeeder::class);
        $user = User::factory()->create();
        Role::query()->where('slug', 'admin')->firstOrFail()->users()->attach($user->id);
        $this->assertTrue($this->pm()->userCan($user, 'admin.access'));

        DB::table('cms_roles')->where('slug', Role::SUPER_ADMIN)->delete();

        $this->assertFalse($this->pm()->userCan($user, 'admin.access'));
    }

    public function test_authorization_query_failure_denies(): void
    {
        $this->seed(CmsRolePermissionSeeder::class);
        $user = User::factory()->create();
        Role::query()->where('slug', Role::SUPER_ADMIN)->firstOrFail()->users()->attach($user->id);
        $this->assertTrue($this->pm()->isSuperAdmin($user));

        Schema::rename('cms_role_user', 'cms_role_user_hidden');

        try {
            $pm = $this->pm();
            $this->assertFalse($pm->isSuperAdmin($user));
            $this->assertFalse($pm->userCan($user, 'admin.access'));
            $this->assertFalse($pm->userCanStrict($user, 'trusted_scripts.manage'));
        } finally {
            Schema::rename('cms_role_user_hidden', 'cms_role_user');
        }
    }

    public function test_missing_rbac_tables_deny(): void
    {
        $user = User::factory()->create();
        Schema::drop('cms_role_permissions');
        Schema::drop('cms_role_user');
        Schema::drop('cms_roles');

        $this->assertFalse($this->pm()->userCan($user, 'admin.access'));
    }

    /**
     * Run EnforceSecurityRevision for $session with the guard's current user.
     */
    private function through(\Illuminate\Contracts\Session\Session $session, ?\Closure $inner = null): \Symfony\Component\HttpFoundation\Response
    {
        $request = \Illuminate\Http\Request::create('/probe', 'GET');
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => auth()->user());
        $this->app->instance('request', $request);

        return (new \TheNguyen\CMS\Http\Middleware\EnforceSecurityRevision)->handle($request, function () use ($inner) {
            if ($inner !== null) {
                $inner();
            }

            return response(auth()->check() ? 'in' : 'out');
        });
    }

    private function arraySession(): \Illuminate\Contracts\Session\Session
    {
        $session = app('session')->driver('array');
        $session->start();

        return $session;
    }

    public function test_password_change_elsewhere_invalidates_the_session(): void
    {
        $user = User::factory()->create();
        $session = $this->arraySession();

        auth()->setUser($user);
        $this->assertSame('in', $this->through($session)->getContent());
        $this->assertSame(['id' => (string) $user->id, 'rev' => 0], $session->get('tncms_security_revision'));

        // Changed outside this session (another device / an administrator).
        auth()->forgetUser();
        User::query()->findOrFail($user->id)->update(['password' => 'a-new-long-password']);
        $this->assertSame(1, (int) $user->fresh()->security_revision);

        // The original session's next request reloads the user from the database.
        auth()->setUser($user->fresh());
        $response = $this->through($session);

        $this->assertTrue($response->isRedirect());
        $this->assertGuest();
    }

    public function test_own_change_keeps_the_current_session(): void
    {
        $user = User::factory()->create();
        $session = $this->arraySession();

        auth()->setUser($user);
        $this->through($session);
        $this->through($session, fn () => auth()->user()->update(['email' => 'renamed@example.test']));
        $this->assertSame(1, (int) $user->fresh()->security_revision);

        auth()->setUser($user->fresh());
        $this->assertSame('in', $this->through($session)->getContent());
    }

    public function test_session_of_another_user_is_restamped_not_invalidated(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $session = $this->arraySession();
        $session->put('tncms_security_revision', ['id' => (string) $a->id, 'rev' => 5]);

        auth()->setUser($b);
        $this->assertSame('in', $this->through($session)->getContent());
        $this->assertSame(['id' => (string) $b->id, 'rev' => 0], $session->get('tncms_security_revision'));
    }
}
