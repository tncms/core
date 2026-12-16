<?php

declare(strict_types=1);

namespace Tests\Feature\Security\AdminEmail;

use App\Filament\Admin\Pages\VerifyAdminEmailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\Identity\AdminEmailVerification;
use TheNguyen\CMS\Security\Identity\AdminVerifyEmail;
use TheNguyen\CMS\Security\Identity\IdentityCutoverGate;
use TheNguyen\CMS\Security\SecurityRevision;

/**
 * Administrator e-mail verification and the security revision (session revocation on the web group).
 * Verifying never revokes the current or a remembered session, and the verification page itself is
 * ended by a password change made elsewhere.
 */
final class VerificationSessionInteractionTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        @unlink(storage_path(IdentityCutoverGate::APPROVAL_FILE));
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test', 'mail.from.address' => 'site@example.test']);
    }

    private function admin(): User
    {
        $user = $this->userWithRole('super-admin', ['email' => 'owner@example.test', 'email_verified_at' => null]);
        DB::table('users')->where('id', $user->id)->update(['remember_token' => 'remembered-token-before']);

        return $user->fresh();
    }

    /** A session stamped at the user's current revision, as every login does. */
    private function stamped(User $user): array
    {
        return [SecurityRevision::SESSION_KEY => ['id' => (string) $user->id, 'rev' => SecurityRevision::of($user)]];
    }

    private function link(User $user): string
    {
        Notification::fake();
        app(AdminEmailVerification::class)->send($user);
        $url = null;
        Notification::assertSentTo($user, AdminVerifyEmail::class, function (AdminVerifyEmail $n) use ($user, &$url): bool {
            $url = $n->toMail($user)->actionUrl;

            return true;
        });

        return (string) $url;
    }

    public function test_verifying_keeps_the_current_and_the_remembered_session(): void
    {
        $user = $this->admin();
        $revision = SecurityRevision::of($user);
        $session = $this->stamped($user);
        $link = $this->link($user);

        $this->actingAs($user)->withSession($session)->get($link)->assertRedirect(VerifyAdminEmailPage::getUrl());

        $after = $user->fresh();
        $this->assertTrue($after->hasVerifiedEmail());
        $this->assertSame($revision, SecurityRevision::of($after), 'verification does not raise the security revision');
        $this->assertSame('remembered-token-before', $after->remember_token, 'the remember token is not cycled');
        $this->assertSame($session[SecurityRevision::SESSION_KEY], session(SecurityRevision::SESSION_KEY), 'the session stamp is unchanged');

        // The same session, reloaded from the database as the guard does, is still signed in.
        $this->actingAs($after)->withSession($session)->get(VerifyAdminEmailPage::getUrl())->assertOk();
        $this->assertAuthenticatedAs($after);
    }

    public function test_the_verification_page_is_ended_by_a_password_change_made_elsewhere(): void
    {
        $user = $this->admin();
        $session = $this->stamped($user);
        $this->actingAs($user)->withSession($session)->get(VerifyAdminEmailPage::getUrl())->assertOk();

        $user->forceFill(['password' => Hash::make('changed-elsewhere-1!')])->save();
        $changed = $user->fresh();
        $this->assertGreaterThan($session[SecurityRevision::SESSION_KEY]['rev'], SecurityRevision::of($changed));

        $this->actingAs($changed)->withSession($session)->get(VerifyAdminEmailPage::getUrl())->assertRedirect();
        $this->assertGuest();
    }

    /** An operator revocation changes no password, so only the security revision can end this session. */
    public function test_the_verification_page_is_ended_by_an_operator_session_revocation(): void
    {
        $user = $this->admin();
        $session = $this->stamped($user);
        $this->actingAs($user)->withSession($session)->get(VerifyAdminEmailPage::getUrl())->assertOk();

        SecurityRevision::bump($user->id);

        $this->actingAs($user->fresh())->withSession($session)->get(VerifyAdminEmailPage::getUrl())->assertRedirect();
        $this->assertGuest();
    }

    public function test_a_verification_link_opened_by_a_revoked_session_verifies_nothing(): void
    {
        $user = $this->admin();
        $session = $this->stamped($user);
        $link = $this->link($user);

        $user->forceFill(['password' => Hash::make('changed-elsewhere-2!')])->save();

        $this->actingAs($user->fresh())->withSession($session)->get($link)->assertRedirect();
        $this->assertGuest();
        $this->assertFalse($user->fresh()->hasVerifiedEmail(), 'a session ended by the revision cannot confirm the link');
    }
}
