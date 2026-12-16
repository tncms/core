<?php

declare(strict_types=1);

namespace Tests\Feature\Security\RememberedAuthentication;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\Support\RememberGrant;
use Tests\TestCase;
use TheNguyen\CMS\Security\RecentAuthentication;
use TheNguyen\CMS\Security\RememberedAuthentication;
use TheNguyen\CMS\Security\RememberPolicyGuard;
use TheNguyen\CMS\Security\SecurityRevision;
use TheNguyen\CMS\Security\SecurityInvariantViolation;

/**
 * Core .43 remembered-authentication policy: the remember cookie restores a login only with a matching,
 * unexpired grant; the policy (enabled, duration) is enforced by the server, reductions apply to existing
 * grants, increases never extend them, a restored session ends at the grant's deadline.
 */
final class RememberedAuthenticationTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    private const TOKEN = 'remember-token-for-tests-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    private function admin(): User
    {
        return $this->userWithRole('super-admin', ['password' => 'as-r1-long-password']);
    }

    /** Restore through the guard as a new browser would: no session, the recaller (+ grant) cookies only. */
    private function restore(User $user, ?string $grant, string $token = self::TOKEN, ?string $stored = null): ?User
    {
        DB::table('users')->where('id', $user->id)->update(['remember_token' => $stored ?? $token]);
        $this->app['auth']->forgetGuards();
        $guard = $this->app['auth']->guard('web');
        $store = $this->app['session']->driver();
        $store->setId(null);
        $store->flush();
        $cookies = [$guard->getRecallerName() => $user->id.'|'.$token.'|'.$user->fresh()->getAuthPassword()];

        if ($grant !== null) {
            $cookies[RememberedAuthentication::COOKIE] = $grant;
        }

        $request = Request::create('/admin', 'GET', [], $cookies);
        $request->setLaravelSession($store);
        $this->app->instance('request', $request); // Core's Login listener stamps the current request's session
        $guard->setRequest($request);

        return $guard->user();
    }

    /** @return array<string, Cookie> */
    private function queued(): array
    {
        $out = [];
        foreach ($this->app['cookie']->getQueuedCookies() as $cookie) {
            $out[$cookie->getName()] = $cookie;
        }

        return $out;
    }

    private function signIn(User $user, bool $remember, bool $admin = true): void
    {
        $this->app['auth']->forgetGuards();
        $guard = $this->app['auth']->guard('web');
        $guard->setRequest(Request::create('/admin/login', 'POST'));
        $login = static fn () => $guard->login($user, $remember);
        $admin ? RememberedAuthentication::asAdminSignIn($login) : $login();
    }

    private function confirmPassword(User $user): void
    {
        $this->app['session']->driver()->start();
        $this->actingAs($user);
        RecentAuthentication::confirm($user);
    }

    // ---- the guard and the cookie ------------------------------------------------------------

    public function test_the_session_guard_is_the_policy_guard_and_keeps_laravels_cookie_name(): void
    {
        $guard = $this->app['auth']->guard('web');
        $this->assertInstanceOf(RememberPolicyGuard::class, $guard);
        $this->assertSame('remember_web_'.sha1(\Illuminate\Auth\SessionGuard::class), $guard->getRecallerName());
    }

    public function test_a_remembered_admin_sign_in_gets_a_bound_seven_day_grant(): void
    {
        $admin = $this->admin();
        $this->signIn($admin, true);

        $cookies = $this->queued();
        $guard = $this->app['auth']->guard('web');
        $this->assertArrayHasKey(RememberedAuthentication::COOKIE, $cookies);
        $grant = json_decode((string) $cookies[RememberedAuthentication::COOKIE]->getValue(), true);
        $this->assertSame((string) $admin->id, $grant['u']);
        $this->assertSame('web', $grant['g']);
        $this->assertSame('admin', $grant['s']);
        $this->assertSame(hash('sha256', (string) $admin->fresh()->getRememberToken()), $grant['f']);
        $this->assertSame((int) DB::table('users')->where('id', $admin->id)->value('security_revision'), $grant['r']);
        $this->assertSame(7 * 86400, $grant['exp'] - $grant['iat'], 'default seven days');
        $this->assertTrue($cookies[RememberedAuthentication::COOKIE]->isHttpOnly());
        // The browser drops both cookies at the same moment (no 400-day remember cookie any more).
        $recaller = $cookies[$guard->getRecallerName()];
        $this->assertEqualsWithDelta($grant['exp'], $recaller->getExpiresTime(), 5);
        $this->assertEqualsWithDelta($grant['exp'], $cookies[RememberedAuthentication::COOKIE]->getExpiresTime(), 5);
    }

    public function test_a_sign_in_without_remember_gets_no_grant(): void
    {
        $this->signIn($this->admin(), false);
        $this->assertArrayNotHasKey(RememberedAuthentication::COOKIE, $this->queued());
    }

    public function test_remember_is_not_issued_while_the_policy_is_off(): void
    {
        config(['cms.auth.admin_remember_enabled' => false]);
        $admin = $this->admin();
        $this->signIn($admin, true);

        $cookies = $this->queued();
        $guard = $this->app['auth']->guard('web');
        $this->assertTrue($guard->check(), 'the password sign-in itself succeeds');
        $this->assertTrue($cookies[RememberedAuthentication::COOKIE]->isCleared());
        $this->assertTrue($cookies[$guard->getRecallerName()]->isCleared(), 'no remember cookie');
    }

    // ---- restore ---------------------------------------------------------------------------------

    public function test_a_valid_grant_restores_without_recent_authentication(): void
    {
        $admin = $this->admin();
        $user = $this->restore($admin, RememberGrant::value($admin, self::TOKEN));

        $this->assertNotNull($user);
        $this->assertTrue($this->app['auth']->guard('web')->viaRemember());
        $session = $this->app['session']->driver();
        $this->assertTrue(RememberedAuthentication::isSessionGrant($session->get(RememberedAuthentication::SESSION_KEY)));
        $this->assertSame(['id' => (string) $admin->id, 'rev' => SecurityRevision::of($admin->fresh())], $session->get(SecurityRevision::SESSION_KEY), 'stamped at the current revision');
        $this->assertFalse(RecentAuthentication::isValidFor($user), 'a restore is never a password confirmation');
    }

    /** @return iterable<string, array{0: \Closure(User): ?string}> */
    public static function refusedGrants(): iterable
    {
        yield 'no grant (a cookie from before the upgrade)' => [static fn (User $u): ?string => null];
        yield 'another account' => [static fn (User $u): ?string => RememberGrant::value($u, self::TOKEN, override: ['u' => (string) ($u->id + 1000)])];
        yield 'another guard' => [static fn (User $u): ?string => RememberGrant::value($u, self::TOKEN, override: ['g' => 'api'])];
        yield 'an older remember token' => [static fn (User $u): ?string => RememberGrant::value($u, 'an-older-token-generation')];
        yield 'an older security revision' => [static fn (User $u): ?string => RememberGrant::value($u, self::TOKEN, override: ['r' => -1])];
        yield 'expired' => [static fn (User $u): ?string => RememberGrant::value($u, self::TOKEN, iat: now()->subDays(8)->getTimestamp())];
        yield 'issued in the future' => [static fn (User $u): ?string => RememberGrant::value($u, self::TOKEN, iat: now()->addHour()->getTimestamp())];
        yield 'lifetime longer than the policy at issue is still capped' => [static fn (User $u): ?string => RememberGrant::value($u, self::TOKEN, iat: now()->subDays(10)->getTimestamp(), minutes: 30 * 1440)];
        yield 'unknown surface' => [static fn (User $u): ?string => RememberGrant::value($u, self::TOKEN, override: ['s' => 'api'])];
        yield 'unknown version' => [static fn (User $u): ?string => RememberGrant::value($u, self::TOKEN, override: ['v' => 2])];
        yield 'not JSON' => [static fn (User $u): ?string => 'not-a-grant'];
        yield 'string timestamps' => [static fn (User $u): ?string => RememberGrant::value($u, self::TOKEN, override: ['iat' => (string) now()->getTimestamp()])];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedGrants')]
    public function test_a_grant_that_does_not_match_never_restores(\Closure $grant): void
    {
        $admin = $this->admin();

        $this->assertNull($this->restore($admin, $grant($admin)));

        $guard = $this->app['auth']->guard('web');
        $this->assertFalse($guard->viaRemember());
        $cookies = $this->queued();
        $this->assertTrue($cookies[$guard->getRecallerName()]->isCleared(), 'the refused remember cookie is deleted');
        $this->assertTrue($cookies[RememberedAuthentication::COOKIE]->isCleared());
        $this->assertSame(self::TOKEN, DB::table('users')->where('id', $admin->id)->value('remember_token'), 'nothing is cycled');
    }

    public function test_a_remember_cookie_whose_token_was_cycled_elsewhere_is_deleted(): void
    {
        $admin = $this->admin();

        // A logout on another device cycled the shared token; this browser still holds the old cookie and grant.
        $this->assertNull($this->restore($admin, RememberGrant::value($admin, self::TOKEN), self::TOKEN, 'cycled-by-a-logout-elsewhere'));

        $cookies = $this->queued();
        $this->assertTrue($cookies[$this->app['auth']->guard('web')->getRecallerName()]->isCleared());
        $this->assertTrue($cookies[RememberedAuthentication::COOKIE]->isCleared());
    }

    public function test_a_password_sign_in_without_remember_deletes_another_accounts_remember_cookies(): void
    {
        $first = $this->admin();
        $second = $this->userWithRole('editor');
        $this->app['auth']->forgetGuards();
        $guard = $this->app['auth']->guard('web');
        // This browser still holds the first account's valid remember pair.
        $guard->setRequest(Request::create('/admin/login', 'POST', [], [
            $guard->getRecallerName() => $first->id.'|'.self::TOKEN.'|'.$first->getAuthPassword(),
            RememberedAuthentication::COOKIE => RememberGrant::value($first, self::TOKEN),
        ]));

        $guard->login($second, false);

        $cookies = $this->queued();
        $this->assertTrue($cookies[$guard->getRecallerName()]->isCleared(), 'it could otherwise restore the first account later');
        $this->assertTrue($cookies[RememberedAuthentication::COOKIE]->isCleared());
    }

    /** @return iterable<string, array{0: string}> */
    public function test_a_sign_in_without_remember_clears_only_this_browser_and_keeps_other_devices(): void
    {
        $admin = $this->admin();
        $deviceB = RememberGrant::value($admin, self::TOKEN);
        DB::table('users')->where('id', $admin->id)->update(['remember_token' => self::TOKEN]);

        // Device A still carries its own (obsolete) remember pair and signs in with a password, without remember.
        $this->app['auth']->forgetGuards();
        $guard = $this->app['auth']->guard('web');
        $guard->setRequest(Request::create('/admin/login', 'POST', [], [
            $guard->getRecallerName() => $admin->id.'|'.self::TOKEN.'|'.$admin->fresh()->getAuthPassword(),
            RememberedAuthentication::COOKIE => RememberGrant::value($admin, self::TOKEN),
        ]));
        RememberedAuthentication::asAdminSignIn(static fn () => $guard->login($admin, false));

        $this->assertTrue($this->queued()[RememberedAuthentication::COOKIE]->isCleared(), 'device A: grant deleted');
        $this->assertTrue($this->queued()[$guard->getRecallerName()]->isCleared(), 'device A: remember cookie deleted');
        $this->assertSame(self::TOKEN, DB::table('users')->where('id', $admin->id)->value('remember_token'), 'the token is not cycled');
        $this->app['cookie']->flushQueuedCookies();
        $this->assertNotNull($this->restore($admin, $deviceB), 'device B keeps its remembered sign-in');
    }

    public static function policyKeys(): iterable
    {
        foreach (RememberedAuthentication::POLICY_KEYS as $key) {
            yield $key => [$key];
        }
        yield 'folded variant' => [' Auth.Admin_Remember_Policy_Log '];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('policyKeys')]
    public function test_the_policy_keys_cannot_be_written_around_the_policy_log(string $key): void
    {
        $admin = $this->admin();
        $this->confirmPassword($admin);
        $service = app(\TheNguyen\CMS\Security\Settings\PrivilegedSettingsService::class);

        foreach ([
            static fn () => $service->set($admin, $key, '1'),
            static fn () => $service->forget($admin, $key),
            static fn () => $service->setMany($admin, [$key => ['1', 'string']]),
        ] as $write) {
            try {
                $write();
                $this->fail('a direct write of '.$key.' was accepted');
            } catch (\TheNguyen\CMS\Security\Settings\ProtectedSettingException $e) {
                $this->assertSame('protected_setting_scope', $e->reasonCode());
            }
        }
    }

    public function test_revocation_ends_the_grant(): void
    {
        $admin = $this->admin();
        $grant = RememberGrant::value($admin, self::TOKEN);
        DB::table('users')->where('id', $admin->id)->update(['remember_token' => self::TOKEN]);
        SecurityRevision::bump($admin->id); // password, e-mail, privileged role, other sessions, operator: all bump

        $this->assertNull($this->restore($admin, $grant, (string) DB::table('users')->where('id', $admin->id)->value('remember_token')));
    }

    public function test_logout_deletes_the_grant_and_cycles_the_token(): void
    {
        $admin = $this->admin();
        $this->assertNotNull($this->restore($admin, RememberGrant::value($admin, self::TOKEN)));
        $this->app['cookie']->flushQueuedCookies();

        $this->app['auth']->guard('web')->logout();

        $this->assertTrue($this->queued()[RememberedAuthentication::COOKIE]->isCleared());
        $this->assertNotSame(self::TOKEN, DB::table('users')->where('id', $admin->id)->value('remember_token'));
    }

    // ---- policy changes ----------------------------------------------------------------------------

    private function policy(User $actor, bool $enabled, int $days): void
    {
        $this->confirmPassword($actor);
        RememberedAuthentication::saveAdminPolicy($actor, $enabled, $days);
        $this->app['auth']->forgetGuards();
    }

    public function test_a_reduction_applies_to_existing_grants(): void
    {
        $admin = $this->admin();
        $grant = RememberGrant::value($admin, self::TOKEN, iat: now()->subDays(2)->getTimestamp());
        $this->policy($admin, true, 1);

        $this->assertNull($this->restore($admin, $grant), 'two days old, policy now one day');
    }

    public function test_an_increase_never_extends_an_existing_grant(): void
    {
        $admin = $this->admin();
        $this->policy($admin, true, 1);
        $grant = RememberGrant::value($admin, self::TOKEN, iat: now()->subHours(2)->getTimestamp(), minutes: 1440);
        $this->policy($admin, true, 30);

        $this->assertNotNull($this->restore($admin, $grant), 'still within its own day');
        $this->travel(23)->hours();
        $this->assertNull($this->restore($admin, $grant), 'its own day is over: the new 30 days do not apply to it');
    }

    public function test_a_reduction_then_an_increase_never_revives_a_grant(): void
    {
        $admin = $this->admin();
        $grant = RememberGrant::value($admin, self::TOKEN, iat: now()->subDays(2)->getTimestamp());
        $this->policy($admin, true, 1);
        $this->policy($admin, true, 7);

        $this->assertNull($this->restore($admin, $grant));
    }

    public function test_disabling_then_enabling_never_revives_a_grant(): void
    {
        $admin = $this->admin();
        $grant = RememberGrant::value($admin, self::TOKEN, iat: now()->subHour()->getTimestamp());
        $this->assertNotNull($this->restore($admin, $grant), 'control');

        $this->travel(1)->minutes();
        $this->policy($admin, false, 7);
        $this->assertNull($this->restore($admin, $grant), 'disabled');

        $this->policy($admin, true, 7);
        $this->assertNull($this->restore($admin, $grant), 're-enabled: an ended grant stays ended');

        $fresh = RememberGrant::value($admin, self::TOKEN, iat: now()->addSecond()->getTimestamp());
        $this->travel(2)->seconds();
        $this->assertNotNull($this->restore($admin, $fresh), 'a grant issued after re-enabling works');
    }

    public function test_the_policy_is_saved_only_by_a_super_administrator_with_recent_authentication_and_audited(): void
    {
        $admin = $this->admin();
        $this->app['session']->driver()->start();
        $this->actingAs($admin);

        try {
            RememberedAuthentication::saveAdminPolicy($admin, true, 3);
            $this->fail('recent authentication is required');
        } catch (SecurityInvariantViolation $e) {
            $this->assertSame('reauth_required', $e->reasonCode());
        }

        $editor = $this->userWithRole('editor');
        $this->confirmPassword($editor);

        try {
            RememberedAuthentication::saveAdminPolicy($editor, true, 3);
            $this->fail('a Super Administrator is required');
        } catch (SecurityInvariantViolation $e) {
            $this->assertSame('not_super_admin', $e->reasonCode());
        }

        $this->policy($admin, true, 3);
        $this->assertSame(3 * 1440, RememberedAuthentication::adminMinutes());
        $row = DB::table('cms_security_events')->where('action', 'settings.privileged.update')->orderByDesc('id')->first();
        $after = json_decode((string) $row->after_state, true);
        $this->assertSame(3, $after['remember_days']);
        $this->assertTrue($after['remember_enabled']);

        $this->expectException(\InvalidArgumentException::class);
        RememberedAuthentication::saveAdminPolicy($admin, true, 5);
    }

    public function test_an_upgraded_site_uses_seven_days_not_the_seeded_never_enforced_thirty(): void
    {
        // What CmsSettingsSeeder wrote on every install before .43; no Super Administrator ever saved the policy.
        \Tests\Support\ProtectedSettingsFixture::set('auth.admin_remember_lifetime_minutes', 43200, 'integer');

        $this->assertSame(10080, RememberedAuthentication::adminMinutes());
    }

    // ---- surfaces --------------------------------------------------------------------------------

    public function test_a_frontend_grant_never_gives_an_administrator_more_than_the_admin_policy(): void
    {
        config(['cms.auth.frontend_remember_lifetime_minutes' => 30 * 1440]);
        $admin = $this->admin();
        $grant = RememberGrant::value($admin, self::TOKEN, 'frontend', now()->subDays(10)->getTimestamp(), 30 * 1440);

        $this->assertNull($this->restore($admin, $grant));
    }

    public function test_a_frontend_grant_follows_the_frontend_policy_for_a_member(): void
    {
        config(['cms.auth.frontend_remember_lifetime_minutes' => 30 * 1440]);
        $member = $this->userWithRole('subscriber');
        $grant = RememberGrant::value($member, self::TOKEN, 'frontend', now()->subDays(10)->getTimestamp(), 30 * 1440);

        $this->assertNotNull($this->restore($member, $grant), 'the existing frontend duration applies');
        $this->travel(21)->days();
        $this->assertNull($this->restore($member, $grant));
    }

    public function test_a_frontend_remember_sign_in_follows_the_frontend_duration(): void
    {
        $member = $this->userWithRole('subscriber');
        $this->signIn($member, true, false);

        $grant = json_decode((string) $this->queued()[RememberedAuthentication::COOKIE]->getValue(), true);
        $this->assertSame('frontend', $grant['s']);
        $this->assertSame(10080 * 60, $grant['exp'] - $grant['iat']);
    }

    // ---- restored sessions -----------------------------------------------------------------------------

    public function test_a_restored_session_ends_at_the_grant_deadline_even_while_active(): void
    {
        $admin = $this->admin();
        $this->assertNotNull($this->restore($admin, RememberGrant::value($admin, self::TOKEN, iat: now()->subDays(6)->getTimestamp())));
        $session = $this->app['session']->driver();

        $this->travel(23)->hours();
        $this->app['auth']->forgetGuards();
        $guard = $this->app['auth']->guard('web');
        $guard->setRequest(tap(Request::create('/admin'), fn (Request $r) => $r->setLaravelSession($session)));
        $this->assertNotNull($guard->user(), 'still within the deadline');

        $this->travel(2)->hours();
        $this->app['auth']->forgetGuards();
        $guard = $this->app['auth']->guard('web');
        $guard->setRequest(tap(Request::create('/admin'), fn (Request $r) => $r->setLaravelSession($session)));
        $this->assertNull($guard->user(), 'the session restored from it ends with it');
    }

    public function test_a_script_request_after_the_deadline_gets_page_expired_not_a_redirect(): void
    {
        $admin = $this->admin();
        $this->assertNotNull($this->restore($admin, RememberGrant::value($admin, self::TOKEN, iat: now()->subDays(6)->getTimestamp())));
        $session = $this->app['session']->driver();

        $this->travel(25)->hours();
        $this->app['auth']->forgetGuards();
        $guard = $this->app['auth']->guard('web');
        $request = Request::create('/livewire/update', 'POST', server: ['HTTP_X_LIVEWIRE' => '1']);
        $request->setLaravelSession($session);
        $guard->setRequest($request);

        try {
            $guard->user();
            $this->fail('a Livewire request past the deadline must get 419');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(419, $e->getStatusCode(), 'the page keeps its unsaved work: the dialog handles 419');
        }
        $this->assertNull($session->get($guard->getName()), 'and the session is still ended');
    }

    public function test_a_password_session_is_not_given_a_remembered_deadline(): void
    {
        $admin = $this->admin();
        $this->signIn($admin, true);
        $session = $this->app['session']->driver();
        $this->assertNull($session->get(RememberedAuthentication::SESSION_KEY));

        $this->travel(8)->days();
        $this->app['auth']->forgetGuards();
        $guard = $this->app['auth']->guard('web');
        $guard->setRequest(tap(Request::create('/admin'), fn (Request $r) => $r->setLaravelSession($session)));
        $this->assertNotNull($guard->user(), 'the guard does not end a password session (the idle limit does)');
    }

    // ---- admin UI --------------------------------------------------------------------------------------

    public function test_the_admin_sign_in_states_the_duration_and_never_preselects_it(): void
    {
        $html = (string) $this->get('/admin/login')->assertOk()->getContent();
        // In the panel's active locale (the test site runs in Vietnamese).
        $this->assertStringContainsString(e(tn_trans('Remember me for :days days', ['days' => 7])), $html);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*remember[^>]*checked/i', $html);

        $en = json_decode((string) file_get_contents(base_path('lang/en.json')), true);
        $vi = json_decode((string) file_get_contents(base_path('lang/vi.json')), true);
        $this->assertSame('Remember me for :days days', $en['Remember me for :days days']);
        $this->assertSame('Ghi nhớ đăng nhập trong :days ngày', $vi['Remember me for :days days']);
        $this->assertSame('Ghi nhớ đăng nhập trong 1 ngày', $vi['Remember me for 1 day']);
    }

    public function test_the_admin_sign_in_hides_remember_while_the_policy_is_off(): void
    {
        config(['cms.auth.admin_remember_enabled' => false]);

        $html = (string) $this->get('/admin/login')->assertOk()->getContent();
        $this->assertStringNotContainsString(e(tn_trans('Remember me for :days days', ['days' => 7])), $html);
        $this->assertStringNotContainsString('type="checkbox"', $html, 'no remember checkbox is rendered');
    }

    public function test_the_settings_page_saves_the_policy(): void
    {
        $admin = $this->admin();
        $this->reauth($admin);

        \Livewire\Livewire::test(\App\Filament\Admin\Pages\RegistrationSettingsPage::class)
            ->assertFormSet(['remember_enabled' => true, 'remember_days' => '7'])
            ->assertSee(tn_trans('Sign-out after inactivity'))
            ->fillForm(['remember_enabled' => true, 'remember_days' => '3'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(3 * 1440, RememberedAuthentication::adminMinutes());
        $this->assertCount(1, RememberedAuthentication::policyLog());
    }

    public function test_the_settings_page_rejects_a_duration_that_is_not_offered(): void
    {
        $admin = $this->admin();
        $this->reauth($admin);

        \Livewire\Livewire::test(\App\Filament\Admin\Pages\RegistrationSettingsPage::class)
            ->fillForm(['remember_days' => '5'])
            ->call('save')
            ->assertHasFormErrors(['remember_days']);

        $this->assertSame(10080, RememberedAuthentication::adminMinutes());
        $this->assertSame([], RememberedAuthentication::policyLog());
    }

    // ---- HTTP: encryption, the admin panel and the status endpoint ---------------------------------

    public function test_over_http_a_valid_grant_restores_the_admin_panel_and_a_forged_one_does_not(): void
    {
        $admin = $this->admin();
        DB::table('users')->where('id', $admin->id)->update(['remember_token' => self::TOKEN]);
        $recaller = $this->app['auth']->guard('web')->getRecallerName();
        $value = $admin->id.'|'.self::TOKEN.'|'.$admin->fresh()->getAuthPassword();

        $this->withCookie($recaller, $value)->withCookie(RememberedAuthentication::COOKIE, RememberGrant::value($admin, self::TOKEN))
            ->get('/admin')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        // A grant written by the client itself is not encrypted with the application key: refused.
        $this->withCookie($recaller, $value)->withUnencryptedCookie(RememberedAuthentication::COOKIE, RememberGrant::value($admin, self::TOKEN))
            ->get('/admin')->assertRedirect();
        $this->assertGuest();
    }

    public function test_the_session_status_endpoint_reports_the_remembered_deadline(): void
    {
        $admin = $this->admin();
        DB::table('users')->where('id', $admin->id)->update(['remember_token' => self::TOKEN]);
        $iat = now()->subDay()->getTimestamp();

        $response = $this->withCookie($this->app['auth']->guard('web')->getRecallerName(), $admin->id.'|'.self::TOKEN.'|'.$admin->fresh()->getAuthPassword())
            ->withCookie(RememberedAuthentication::COOKIE, RememberGrant::value($admin, self::TOKEN, iat: $iat))
            ->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
            ->get(route('filament.admin.cms-session', ['for' => (string) $admin->id]));

        $response->assertOk()->assertJson(['sameAccount' => true, 'restored' => true, 'rememberedUntil' => $iat + 7 * 86400]);
    }
}
