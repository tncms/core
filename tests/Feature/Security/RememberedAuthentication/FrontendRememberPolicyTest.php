<?php

declare(strict_types=1);

namespace Tests\Feature\Security\RememberedAuthentication;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\Support\RememberGrant;
use Tests\TestCase;
use TheNguyen\CMS\Security\RecentAuthentication;
use TheNguyen\CMS\Security\RememberedAuthentication;
use TheNguyen\CMS\Security\Settings\PrivilegedSettingsService;
use TheNguyen\CMS\Security\Settings\ProtectedSettingException;

/**
 * The frontend remember duration (`auth.frontend_remember_lifetime_minutes`) changed through its supported
 * writer, PrivilegedSettingsService, holds existing frontend grants to every duration in effect since they were
 * issued: a grant that ended under a reduced or disabled (0) duration never becomes valid again.
 */
final class FrontendRememberPolicyTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    private const TOKEN = 'remember-token-for-tests-0123456789';

    private const KEY = 'auth.frontend_remember_lifetime_minutes';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        $this->owner = $this->userWithRole('super-admin', ['password' => 'as-h1-long-password']);
    }

    private function restore(User $user, string $grant): ?User
    {
        DB::table('users')->where('id', $user->id)->update(['remember_token' => self::TOKEN]);
        $this->app['auth']->forgetGuards();
        $guard = $this->app['auth']->guard('web');
        $store = $this->app['session']->driver();
        $store->setId(null);
        $store->flush();
        $request = Request::create('/account', 'GET', [], [
            $guard->getRecallerName() => $user->id.'|'.self::TOKEN.'|'.$user->fresh()->getAuthPassword(),
            RememberedAuthentication::COOKIE => $grant,
        ]);
        $request->setLaravelSession($store);
        $this->app->instance('request', $request);
        $guard->setRequest($request);

        return $guard->user();
    }

    private function confirm(): void
    {
        $this->app['session']->driver()->start();
        $this->actingAs($this->owner);
        RecentAuthentication::confirm($this->owner);
    }

    private function setFrontend(int $minutes, string $via = 'set'): void
    {
        $this->confirm();
        $service = app(PrivilegedSettingsService::class);
        match ($via) {
            'set' => $service->set($this->owner, self::KEY, $minutes, 'integer'),
            'setMany' => $service->setMany($this->owner, [self::KEY => [$minutes, 'integer']]),
        };
        $this->app['auth']->forgetGuards();
    }

    private function member(): User
    {
        return $this->userWithRole('subscriber');
    }

    private function frontendGrant(User $user, int $ageMinutes, int $minutes = 10080): string
    {
        return RememberGrant::value($user, self::TOKEN, RememberedAuthentication::FRONTEND, now()->subMinutes($ageMinutes)->getTimestamp(), $minutes);
    }

    public function test_a_reduction_applies_to_an_existing_frontend_grant(): void
    {
        $member = $this->member();
        $grant = $this->frontendGrant($member, 2 * 1440);
        $this->assertNotNull($this->restore($member, $grant), 'control: two days into seven');

        $this->setFrontend(1440);

        $this->assertNull($this->restore($member, $grant), 'two days old, duration now one day');
    }

    public static function writers(): iterable
    {
        yield 'set' => ['set'];
        yield 'setMany' => ['setMany'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('writers')]
    public function test_a_reduction_then_an_increase_never_revives_a_frontend_grant(string $via): void
    {
        $member = $this->member();
        $grant = $this->frontendGrant($member, 2 * 1440);

        $this->setFrontend(1440, $via);
        $this->assertNull($this->restore($member, $grant), 'expired under the reduced duration');

        $this->travel(1)->minutes();
        $this->setFrontend(10080, $via);
        $this->assertNull($this->restore($member, $grant), 'the increase must not revive it');
    }

    public function test_disabling_then_enabling_never_revives_a_frontend_grant(): void
    {
        $member = $this->member();
        $grant = $this->frontendGrant($member, 60);
        $this->assertNotNull($this->restore($member, $grant), 'control');

        $this->travel(1)->minutes();
        $this->setFrontend(0);
        $this->assertNull($this->restore($member, $grant), 'disabled');

        $this->travel(1)->minutes();
        $this->setFrontend(10080);
        $this->assertNull($this->restore($member, $grant), 're-enabled: an ended grant stays ended');

        $fresh = RememberGrant::value($member, self::TOKEN, RememberedAuthentication::FRONTEND, now()->addSecond()->getTimestamp());
        $this->travel(2)->seconds();
        $this->assertNotNull($this->restore($member, $fresh), 'a grant issued after re-enabling works');
    }

    public function test_forgetting_the_duration_after_a_reduction_never_revives_a_frontend_grant(): void
    {
        $member = $this->member();
        $grant = $this->frontendGrant($member, 2 * 1440);
        $this->setFrontend(1440);
        $this->assertNull($this->restore($member, $grant));

        $this->travel(1)->minutes();
        $this->confirm();
        app(PrivilegedSettingsService::class)->forget($this->owner, self::KEY); // back to the 7-day config default
        $this->app['auth']->forgetGuards();

        $this->assertNull($this->restore($member, $grant));
    }

    public function test_an_increase_never_extends_an_existing_frontend_grant_and_a_new_grant_gets_it(): void
    {
        $member = $this->member();
        $this->setFrontend(1440);
        $grant = $this->frontendGrant($member, 60, 1440);

        $this->travel(1)->minutes();
        $this->setFrontend(30 * 1440);
        $this->assertNotNull($this->restore($member, $grant), 'still within its own day');
        $this->travel(23)->hours();
        $this->assertNull($this->restore($member, $grant), 'its own day is over');

        $fresh = RememberGrant::value($member, self::TOKEN, RememberedAuthentication::FRONTEND, now()->getTimestamp(), 30 * 1440);
        $this->travel(10)->days();
        $this->assertNotNull($this->restore($member, $fresh), 'a grant issued under 30 days lasts 30 days');
    }

    public function test_frontend_policy_changes_never_touch_an_admin_grant(): void
    {
        $admin = $this->owner;
        $grant = RememberGrant::value($admin, self::TOKEN, RememberedAuthentication::ADMIN, now()->subDays(2)->getTimestamp());

        $this->setFrontend(0);
        $this->assertNotNull($this->restore($admin, $grant), 'disabling frontend remember does not end an admin grant');

        $this->travel(1)->minutes();
        $this->setFrontend(30 * 1440);
        $this->travel(6)->days();
        $this->assertNull($this->restore($admin, $grant), 'and never extends it past its own seven days');
    }

    public function test_an_administrators_frontend_grant_is_held_to_both_policies(): void
    {
        $admin = $this->owner;
        $grant = RememberGrant::value($admin, self::TOKEN, RememberedAuthentication::FRONTEND, now()->subDays(2)->getTimestamp());

        $this->setFrontend(1440);
        $this->travel(1)->minutes();
        $this->setFrontend(10080);
        $this->assertNull($this->restore($admin, $grant), 'the frontend log applies to a frontend grant');

        $second = RememberGrant::value($admin, self::TOKEN, RememberedAuthentication::FRONTEND, now()->subDays(2)->getTimestamp());
        $this->confirm();
        RememberedAuthentication::saveAdminPolicy($admin, true, 1);
        $this->travel(1)->minutes();
        RememberedAuthentication::saveAdminPolicy($admin, true, 7);
        $this->app['auth']->forgetGuards();
        $this->assertNull($this->restore($admin, $second), 'and so does the admin log');
    }

    public function test_a_frontend_duration_change_is_audited_with_its_value(): void
    {
        $this->setFrontend(3 * 1440);

        $row = DB::table('cms_security_events')->where('action', 'settings.privileged.update')->orderByDesc('id')->first();
        $after = json_decode((string) $row->after_state, true);
        $this->assertSame('auth.frontend_remember_lifetime_minutes', $after['key']);
        $this->assertSame(3 * 1440, $after['frontend_remember_minutes']);
    }

    public static function logKeyVariants(): iterable
    {
        yield 'exact' => [RememberedAuthentication::FRONTEND_LOG_KEY];
        yield 'folded variant' => [' Auth.Frontend_Remember_Policy_Log '];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('logKeyVariants')]
    public function test_the_frontend_policy_log_cannot_be_written_directly(string $key): void
    {
        $this->confirm();
        $service = app(PrivilegedSettingsService::class);
        $owner = $this->owner;

        foreach ([
            static fn () => $service->set($owner, $key, '[]'),
            static fn () => $service->forget($owner, $key),
            static fn () => $service->setMany($owner, [$key => ['[]', 'json']]),
        ] as $write) {
            try {
                $write();
                $this->fail('a direct write of '.$key.' was accepted');
            } catch (ProtectedSettingException $e) {
                $this->assertSame('protected_setting_scope', $e->reasonCode());
            }
        }
    }

    public static function mistypedDurations(): iterable
    {
        yield 'not numeric' => ['abc', 'integer'];
        yield 'boolean' => [true, 'boolean'];
        yield 'string type' => ['1440', 'string'];
        yield 'negative' => [-5, 'integer'];
        yield 'fraction' => [1.5, 'integer'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mistypedDurations')]
    public function test_a_mistyped_frontend_duration_is_refused_so_the_log_always_matches_the_stored_value(mixed $value, string $type): void
    {
        $this->confirm();
        $service = app(PrivilegedSettingsService::class);
        $owner = $this->owner;

        foreach ([
            static fn () => $service->set($owner, self::KEY, $value, $type),
            static fn () => $service->setMany($owner, [self::KEY => [static fn () => $value, $type]]),
        ] as $write) {
            try {
                $write();
                $this->fail('a mistyped frontend duration was accepted');
            } catch (ProtectedSettingException $e) {
                $this->assertSame('protected_setting_value', $e->reasonCode());
            }
        }
        $this->assertSame([], RememberedAuthentication::policyLog(true, RememberedAuthentication::FRONTEND), 'nothing was written');
    }

    public function test_a_numeric_string_duration_is_logged_as_the_value_it_stores(): void
    {
        $this->setFrontendRaw('1440');

        $this->assertSame(1440, RememberedAuthentication::policyMinutes(RememberedAuthentication::FRONTEND));
        $this->assertSame(1440, RememberedAuthentication::policyLog(true, RememberedAuthentication::FRONTEND)[0][1]);
    }

    public function test_reseeding_after_a_forget_never_changes_the_effective_frontend_duration(): void
    {
        config(['cms.auth.frontend_remember_lifetime_minutes' => 1440]);
        $this->confirm();
        app(PrivilegedSettingsService::class)->forget($this->owner, self::KEY);
        $before = RememberedAuthentication::policyMinutes(RememberedAuthentication::FRONTEND);

        $this->seed(\TheNguyen\CMS\Database\Seeders\CmsSettingsSeeder::class);
        \Illuminate\Support\Facades\Cache::flush();

        $this->assertSame(1440, $before);
        $this->assertSame($before, RememberedAuthentication::policyMinutes(RememberedAuthentication::FRONTEND));
    }

    private function setFrontendRaw(string $value): void
    {
        $this->confirm();
        app(PrivilegedSettingsService::class)->set($this->owner, self::KEY, $value, 'integer');
    }

    public function test_the_frontend_duration_is_still_written_only_by_a_super_administrator_with_recent_authentication(): void
    {
        $editor = $this->userWithRole('editor');
        $this->app['session']->driver()->start();
        $this->actingAs($editor);
        RecentAuthentication::confirm($editor);

        $this->expectException(\TheNguyen\CMS\Security\SecurityInvariantViolation::class);
        app(PrivilegedSettingsService::class)->set($editor, self::KEY, 1440, 'integer');
    }
}
