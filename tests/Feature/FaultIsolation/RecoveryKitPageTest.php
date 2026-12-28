<?php

declare(strict_types=1);

namespace Tests\Feature\FaultIsolation;

use Tests\Feature\FaultIsolation\Concerns\RecoveryHarness;
use Tests\TestCase;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryCredentials;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryPolicy;
use TheNguyen\CMS\Security\RecentAuthentication;

/**
 * AR-1 §3.1 / NF-7d (NAT-45): kit issuance in the normal context through a plain Core page; the
 * plaintext appears only in the one no-store response, never in the session or any later page.
 */
final class RecoveryKitPageTest extends TestCase
{
    use RecoveryHarness;

    protected function setUp(): void
    {
        $this->startRecoveryHarness();
        parent::setUp();
        $this->migrateFresh();
        $this->enterNormalProcess();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->stopRecoveryHarness(); // never leave a trigger file behind, even if tearDown fails
        }
    }

    public function test_only_a_recently_authenticated_super_admin_can_issue_and_codes_are_shown_once(): void
    {
        $this->get('/admin/recovery-kit')->assertRedirect();

        $plain = \App\Models\User::factory()->create();
        $this->actingAs($plain)->get('/admin/recovery-kit')->assertForbidden();

        $owner = $this->superAdmin();
        $this->actingAs($owner)->get('/admin/recovery-kit')->assertRedirectContains('security/confirm-password');

        // Recent-auth proofs are bound to the session id, so the confirmed path runs against the
        // controller with this test's session (the HTTP gate above proves the refusals).
        $this->actingAs($owner);
        RecentAuthentication::confirm($owner);
        $controller = app(\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryKitController::class);
        $request = \Illuminate\Http\Request::create('/admin/recovery-kit');
        $request->setUserResolver(static fn () => $owner);
        $this->assertStringContainsString('no valid recovery kit', (string) $controller->show($request)->getContent());

        $response = $controller->issue(\Illuminate\Http\Request::create('/admin/recovery-kit', 'POST')->setUserResolver(static fn () => $owner));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        preg_match_all('/[0-9a-f]{16}\.[0-9a-f]{32}/', (string) $response->getContent(), $m);
        $this->assertCount(RecoveryPolicy::KIT_SIZE, array_unique($m[0]));

        foreach ($m[0] as $code) {
            $this->assertStringNotContainsString($code, (string) json_encode(session()->all()), 'never in the session');
            $this->assertStringNotContainsString(explode('.', $code)[1], (string) json_encode(app(RecoveryCredentials::class)->read()), 'only verifiers stored');
        }
        $this->assertStringNotContainsString($m[0][0], (string) $controller->show($request)->getContent(), 'never shown again');
        $this->assertTrue(app(RecoveryCredentials::class)->hasUsableKit($owner));

        $controller->revoke(\Illuminate\Http\Request::create('/admin/recovery-kit/revoke', 'POST')->setUserResolver(static fn () => $owner));
        $this->assertFalse(app(RecoveryCredentials::class)->hasUsableKit($owner));
    }
    public function test_the_admin_panel_shows_the_no_valid_kit_and_expiry_notice_to_super_admins_only(): void
    {
        $owner = $this->superAdmin();
        $this->actingAs($owner)->get('/admin')->assertOk()->assertSee('You hold no valid recovery kit');

        $this->kitFor($owner);
        $this->actingAs($owner->fresh())->get('/admin')->assertOk()->assertDontSee('You hold no valid recovery kit')->assertDontSee('recovery kit expires');

        $this->travel(RecoveryPolicy::KIT_LIFETIME_DAYS - 3)->days();
        $this->assertStringContainsString('expires on', (string) app(RecoveryCredentials::class)->adminNotice($owner->fresh()));
        $this->travelBack();

        $member = \App\Models\User::factory()->create();
        $this->assertNull(app(RecoveryCredentials::class)->adminNotice($member));
    }
}
