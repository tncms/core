<?php

declare(strict_types=1);

namespace Tests\Feature\Security\A;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityService;
use TheNguyen\CMS\Security\RecentAuthentication;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Security\SystemContext;

/**
 * Recent-authentication lifecycle cases not covered by
 * RecentAuthenticationTest (session lifecycle, real credential change, forged or
 * client-shaped proofs, and every A-scope consumer refusing without a proof).
 */
final class RecentAuthenticationLifecycleTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    private function store(): \Illuminate\Contracts\Session\Session
    {
        return $this->app['session.store'];
    }

    public function test_valid_confirmation_is_accepted_within_the_window(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);

        $this->travel(RecentAuthentication::WINDOW_SECONDS - 5)->seconds();

        $this->assertTrue(RecentAuthentication::isValidFor($owner));
    }

    public function test_logout_and_new_login_do_not_carry_the_confirmation(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);
        $this->assertTrue(RecentAuthentication::isValidFor($owner));

        // What the logout endpoints do: guard logout, session invalidate.
        Auth::guard('web')->logout();
        $this->store()->invalidate();
        $this->store()->regenerateToken();
        $this->assertFalse(RecentAuthentication::isValidFor($owner));

        // A new login (session id migrated) starts without a proof.
        Auth::guard('web')->login($owner);
        $this->store()->regenerate();
        $this->assertFalse(RecentAuthentication::isValidFor($owner));
    }

    public function test_login_session_regeneration_invalidates_a_copied_proof(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);
        $proof = $this->store()->get(RecentAuthentication::SESSION_KEY);

        // Session fixation-style reuse: the proof survives into a migrated session
        // (regenerate without destroy keeps the data) but its session id no longer matches.
        $this->store()->regenerate();
        $this->assertSame($proof, $this->store()->get(RecentAuthentication::SESSION_KEY));
        $this->assertFalse(RecentAuthentication::isValidFor($owner));
    }

    public function test_real_password_change_invalidates_the_confirmation(): void
    {
        $owner = $this->userWithRole('super-admin', ['password' => 'long-password-1']);
        $this->reauth($owner);

        $owner->forceFill(['password' => 'long-password-2'])->save();

        $this->assertFalse(RecentAuthentication::isValidFor($owner->fresh()));
    }

    public function test_role_change_of_the_actor_invalidates_the_confirmation(): void
    {
        $owner = $this->userWithRole('super-admin');
        $second = $this->userWithRole('super-admin');
        $this->reauth($owner);

        app(PrivilegedIdentityService::class)->revokeSuperAdmin($owner, SystemContext::console('inv9'), 'inv9');

        $this->assertFalse(RecentAuthentication::isValidFor($owner->fresh()));
        $this->assertNotNull($second);
    }

    public function test_client_shaped_or_tampered_proofs_are_rejected(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);
        $valid = $this->store()->get(RecentAuthentication::SESSION_KEY);

        $cases = [
            'future timestamp' => ['at' => now()->getTimestamp() + 3600] + $valid,
            'string timestamp' => ['at' => (string) now()->getTimestamp()] + $valid,
            'missing session id' => array_diff_key($valid, ['session_id' => true]),
            'wrong revision' => ['revision' => (int) ($valid['revision'] ?? 0) + 1] + $valid,
            'integer user id' => ['user_id' => (int) $owner->id] + $valid,
            'scalar proof' => 'confirmed',
        ];

        foreach ($cases as $label => $proof) {
            $this->store()->put(RecentAuthentication::SESSION_KEY, $proof);
            $this->assertFalse(RecentAuthentication::isValidFor($owner), $label);
        }

        // Request input and cookies are never read.
        $this->store()->forget(RecentAuthentication::SESSION_KEY);
        request()->cookies->set(RecentAuthentication::SESSION_KEY, json_encode($valid));
        request()->merge([RecentAuthentication::SESSION_KEY => $valid]);
        $this->assertFalse(RecentAuthentication::isValidFor($owner));
    }

    public function test_window_is_enforced_from_the_server_clock(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);

        $this->travel(RecentAuthentication::WINDOW_SECONDS)->seconds();
        $this->assertTrue(RecentAuthentication::isValidFor($owner), 'boundary inclusive');

        $this->travel(1)->seconds();
        $this->assertFalse(RecentAuthentication::isValidFor($owner));
    }

    public function test_every_a_scope_consumer_refuses_without_a_proof(): void
    {
        $owner = $this->userWithRole('super-admin');
        $second = $this->userWithRole('super-admin');
        $editor = $this->userWithRole('editor');
        $this->actingAs($owner);
        $this->store()->start();
        $service = app(PrivilegedIdentityService::class);
        $editorRole = $this->roleId('editor');
        $superRole = $this->roleId('super-admin');

        $calls = [
            'grant' => fn () => $service->grantSuperAdmin($editor, $owner),
            'revoke' => fn () => $service->revokeSuperAdmin($second, $owner),
            'sync' => fn () => $service->syncRoles($editor, [$editorRole, $superRole], $owner),
            'delete' => fn () => app('cms.user.deletion')->delete($second, $owner),
        ];

        foreach ($calls as $label => $call) {
            try {
                $call();
                $this->fail("$label accepted without recent authentication");
            } catch (SecurityInvariantViolation $e) {
                $this->assertSame('reauth_required', $e->reasonCode(), $label);
            }
        }

        $this->assertTrue($this->isSuper($second));
        $this->assertFalse($this->isSuper($editor));
        $this->assertNotNull(User::query()->find($second->id));
    }
}
