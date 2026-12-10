<?php

declare(strict_types=1);

namespace Tests\Feature\Security\D;

use App\Filament\Admin\Pages\InstalledPluginsPage;
use App\Filament\Admin\Pages\MailSettingsPage;
use App\Filament\Admin\Resources\RoleResource\Pages\EditRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\RecentAuthentication;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityAudit;

/**
 * Audit integrity:
 * denials are durable and recorded at page refusals, trusted CLI grants are
 * audited, recent authentication ends with authority changes, and a stale
 * component cannot mutate after its actor lost authority.
 */
final class AuditIntegrityTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    /** @return list<string> */
    private function denials(string $action): array
    {
        return DB::table('cms_security_events')->where('action', $action)->where('outcome', 'denied')->pluck('reason_code')->map(fn ($r) => (string) $r)->all();
    }

    public function test_a_denial_recorded_inside_a_rolled_back_transaction_survives(): void
    {
        try {
            DB::transaction(function (): void {
                DB::transaction(function (): void {
                    app(SecurityAudit::class)->recordDenial('probe.nested', SecurityActor::guest(), null, null, 'probe');

                    throw new \RuntimeException('inner rollback');
                });
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(['probe'], $this->denials('probe.nested'), 'exactly one durable row');
    }

    public function test_a_denial_from_a_released_savepoint_survives_the_outer_rollback(): void
    {
        try {
            DB::transaction(function (): void {
                DB::transaction(fn () => app(SecurityAudit::class)->recordDenial('probe.released', SecurityActor::guest(), null, null, 'probe'));

                throw new \RuntimeException('outer rollback after the savepoint was released');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(['probe'], $this->denials('probe.released'));
    }

    public function test_a_rolled_back_sibling_savepoint_does_not_duplicate_a_denial(): void
    {
        DB::transaction(function (): void {
            DB::transaction(fn () => app(SecurityAudit::class)->recordDenial('probe.sibling', SecurityActor::guest(), null, null, 'probe'));

            try {
                DB::transaction(fn () => throw new \RuntimeException('sibling'));
            } catch (\RuntimeException) {
            }
        });

        $this->assertSame(['probe'], $this->denials('probe.sibling'));
    }

    public function test_a_denial_inside_a_committed_transaction_is_recorded_once(): void
    {
        DB::transaction(fn () => app(SecurityAudit::class)->recordDenial('probe.commit', SecurityActor::guest(), null, null, 'probe'));

        $this->assertSame(['probe'], $this->denials('probe.commit'));
    }

    public function test_repeated_denials_stay_bounded(): void
    {
        for ($i = 0; $i < 25; $i++) {
            app(SecurityAudit::class)->recordDenial('probe.flood', SecurityActor::guest(), 'role', 7, 'probe');
        }

        $this->assertCount(1, $this->denials('probe.flood'));
    }

    public function test_page_level_lifecycle_and_mail_refusals_are_audited(): void
    {
        $admin = $this->userWithRole('admin');
        $this->reauth($admin);
        Livewire::test(InstalledPluginsPage::class)->call('activate', 'hello-world');
        $this->assertSame(['page_not_super_admin'], $this->denials('plugin.activate'));

        $sa = $this->userWithRole('super-admin');
        $this->actingAs($sa);
        $this->app['session.store']->start();
        RecentAuthentication::forget();
        Livewire::test(MailSettingsPage::class)
            ->set('data.mailer', 'log')
            ->set('data.from_address', 'noreply@example.test')
            ->call('save');
        $this->assertContains('reauth_required', $this->denials('settings.mail.update'));
    }

    public function test_the_content_ownership_adopter_cli_grant_is_audited_and_ends_other_sessions(): void
    {
        $editor = $this->userWithRole('editor');
        $before = (int) $editor->fresh()->security_revision;

        $this->artisan('cms:content-ownership:adopters', ['action' => 'grant', 'user' => (string) $editor->id])->assertSuccessful();
        $this->artisan('cms:content-ownership:adopters', ['action' => 'grant', 'user' => (string) $editor->id])->assertSuccessful();
        $this->artisan('cms:content-ownership:adopters', ['action' => 'revoke', 'user' => (string) $editor->id])->assertSuccessful();

        $rows = DB::table('cms_security_events')->where('target_type', 'user')->where('target_id', $editor->id)->orderBy('id')->get();
        $this->assertSame(['identity.roles.grant', 'identity.roles.revoke'], $rows->pluck('action')->all(), 'no row for the idempotent re-grant');
        $this->assertSame(['system'], $rows->pluck('actor_kind')->unique()->values()->all());
        $this->assertSame($before + 2, (int) $editor->fresh()->security_revision);
    }

    public function test_recent_authentication_ends_when_the_actor_loses_or_changes_authority(): void
    {
        $sa = $this->userWithRole('super-admin');
        $this->reauth($sa);
        $this->assertTrue(RecentAuthentication::isValidFor($sa));

        // A role definition change of a role the actor holds bumps its revision.
        $members = $this->customRole('members', ['media.view_own']);
        $members->users()->attach($sa->id);
        app(\TheNguyen\CMS\Security\Rbac\RoleDefinitionService::class)->update($members, [], ['media.view_own', 'media.upload_own'], false, $sa);

        $this->assertFalse(RecentAuthentication::isValidFor($sa->fresh()));
    }

    public function test_recent_authentication_is_not_restored_by_client_state(): void
    {
        $sa = $this->userWithRole('super-admin');
        $this->actingAs($sa);
        $this->app['session.store']->start();

        // A forged proof for another session id, or an expired one, is not valid.
        $this->app['session.store']->put(RecentAuthentication::SESSION_KEY, ['user_id' => (string) $sa->id, 'session_id' => 'forged', 'at' => now()->getTimestamp(), 'revision' => 0]);
        $this->assertFalse(RecentAuthentication::isValidFor($sa));

        RecentAuthentication::confirm($sa);
        $this->travel(16)->minutes();
        $this->assertFalse(RecentAuthentication::isValidFor($sa));
    }

    public function test_a_component_opened_before_demotion_cannot_mutate(): void
    {
        $sa = $this->userWithRole('super-admin');
        $role = $this->customRole('members', ['media.view_own']);
        $this->reauth($sa);

        $component = Livewire::test(EditRole::class, ['record' => $role->getRouteKey()]);
        $component->assertOk();

        // Another Super Administrator demotes $sa in an independent request. (The
        // revision bump that would also end this session is covered by
        // AuthorizationInvalidationTest; here the authority re-check alone must hold.)
        // It stays an Administrator, so the panel still admits it; the resource
        // re-authorizes the update request (SA only) and answers 403 before the
        // component runs, which the Livewire test client cannot parse as a
        // snapshot. The HTTP status itself is verified in the browser gate.
        DB::table('cms_role_user')->where('user_id', $sa->id)->delete();
        DB::table('cms_role_user')->insert(['role_id' => $this->roleId('admin'), 'user_id' => $sa->id, 'created_at' => now(), 'updated_at' => now()]);
        app('cms.permission')->flushResolutionCache();

        $refused = false;

        try {
            $component->set('data.name', 'Renamed')->call('save');
        } catch (\InvalidArgumentException $e) {
            // The update request was answered without a component snapshot (403).
            $refused = str_contains($e->getMessage(), 'snapshot');
        }

        $this->assertTrue($refused || $component->errors()->isNotEmpty(), 'the stale component was refused');
        $this->assertSame('Members', $role->fresh()->name);
        $this->assertSame(0, DB::table('cms_security_events')->where('action', 'rbac.role.update')->where('outcome', 'succeeded')->count());

        // The authority itself refuses the stale in-memory actor model.
        $this->expectException(\TheNguyen\CMS\Security\SecurityInvariantViolation::class);
        app(\TheNguyen\CMS\Security\Rbac\RoleDefinitionService::class)->update($role, ['name' => 'Renamed'], ['media.view_own'], false, $sa);
    }

    public function test_legitimate_administration_continues_after_unrelated_authority_changes(): void
    {
        $sa = $this->userWithRole('super-admin');
        $bystander = $this->userWithRole('editor');
        $this->reauth($sa);

        $members = $this->customRole('members', ['media.view_own']);
        $members->users()->attach($bystander->id);
        app(\TheNguyen\CMS\Security\Rbac\RoleDefinitionService::class)->update($members, [], ['media.view_own', 'media.upload_own'], false, $sa);

        // The acting Super Administrator is unaffected and keeps its recent authentication.
        $this->assertTrue(RecentAuthentication::isValidFor($sa->fresh()));
        $this->assertTrue(app('cms.permission')->isSuperAdmin($sa->fresh()));
        $this->assertSame(1, (int) $bystander->fresh()->security_revision);
    }
}
