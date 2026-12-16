<?php

declare(strict_types=1);

namespace Tests\Feature\Security\AdminEmail;

use App\Filament\Admin\Pages\VerifyAdminEmailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\Identity\AdminEmailVerification;
use TheNguyen\CMS\Security\Identity\AdminVerifyEmail;
use TheNguyen\CMS\Security\Identity\IdentityCutoverGate;
use TheNguyen\CMS\Security\Identity\IdentityLookup;

/**
 * Administrator e-mail verification: own address only, signed link, synchronous delivery, never a
 * false "sent", never an approval, and no bypass of the pre-cutover authorization lock.
 */
final class AdminEmailVerificationTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        @unlink(storage_path(IdentityCutoverGate::APPROVAL_FILE));
        $this->deliverableMail();
    }

    private function deliverableMail(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test', 'mail.from.address' => 'site@example.test']);
    }

    private function admin(bool $verified = false, string $email = 'owner@example.test'): User
    {
        return $this->userWithRole('super-admin', ['email' => $email, 'email_verified_at' => $verified ? now() : null]);
    }

    private function service(): AdminEmailVerification
    {
        return app(AdminEmailVerification::class);
    }

    /** The link actually mailed to the user. */
    private function sentLink(User $user): string
    {
        $url = null;
        Notification::assertSentTo($user, AdminVerifyEmail::class, function (AdminVerifyEmail $n) use ($user, &$url): bool {
            $url = $n->toMail($user)->actionUrl;

            return true;
        });

        return (string) $url;
    }

    private function events(string $action, string $outcome): int
    {
        return DB::table('cms_security_events')->where('action', $action)->where('outcome', $outcome)->count();
    }

    public function test_mail_status_never_counts_a_non_delivering_transport(): void
    {
        foreach (['log' => 'mailer_does_not_deliver', 'array' => 'mailer_does_not_deliver'] as $mailer => $reason) {
            config(['mail.default' => $mailer]);
            $this->assertSame(['mailer' => $mailer, 'deliverable' => false, 'reason' => $reason], $this->service()->mailStatus());
        }
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '']);
        $this->assertSame('smtp_not_configured', $this->service()->mailStatus()['reason']);
        config(['mail.default' => 'nonexistent']);
        $this->assertSame('mailer_missing', $this->service()->mailStatus()['reason']);
        $this->deliverableMail();
        $this->assertTrue($this->service()->mailStatus()['deliverable']);
    }

    public function test_a_failover_that_can_fall_back_to_the_log_is_not_deliverable(): void
    {
        config(['mail.default' => 'failover', 'mail.mailers.failover' => ['transport' => 'failover', 'mailers' => ['smtp', 'log']]]);
        $this->assertSame('mailer_does_not_deliver', $this->service()->mailStatus()['reason']);

        config(['mail.mailers.failover.mailers' => ['smtp', 'smtp']]);
        $this->assertTrue($this->service()->mailStatus()['deliverable']);

        config(['mail.default' => 'roundrobin', 'mail.mailers.roundrobin' => ['transport' => 'roundrobin', 'mailers' => ['array']]]);
        $this->assertFalse($this->service()->mailStatus()['deliverable']);
    }

    public function test_refused_sends_are_throttled_before_any_audit_row(): void
    {
        config(['mail.default' => 'log']);
        $user = $this->admin();

        foreach (range(1, AdminEmailVerification::SEND_MAX) as $i) {
            $this->assertSame('mail_unavailable', $this->service()->send($user));
        }
        $this->assertSame('throttled', $this->service()->send($user));
        $this->assertSame(AdminEmailVerification::SEND_MAX, $this->events(AdminEmailVerification::ACTION_SEND, 'failed'));
    }

    public function test_mail_configuration_details_are_shown_to_super_administrators_only(): void
    {
        config(['mail.default' => 'log']);
        $editor = $this->userWithRole('admin', ['email_verified_at' => null]);

        $this->actingAs($editor)->get('/admin/verify-admin')->assertOk()
            ->assertSee(tn_trans('Ask a Super Administrator to configure e-mail delivery.'))
            ->assertDontSee(tn_trans('The current mailer (:mailer) only records messages and delivers nothing. Configure SMTP or another delivering transport.', ['mailer' => 'log']));

        $this->actingAs($this->admin())->get('/admin/verify-admin')->assertOk()
            ->assertSee(tn_trans('The current mailer (:mailer) only records messages and delivers nothing. Configure SMTP or another delivering transport.', ['mailer' => 'log']));
    }

    public function test_no_mail_transport_reports_unavailable_and_sends_nothing(): void
    {
        Notification::fake();
        config(['mail.default' => 'log']);
        $user = $this->admin();

        $this->assertSame('mail_unavailable', $this->service()->send($user));
        Notification::assertNothingSent();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->assertSame(1, $this->events(AdminEmailVerification::ACTION_SEND, 'failed'));
    }

    public function test_an_untrusted_app_url_is_never_reported_as_sent(): void
    {
        Notification::fake();
        config(['app.url' => 'not a url']);

        $this->assertSame('untrusted_origin', $this->service()->send($this->admin()));
        Notification::assertNothingSent();
    }

    public function test_a_delivery_failure_is_reported_and_verifies_nothing(): void
    {
        // A real SMTP transport to a closed port: the synchronous send throws.
        config(['mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 2]);
        Mail::purge('smtp');
        $user = $this->admin();

        $this->assertSame('delivery_failed', $this->service()->send($user));
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->assertSame(1, $this->events(AdminEmailVerification::ACTION_SEND, 'failed'));
        $this->assertSame(0, $this->events(AdminEmailVerification::ACTION_SEND, 'succeeded'));
    }

    public function test_sending_is_synchronous_throttled_and_audited(): void
    {
        Notification::fake();
        $user = $this->admin();

        foreach (range(1, AdminEmailVerification::SEND_MAX) as $i) {
            $this->assertSame('sent', $this->service()->send($user));
        }
        $this->assertSame('throttled', $this->service()->send($user));
        Notification::assertSentToTimes($user, AdminVerifyEmail::class, AdminEmailVerification::SEND_MAX);
        $this->assertSame(AdminEmailVerification::SEND_MAX, $this->events(AdminEmailVerification::ACTION_SEND, 'succeeded'));
        $this->assertTrue(app(AdminVerifyEmail::class) instanceof \Illuminate\Auth\Notifications\VerifyEmail);
        $this->assertNotInstanceOf(\Illuminate\Contracts\Queue\ShouldQueue::class, new AdminVerifyEmail);
    }

    public function test_the_owner_verifies_through_the_signed_link_once(): void
    {
        Notification::fake();
        $user = $this->admin();
        $rolesBefore = DB::table('cms_role_user')->orderBy('user_id')->get()->toJson();
        $this->service()->send($user);
        $link = $this->sentLink($user);

        $this->assertStringContainsString('/verify-admin?', $link);
        $this->assertStringNotContainsString((string) $user->email, $link, 'only a hash of the address is in the link');

        $this->actingAs($user)->get($link)->assertRedirect(VerifyAdminEmailPage::getUrl());
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertSame(1, $this->events(AdminEmailVerification::ACTION_CONFIRM, 'succeeded'));

        // Replay: no second verification, no second audit row.
        $this->actingAs($user)->get($link)->assertRedirect();
        $this->assertSame(1, $this->events(AdminEmailVerification::ACTION_CONFIRM, 'succeeded'));

        // Verification never approves a cutover and never touches roles.
        $this->assertFileDoesNotExist(storage_path(IdentityCutoverGate::APPROVAL_FILE));
        $this->assertSame($rolesBefore, DB::table('cms_role_user')->orderBy('user_id')->get()->toJson());
    }

    public function test_the_result_page_shows_success(): void
    {
        $user = $this->admin();
        $this->actingAs($user);
        session()->flash(VerifyAdminEmailPage::RESULT_KEY, 'verified');

        Livewire::test(VerifyAdminEmailPage::class)->assertSee(tn_trans('Your e-mail address is verified.'));
    }

    public function test_an_expired_link_is_rejected(): void
    {
        Notification::fake();
        $user = $this->admin();
        $this->service()->send($user);
        $link = $this->sentLink($user);

        $this->travel(AdminVerifyEmail::expiryMinutes() + 1)->minutes();
        $this->actingAs($user)->get($link)->assertRedirect();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->assertSame(1, $this->events(AdminEmailVerification::ACTION_CONFIRM, 'failed'));
    }

    public function test_a_forged_link_is_rejected(): void
    {
        Notification::fake();
        $user = $this->admin();
        $this->service()->send($user);
        $link = $this->sentLink($user);

        foreach ([
            preg_replace('/signature=[0-9a-f]+/', 'signature='.str_repeat('0', 64), $link),
            preg_replace('/hash=[0-9a-f]+/', 'hash='.sha1('attacker@example.test'), $link),
            preg_replace('/expires=\d+/', 'expires='.(time() + 86400 * 365), $link),
        ] as $forged) {
            $this->actingAs($user)->get($forged)->assertRedirect();
        }
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_one_administrator_cannot_verify_another_administrators_address(): void
    {
        Notification::fake();
        $victim = $this->admin(false, 'victim@example.test');
        $other = $this->admin(false, 'other@example.test');
        $this->service()->send($victim);
        $link = $this->sentLink($victim);

        $this->actingAs($other)->get($link)->assertRedirect();
        $this->assertFalse($victim->fresh()->hasVerifiedEmail());
        $this->assertFalse($other->fresh()->hasVerifiedEmail());
        $this->assertSame(0, $this->events(AdminEmailVerification::ACTION_CONFIRM, 'succeeded'));
    }

    public function test_a_link_dies_when_the_address_changes(): void
    {
        Notification::fake();
        $user = $this->admin(false, 'before@example.test');
        $this->service()->send($user);
        $link = $this->sentLink($user);

        DB::table('users')->where('id', $user->id)->update(['email' => 'after@example.test']);
        $this->actingAs($user->fresh())->get($link)->assertRedirect();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_concurrent_confirmations_verify_once(): void
    {
        $user = $this->admin();
        $hash = sha1($user->email);
        $results = [
            $this->service()->confirm($user, (string) $user->id, $hash, true),
            $this->service()->confirm($user->fresh(), (string) $user->id, $hash, true),
        ];

        $this->assertSame(['verified', 'already_verified'], $results);
        $this->assertSame(1, $this->events(AdminEmailVerification::ACTION_CONFIRM, 'succeeded'));
    }

    public function test_an_audit_failure_rolls_the_verification_back(): void
    {
        $user = $this->admin();
        DB::connection()->beforeExecuting(static function (string $query): void {
            // Any grammar's identifier quoting: "x" (SQLite), `x` (MySQL/MariaDB).
            if (preg_match('/^insert into [`"]?cms_security_events[`"]?\s/i', $query) === 1) {
                throw new \RuntimeException('audit store down');
            }
        });

        try {
            $this->service()->confirm($user, (string) $user->id, sha1($user->email), true);
            $this->fail('an unaudited verification must not commit');
        } catch (\TheNguyen\CMS\Security\AuditPersistenceException) {
        }
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_an_expired_session_goes_through_login_without_verifying(): void
    {
        Notification::fake();
        $user = $this->admin();
        $this->service()->send($user);
        $link = $this->sentLink($user);

        $this->get($link)->assertRedirect();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_an_unverified_administrator_uses_the_admin_normally(): void
    {
        $user = $this->admin();
        $this->actingAs($user)->get('/admin')->assertOk();
        $this->actingAs($user)->get('/admin/verify-admin')->assertOk()->assertSee(tn_trans('Not verified'));
    }

    public function test_every_super_administrator_is_listed_with_masked_addresses(): void
    {
        $owner = $this->admin(true, 'owner@example.test');
        $this->admin(false, 'second@example.test');

        $accounts = $this->service()->privilegedAccounts();
        $this->assertCount(2, $accounts);
        $this->assertSame([true, false], array_column($accounts, 'verified'));
        $this->assertSame('ow***@example.test', $accounts[0]['email']);

        $this->actingAs($owner)->get('/admin/verify-admin')->assertOk()->assertSee('se***@example.test')->assertDontSee('second@example.test');
    }

    public function test_the_page_does_not_bypass_the_pre_cutover_lock(): void
    {
        $user = $this->admin();
        $migration = require base_path('packages/thenguyen/cms-core/database/migrations/2026_12_01_000004_security_identity_cutover.php');
        $migration->down();
        IdentityLookup::flushSchemaCache();
        $this->assertFalse(Schema::hasColumn('users', IdentityLookup::COLUMN));
        app()->forgetInstance('cms.permission');

        $this->actingAs($user)->get('/admin/verify-admin')->assertForbidden();
        $this->actingAs($user)->get('/admin')->assertForbidden();
    }
}
