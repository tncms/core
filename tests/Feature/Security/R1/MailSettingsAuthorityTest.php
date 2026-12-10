<?php

declare(strict_types=1);

namespace Tests\Feature\Security\R1;

use App\Filament\Admin\Pages\MailSettingsPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Mail\MailSettingsRepository;
use TheNguyen\CMS\Security\SecurityInvariantViolation;

/**
 * Mail settings are written under the privileged-identity
 * lock with a fresh Super Administrator check, and the connection / send tests (which use the
 * stored SMTP credentials) need recent authentication like the save.
 */
final class MailSettingsAuthorityTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    public function test_a_demotion_committed_elsewhere_is_seen_by_the_mail_writer(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);
        $this->assertTrue(app('cms.permission')->isSuperAdmin($owner)); // memoized for this request

        // Another process removes the role (committed; this process's memo is stale).
        DB::table('cms_role_user')->where('user_id', $owner->getKey())->delete();

        try {
            app(MailSettingsRepository::class)->save(['enabled' => true, 'mailer' => 'smtp', 'host' => 'smtp.r1-evil.test'], $owner);
            $this->fail('a demoted actor must be refused');
        } catch (SecurityInvariantViolation $e) {
            $this->assertSame('not_super_admin', $e->reasonCode());
        }

        $this->assertNull(settings()->readCommitted('mail.host'));
    }

    public function test_send_test_needs_recent_authentication(): void
    {
        Mail::fake();
        $owner = $this->userWithRole('super-admin');
        $this->actingAs($owner);

        Livewire::test(MailSettingsPage::class)->callAction('sendTest', data: ['to' => 'r1-recipient@example.test']);

        Mail::assertNothingOutgoing();
        $this->assertSame(1, $this->events('settings.mail.test', 'denied'));

        $this->reauth($owner);
        Livewire::test(MailSettingsPage::class)->callAction('sendTest', data: ['to' => 'r1-recipient@example.test']);
        Mail::assertSent(\TheNguyen\CMS\Mail\Mailables\MailTestMail::class);
    }

    public function test_connection_test_needs_recent_authentication(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->actingAs($owner);

        Livewire::test(MailSettingsPage::class)->callAction('testConnection');

        $this->assertSame(1, $this->events('settings.mail.test', 'denied'));
        $this->assertNull(settings()->readCommitted('mail.last_test_ok_at'));
        $this->assertNull(settings()->readCommitted('mail.last_test_failed_at'));
    }
}
