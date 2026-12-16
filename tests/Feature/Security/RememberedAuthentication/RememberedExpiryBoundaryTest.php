<?php

declare(strict_types=1);

namespace Tests\Feature\Security\RememberedAuthentication;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\Support\RememberGrant;
use Tests\TestCase;
use TheNguyen\CMS\Security\RecentAuthentication;
use TheNguyen\CMS\Security\RememberedAuthentication;

/**
 * Exact expiry boundaries, decided by the server on real HTTP requests (the browser's cookie lifetime plays no
 * part: the cookies are sent at every instant). A grant is valid while now < deadline.
 */
final class RememberedExpiryBoundaryTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    private const TOKEN = 'remember-token-for-tests-0123456789';

    private User $admin;

    private int $iat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        $this->admin = $this->userWithRole('super-admin', ['password' => 'as-h1-long-password']);
        DB::table('users')->where('id', $this->admin->id)->update(['remember_token' => self::TOKEN]);
        $this->iat = Carbon::parse('2026-12-01 08:00:00')->getTimestamp();
        $this->travelTo(Carbon::createFromTimestamp($this->iat));
    }

    private function at(int $timestamp): void
    {
        $this->travelTo(Carbon::createFromTimestamp($timestamp));
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->defaultCookies = [];
    }

    /** A browser with no server session (idle limit passed, or restarted) and the two remember cookies. */
    private function adminPanel(?string $grant = null): \Illuminate\Testing\TestResponse
    {
        $this->withCookie($this->app['auth']->guard('web')->getRecallerName(), $this->admin->id.'|'.self::TOKEN.'|'.$this->admin->fresh()->getAuthPassword());

        if ($grant !== null) {
            $this->withCookie(RememberedAuthentication::COOKIE, $grant);
        }

        return $this->get('/admin');
    }

    private function grant(): string
    {
        return RememberGrant::value($this->admin, self::TOKEN, iat: $this->iat);
    }

    public function test_the_seven_day_deadline_is_exact(): void
    {
        $deadline = $this->iat + 7 * 86400;

        $this->at($deadline - 1);
        $this->adminPanel($this->grant())->assertOk();
        $this->assertAuthenticatedAs($this->admin);

        $this->at($deadline);
        $this->adminPanel($this->grant())->assertRedirect();
        $this->assertGuest();

        $this->at($deadline + 1);
        $this->adminPanel($this->grant())->assertRedirect();
        $this->assertGuest();
    }

    public function test_the_recovery_endpoint_follows_the_same_deadline(): void
    {
        $deadline = $this->iat + 7 * 86400;
        $status = function (): int {
            return $this->withCookie($this->app['auth']->guard('web')->getRecallerName(), $this->admin->id.'|'.self::TOKEN.'|'.$this->admin->fresh()->getAuthPassword())
                ->withCookie(RememberedAuthentication::COOKIE, $this->grant())
                ->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
                ->get(route('filament.admin.cms-session', ['for' => (string) $this->admin->id]))->getStatusCode();
        };

        $this->at($deadline - 1);
        $this->assertSame(200, $status());
        $this->at($deadline);
        $this->assertSame(401, $status());
    }

    public function test_a_restored_session_is_valid_until_one_second_before_the_deadline_and_ends_at_it(): void
    {
        $deadline = $this->iat + 7 * 86400;
        $this->at($this->iat + 3600);
        $guard = $this->app['auth']->guard('web');
        $store = $this->app['session']->driver();
        $store->setId(null);
        $store->flush();
        $request = Request::create('/admin', 'GET', [], [
            $guard->getRecallerName() => $this->admin->id.'|'.self::TOKEN.'|'.$this->admin->fresh()->getAuthPassword(),
            RememberedAuthentication::COOKIE => $this->grant(),
        ]);
        $request->setLaravelSession($store);
        $this->app->instance('request', $request);
        $guard->setRequest($request);
        $this->assertNotNull($guard->user(), 'restored an hour after sign-in');

        foreach ([[$deadline - 1, true], [$deadline, false]] as [$when, $valid]) {
            $this->travelTo(Carbon::createFromTimestamp($when));
            $this->app['auth']->forgetGuards();
            $guard = $this->app['auth']->guard('web');
            $guard->setRequest(tap(Request::create('/admin'), fn (Request $r) => $r->setLaravelSession($store)));
            $this->assertSame($valid, $guard->user() !== null, 'restored session at deadline '.($when - $deadline).'s');
        }
    }

    public function test_an_ordinary_session_ending_before_the_deadline_is_recovered_by_the_grant(): void
    {
        // A password session without remember: once the server session is gone, nothing restores it.
        $this->at($this->iat + 3 * 3600);
        $this->adminPanel()->assertRedirect();
        $this->assertGuest();

        // With the grant, the same situation (no server session) restores the account well before the deadline.
        $this->at($this->iat + 3 * 3600 + 1);
        $this->adminPanel($this->grant())->assertOk();
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_a_reduced_policy_moves_the_exact_boundary(): void
    {
        $this->app['session']->driver()->start();
        $this->actingAs($this->admin);
        RecentAuthentication::confirm($this->admin);
        $this->travelTo(Carbon::createFromTimestamp($this->iat + 60));
        RememberedAuthentication::saveAdminPolicy($this->admin, true, 1);
        $deadline = $this->iat + 86400;

        $this->at($deadline - 1);
        $this->adminPanel($this->grant())->assertOk();
        $this->at($deadline);
        $this->adminPanel($this->grant())->assertRedirect();
        $this->assertGuest();
    }

    public function test_a_legacy_remember_cookie_is_refused_at_any_age(): void
    {
        foreach ([$this->iat + 60, $this->iat + 86400] as $when) {
            $this->at($when);
            $this->adminPanel()->assertRedirect();
            $this->assertGuest();
        }
    }
}
