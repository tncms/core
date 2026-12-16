<?php

declare(strict_types=1);

namespace Tests\Feature\Security\D;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\Rbac\RoleDefinitionService;
use TheNguyen\CMS\Security\SecurityRevision;

/**
 * An authority change makes
 * every other login of the target re-authenticate (remember-me included), a
 * rolled-back change publishes no revision, and worker unit-of-work boundaries
 * drop the per-process authorization memo.
 */
final class AuthorizationInvalidationTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    private function withRememberToken(User $user, string $token = 'remember-me-token-before'): User
    {
        DB::table('users')->where('id', $user->id)->update(['remember_token' => $token]);

        return $user->fresh();
    }

    /** A request carrying only a remember-me cookie: the earlier session has expired. */
    private function viaRememberCookie(User $user, string $token): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $user = $user->fresh();

        // The grant a remembered sign-in received (Core .43): minted once, then replayed like a stored cookie.
        $this->grants[$token] ??= \Tests\Support\RememberGrant::value($user, $token, 'frontend');

        return $this->withCookie(auth()->guard('web')->getRecallerName(), $user->id.'|'.$token.'|'.$user->getAuthPassword())
            ->withCookie(\TheNguyen\CMS\Security\RememberedAuthentication::COOKIE, $this->grants[$token])
            ->get('/account');
    }

    /** @var array<string, string> */
    private array $grants = [];

    public function test_a_revision_bump_cycles_the_remember_token(): void
    {
        $user = $this->withRememberToken($this->plainUser());

        DB::transaction(fn () => SecurityRevision::bump($user->id));

        $this->assertNotSame('remember-me-token-before', $user->fresh()->getRememberToken());
    }

    public function test_a_password_or_email_change_cycles_the_remember_token(): void
    {
        $user = $this->withRememberToken($this->plainUser());
        $user->update(['password' => 'a-new-long-password']);
        $this->assertNotSame('remember-me-token-before', $user->fresh()->getRememberToken());

        $other = $this->withRememberToken($this->plainUser());
        $other->update(['email' => 'renamed-'.$other->id.'@example.test']);
        $this->assertNotSame('remember-me-token-before', $other->fresh()->getRememberToken());
    }

    public function test_a_remember_me_cookie_cannot_restore_a_login_after_an_authority_change(): void
    {
        $user = $this->withRememberToken($this->plainUser());

        // Control: before the change, the cookie restores the login.
        $this->viaRememberCookie($user, 'remember-me-token-before')->assertOk();
        $this->assertAuthenticatedAs($user->fresh());

        // A Super Administrator changes the role the user holds.
        $role = $this->customRole('members', ['media.view_own']);
        $role->users()->attach($user->id);
        $sa = $this->userWithRole('super-admin');
        $this->reauth($sa);
        app(RoleDefinitionService::class)->update($role, [], ['media.view_own', 'media.upload_own'], false, $sa);

        $response = $this->viaRememberCookie($user, 'remember-me-token-before');

        $response->assertRedirect();
        $this->assertStringContainsString('login', (string) $response->headers->get('Location'));
        $this->assertGuest('web');
    }

    public function test_a_rolled_back_revision_bump_leaves_the_session_stamp_on_the_committed_revision(): void
    {
        $user = $this->plainUser();
        $session = app('session')->driver('array');
        $session->start();
        $request = \Illuminate\Http\Request::create('/probe', 'GET');
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);
        auth()->setUser($user);
        SecurityRevision::stamp($session, $user);

        try {
            DB::transaction(function () use ($user): void {
                SecurityRevision::bump($user->id);

                throw new \RuntimeException('audit failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, (int) $user->fresh()->security_revision);
        $this->assertSame(['id' => (string) $user->id, 'rev' => 0], $session->get(SecurityRevision::SESSION_KEY));
    }

    public function test_the_session_is_stamped_with_its_own_revision_not_a_later_concurrent_one(): void
    {
        $user = $this->plainUser();
        $session = app('session')->driver('array');
        $session->start();
        $request = \Illuminate\Http\Request::create('/probe', 'GET');
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);
        auth()->setUser($user);
        SecurityRevision::stamp($session, $user);

        DB::transaction(function () use ($user): void {
            SecurityRevision::bump($user->id); // own change: revision 1

            // A concurrent revocation by another actor lands before this request's
            // after-commit publication (simulated on the same row: revision 2).
            DB::table('users')->where('id', $user->id)->increment(SecurityRevision::COLUMN);
        });

        $this->assertSame(2, (int) $user->fresh()->security_revision);
        $this->assertSame(['id' => (string) $user->id, 'rev' => 1], $session->get(SecurityRevision::SESSION_KEY), 'never absorbs the revocation');
    }

    public function test_a_mariadb_snapshot_isolation_conflict_is_classified_as_retryable_contention(): void
    {
        $conflict = new \PDOException("SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'users'");
        $conflict->errorInfo = ['HY000', 1020, "Record has changed since last read in table 'users'"];

        $this->assertTrue(\TheNguyen\CMS\Security\SerializedTransaction::isContention($conflict));
        // The retry loop itself (top-level only) is covered by A0; the real
        // MariaDB 11.8 conflict is exercised by the D-scope concurrency probe (D4).
    }

    /** Control (passes before and after the change). */
    public function test_a_committed_bump_restamps_the_acting_session(): void
    {
        $user = $this->plainUser();
        $session = app('session')->driver('array');
        $session->start();
        $request = \Illuminate\Http\Request::create('/probe', 'GET');
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);
        auth()->setUser($user);
        SecurityRevision::stamp($session, $user);

        DB::transaction(fn () => SecurityRevision::bump($user->id));

        $this->assertSame(['id' => (string) $user->id, 'rev' => 1], $session->get(SecurityRevision::SESSION_KEY));
    }

    public function test_a_queue_job_boundary_drops_the_authorization_memo(): void
    {
        $sa = $this->userWithRole('super-admin');
        $pm = app('cms.permission');
        $pm->flushResolutionCache();
        $this->assertTrue($pm->isSuperAdmin($sa));

        // Revoked by another process; this long-lived worker still has the memo.
        DB::table('cms_role_user')->where('user_id', $sa->id)->delete();
        $this->assertTrue($pm->isSuperAdmin($sa));

        event(new JobProcessing('sync', new \Illuminate\Queue\Jobs\SyncJob($this->app, '{"job":"probe","data":[]}', 'sync', 'default')));

        $this->assertFalse($pm->isSuperAdmin($sa));
    }
}
