<?php

declare(strict_types=1);

namespace Tests\Feature\Security\R1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\SecurityRevision;
use TheNguyen\CMS\Services\AccountManager;

/**
 * Revoking a user's other sessions
 * ends them on every guard and panel. Sessions are real session-store logins replayed
 * by cookie, as separate browsers would, never an in-memory actingAs().
 */
final class SessionRevocationTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    /** A separate browser: logs $user in on a fresh persisted session and returns its id. */
    private function browser(User $user): string
    {
        $store = $this->app['session']->driver();
        $store->setId(null);
        $store->start();
        $this->app['auth']->guard('web')->login($user);
        SecurityRevision::stamp($store, $user->fresh());
        $store->save();
        $this->app['auth']->forgetGuards();

        return $store->getId();
    }

    private function as(string $sessionId, string $method = 'GET', string $uri = '/admin', array $data = []): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->defaultCookies = []; // withCookie() persists on the test case: one browser per request
        $client = $this->withCookie(config('session.cookie'), $sessionId);
        $response = $method === 'POST' ? $client->post($uri, $data) : $client->get($uri);
        $this->app['auth']->forgetGuards();

        return $response;
    }

    /** A brand-new browser with no session yet (the shared test session store is reset). */
    private function newBrowser(): void
    {
        $this->app['auth']->forgetGuards();
        $store = $this->app['session']->driver();
        $store->setId(null); // a new id first: never destroy the previous browser's session
        $store->flush();
        $this->flushSession();
        $this->defaultCookies = [];
    }

    private function admin(): User
    {
        return $this->userWithRole('super-admin', ['password' => 'p03-r1-long-password']);
    }

    public function test_log_out_other_sessions_ends_another_admin_session_and_keeps_the_current_one(): void
    {
        $admin = $this->admin();
        $stolen = $this->browser($admin);
        $current = $this->browser($admin);
        $this->as($stolen)->assertOk();
        $this->as($current)->assertOk();
        $revision = $this->revisionOf($admin);
        $token = $admin->fresh()->getRememberToken();

        $this->as($current, 'POST', '/account/sessions/logout-others', ['current_password' => 'p03-r1-long-password'])->assertRedirect();

        $this->assertNotSame(200, $this->as($stolen)->getStatusCode(), 'the other admin session is ended');
        $this->as($current)->assertOk(); // the acting session is re-stamped and stays signed in
        $this->assertSame($revision + 1, $this->revisionOf($admin));
        $this->assertNotSame($token, $admin->fresh()->getRememberToken());
    }

    public function test_revocation_leaves_other_users_sessions_alone(): void
    {
        $admin = $this->admin();
        $bystander = $this->userWithRole('super-admin');
        $theirs = $this->browser($bystander);
        $this->browser($admin);
        $before = $this->revisionOf($bystander);

        app(AccountManager::class)->invalidateOtherSessions($admin->fresh());

        $this->as($theirs)->assertOk();
        $this->assertSame($before, $this->revisionOf($bystander));
    }

    public function test_a_rolled_back_revocation_publishes_nothing(): void
    {
        $admin = $this->admin();
        $other = $this->browser($admin);
        $revision = $this->revisionOf($admin);

        try {
            DB::transaction(function () use ($admin): void {
                app(AccountManager::class)->invalidateOtherSessions($admin->fresh());

                throw new \RuntimeException('roll back');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame($revision, $this->revisionOf($admin));
        $this->as($other)->assertOk();
    }

    public function test_a_remember_cookie_cannot_restore_a_revoked_login(): void
    {
        $admin = $this->admin();
        DB::table('users')->where('id', $admin->id)->update(['remember_token' => 'p03-r1-remember-before']);
        // The grant is the one a remembered sign-in gets; without it Core does not restore (Core .43 policy).
        $grant = \Tests\Support\RememberGrant::value($admin, 'p03-r1-remember-before');
        $recaller = fn () => $this->withCookie(auth()->guard('web')->getRecallerName(), $admin->id.'|p03-r1-remember-before|'.$admin->fresh()->getAuthPassword())
            ->withCookie(\TheNguyen\CMS\Security\RememberedAuthentication::COOKIE, $grant);

        $this->newBrowser();
        $recaller()->get('/admin')->assertOk(); // control
        $this->newBrowser();

        app(AccountManager::class)->invalidateOtherSessions($admin->fresh());

        $this->newBrowser();
        $this->assertNotSame(200, $recaller()->get('/admin')->getStatusCode());
        $this->assertGuest();
    }

    public function test_single_session_login_ends_the_earlier_admin_session(): void
    {
        config(['cms.auth.single_session_per_user' => true]);
        $admin = $this->admin();
        $earlier = $this->browser($admin);
        $this->as($earlier)->assertOk();

        $this->newBrowser();
        $this->post('/login', ['email' => $admin->email, 'password' => 'p03-r1-long-password'])->assertRedirect();
        $this->assertAuthenticatedAs($admin->fresh());
        $this->get('/admin')->assertOk(); // the new login is stamped with the raised revision
        $this->app['auth']->forgetGuards();

        $this->assertNotSame(200, $this->as($earlier)->getStatusCode());
    }

    public function test_a_device_change_login_ends_the_earlier_admin_session(): void
    {
        config(['cms.auth.rotate_session_on_device_change' => true, 'cms.auth.single_session_per_user' => false]);
        $admin = $this->admin();
        $admin->forceFill(['frontend_last_user_agent_hash' => hash('sha256', 'Earlier Device/1.0')])->save();
        $earlier = $this->browser($admin);

        $this->newBrowser();
        $this->withHeader('User-Agent', 'New Device/2.0')
            ->post('/login', ['email' => $admin->email, 'password' => 'p03-r1-long-password'])->assertRedirect();
        $this->app['auth']->forgetGuards();

        $this->assertNotSame(200, $this->as($earlier)->getStatusCode());
    }

    public function test_a_same_device_login_without_policy_does_not_revoke(): void
    {
        config(['cms.auth.rotate_session_on_device_change' => true, 'cms.auth.single_session_per_user' => false]);
        $admin = $this->admin();
        $admin->forceFill(['frontend_last_user_agent_hash' => hash('sha256', 'Same Device/1.0')])->save();
        $earlier = $this->browser($admin);
        $revision = $this->revisionOf($admin);

        $this->newBrowser();
        $this->withHeader('User-Agent', 'Same Device/1.0')
            ->post('/login', ['email' => $admin->email, 'password' => 'p03-r1-long-password'])->assertRedirect();
        $this->app['auth']->forgetGuards();

        $this->assertSame($revision, $this->revisionOf($admin));
        $this->as($earlier)->assertOk();
    }
}
