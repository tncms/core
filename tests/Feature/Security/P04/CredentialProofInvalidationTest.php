<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\RecentAuthentication;

/**
 * An outstanding recent-authentication proof bound to the
 * previous security revision never authorizes anything after any credential change, on every
 * Core path that changes a password or an e-mail. A rolled-back change leaves the revision as it
 * was. The admin panel enables neither Filament password reset nor its profile page (asserted).
 */
final class CredentialProofInvalidationTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        $this->seedRbac();
    }

    /** @return array{rev: int, remember: ?string} */
    private function state(User $user): array
    {
        $row = DB::table('users')->where('id', $user->id)->first(['security_revision', 'remember_token']);

        return ['rev' => (int) $row->security_revision, 'remember' => $row->remember_token];
    }

    /** Give $user an outstanding proof in the (test) session and return the state before. */
    private function proofFor(User $user): array
    {
        $this->reauth($user);
        DB::table('users')->where('id', $user->id)->update(['remember_token' => 'before-'.$user->id]);
        $this->assertTrue(RecentAuthentication::isValidFor($user->fresh()), 'fixture: proof valid before the change');

        return $this->state($user);
    }

    private function assertProofDead(User $user, array $before, string $path): void
    {
        $after = $this->state($user);
        // Raised at least once (the self-service e-mail change raises it twice: save hook + session rotation).
        $this->assertGreaterThan($before['rev'], $after['rev'], "{$path}: revision raised");
        $this->assertNotSame($before['remember'], $after['remember'], "{$path}: remember token cycled");
        $this->assertFalse(RecentAuthentication::isValidFor($user->fresh()), "{$path}: the old proof is refused");
    }

    public function test_password_reset_by_token_kills_the_proof(): void
    {
        $user = $this->userWithRole('super-admin');
        $before = $this->proofFor($user);
        $token = Password::broker()->createToken($user);
        auth()->logout();

        $this->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'N3w-passw0rd!x', 'password_confirmation' => 'N3w-passw0rd!x'])->assertRedirect();

        $this->assertProofDead($user, $before, 'reset');
    }

    public function test_self_service_password_change_kills_the_proof_and_lifecycle_needs_reauthentication(): void
    {
        $user = $this->userWithRole('super-admin');
        $before = $this->proofFor($user);
        app('cms.account')->updatePassword($user, 'N3w-passw0rd!x', $this->sessionRequest());

        $this->assertProofDead($user, $before, 'self password');
        $this->assertRefused('reauth_required', fn () => LifecycleActor::authorize(LifecycleActor::user($user->fresh()), 'plugin.activate', 'hello-world'));
    }

    public function test_self_service_email_change_kills_the_proof(): void
    {
        $user = $this->userWithRole('subscriber');
        $before = $this->proofFor($user);

        app('cms.account')->updateEmail($user, 'changed-'.$user->id.'@example.test', $this->sessionRequest());

        $this->assertProofDead($user, $before, 'self e-mail');
    }

    public function test_administrative_password_and_email_changes_kill_the_target_proof(): void
    {
        $owner = $this->userWithRole('super-admin');
        $target = $this->userWithRole('editor');

        foreach (['admin password' => ['password' => 'Adm1n-set-passw0rd'], 'admin e-mail' => ['email' => 'admin-set-'.$target->id.'@example.test']] as $path => $change) {
            $before = $this->proofFor($target);
            $proof = $this->app['session.store']->get(RecentAuthentication::SESSION_KEY);
            $this->reauth($owner);

            $this->identities()->updateAccount($target->fresh(), $change, null, $owner);

            $this->app['session.store']->put(RecentAuthentication::SESSION_KEY, $proof); // the target's own proof
            $this->assertProofDead($target, $before, $path);
        }
    }

    public function test_operator_email_change_kills_the_proof(): void
    {
        $user = $this->userWithRole('editor');
        $before = $this->proofFor($user);

        $this->assertSame(0, Artisan::call('cms:security:change-email', ['--id' => $user->id, '--email' => 'operator-'.$user->id.'@example.test', '--confirm' => true]));

        $this->assertProofDead($user, $before, 'operator e-mail');
    }

    public function test_a_rolled_back_change_leaves_revision_and_credentials_unchanged(): void
    {
        $owner = $this->userWithRole('super-admin');
        $target = $this->userWithRole('editor');
        $before = $this->state($target);
        $email = $target->email;
        $fail = true;
        $this->failAuditInserts($fail);
        $this->reauth($owner);

        try {
            $this->identities()->updateAccount($target, ['email' => 'rolled-back@example.test'], null, $owner);
            $this->fail('the audit failure must abort the change');
        } catch (\Throwable) {
        }
        $fail = false;

        $this->assertSame($email, DB::table('users')->where('id', $target->id)->value('email'));
        $this->assertSame($before['rev'], $this->state($target)['rev']);
    }

    public function test_the_admin_panel_exposes_no_filament_password_reset_or_profile_page(): void
    {
        $panel = filament()->getPanel('admin');
        $this->assertFalse($panel->hasPasswordReset());
        $this->assertFalse($panel->hasProfile());
        $this->assertFalse($panel->hasEmailChangeVerification());
    }

    private function sessionRequest(): \Illuminate\Http\Request
    {
        $request = request();
        $request->setLaravelSession($this->app['session.store']);

        return $request;
    }
}
