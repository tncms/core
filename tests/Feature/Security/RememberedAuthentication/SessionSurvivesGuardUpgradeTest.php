<?php

declare(strict_types=1);

namespace Tests\Feature\Security\RememberedAuthentication;

use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\SecurityRevision;

/**
 * A session signed in before the remembered-authentication guard existed (Laravel's SessionGuard stored the login
 * under a key derived from its own class) is still signed in after the upgrade: the guard keeps Laravel's key.
 */
final class SessionSurvivesGuardUpgradeTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    public function test_a_session_from_before_the_upgrade_stays_signed_in(): void
    {
        $this->seedRbac();
        $user = $this->userWithRole('super-admin');
        $session = [
            'login_web_'.sha1(SessionGuard::class) => $user->id,
            SecurityRevision::SESSION_KEY => ['id' => (string) $user->id, 'rev' => SecurityRevision::of($user)],
        ];

        $this->withSession($session)->get('/admin')->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('login_web_'.sha1(SessionGuard::class), auth()->guard('web')->getName());
    }
}
