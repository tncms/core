<?php

declare(strict_types=1);

namespace Tests\Feature\Security\A;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\Identity\IdentityCutoverGate;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityPreflight;

/**
 * Trusted CLI bootstrap/recovery. No HTTP route.
 */
final class SecurityCommandsTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    protected function tearDown(): void
    {
        @unlink(storage_path(IdentityCutoverGate::APPROVAL_FILE));
        @unlink(storage_path('app/security/identity-preflight.json'));
        parent::tearDown();
    }

    public function test_preflight_prints_the_fingerprint_and_writes_a_masked_report(): void
    {
        $this->userWithRole('super-admin', ['email' => 'owner.person@example.test']);
        $fingerprint = (new PrivilegedIdentityPreflight)->run()['fingerprint'];

        $this->artisan('cms:security:preflight')->expectsOutputToContain($fingerprint)->assertSuccessful();

        $file = (string) file_get_contents(storage_path('app/security/identity-preflight.json'));
        $this->assertStringNotContainsString('owner.person@', $file);
    }

    public function test_approve_refuses_after_the_cutover(): void
    {
        $this->userWithRole('super-admin');

        $this->artisan('cms:security:approve-identities', ['fingerprint' => (new PrivilegedIdentityPreflight)->run()['fingerprint']])->assertFailed();
        $this->assertFileDoesNotExist(storage_path(IdentityCutoverGate::APPROVAL_FILE));
    }

    public function test_grant_requires_ownership_confirmation(): void
    {
        $this->userWithRole('super-admin');
        $editor = $this->userWithRole('editor');

        $this->artisan('cms:security:grant-super-admin', ['--id' => $editor->id])->assertFailed();
        $this->assertFalse($this->isSuper($editor));

        $this->artisan('cms:security:grant-super-admin', ['--id' => $editor->id, '--confirm-ownership' => true])->assertSuccessful();
        $this->assertTrue($this->isSuper($editor));
        $this->assertSame('system', DB::table('cms_security_events')->where('action', 'identity.super_admin.grant')->where('outcome', 'succeeded')->value('actor_kind'));
    }

    public function test_grant_by_email_is_canonical_and_unambiguous(): void
    {
        $this->userWithRole('super-admin');
        $editor = $this->userWithRole('editor', ['email' => 'Editor@Example.test']);

        $this->artisan('cms:security:grant-super-admin', ['--email' => 'editor@example.test', '--confirm-ownership' => true])->assertSuccessful();
        $this->assertTrue($this->isSuper($editor));

        $this->artisan('cms:security:grant-super-admin', ['--email' => 'nobody@example.test', '--confirm-ownership' => true])->assertFailed();
    }

    public function test_revoke_never_removes_the_last_super_admin(): void
    {
        $owner = $this->userWithRole('super-admin');

        $this->artisan('cms:security:revoke-super-admin', ['--id' => $owner->id])->assertFailed();
        $this->assertTrue($this->isSuper($owner));
    }

    public function test_create_super_admin_reads_the_password_interactively(): void
    {
        $this->artisan('cms:security:create-super-admin', ['--name' => 'Owner', '--email' => 'new.owner@example.test'])
            ->expectsQuestion('Password (min. 12 characters)', 'long-password-123')
            ->expectsQuestion('Repeat password', 'long-password-123')
            ->assertSuccessful();

        $user = User::query()->where('email', 'new.owner@example.test')->firstOrFail();
        $this->assertTrue($this->isSuper($user));
    }

    public function test_create_super_admin_refuses_an_existing_canonical_identity(): void
    {
        User::factory()->create(['email' => 'Taken@Example.test']);

        $this->artisan('cms:security:create-super-admin', ['--name' => 'Owner', '--email' => 'taken@example.test'])->assertFailed();
    }

    public function test_recover_restores_the_protected_role_without_granting_it(): void
    {
        $user = User::factory()->create();
        DB::table('cms_role_user')->delete();
        DB::table('cms_role_permissions')->whereIn('role_id', DB::table('cms_roles')->where('slug', 'super-admin')->pluck('id'))->delete();
        DB::table('cms_roles')->where('slug', 'super-admin')->delete();
        app('cms.permission')->flushResolutionCache();
        $this->assertFalse(app('cms.permission')->rbacAvailable());

        $this->artisan('cms:security:recover')->assertSuccessful();

        $this->assertTrue(DB::table('cms_roles')->where('slug', 'super-admin')->exists());
        $this->assertSame(0, DB::table('cms_role_user')->count());
        $this->assertFalse($this->isSuper($user));
    }

    public function test_revoke_sessions_raises_the_revision(): void
    {
        $user = User::factory()->create();

        $this->artisan('cms:security:revoke-sessions', ['--user' => $user->id])->assertSuccessful();

        $this->assertSame(1, (int) $user->fresh()->security_revision);
    }

    public function test_change_email_resolves_a_conflict_with_confirmation(): void
    {
        $user = User::factory()->create(['email' => 'old@example.test', 'email_verified_at' => now()]);

        $this->artisan('cms:security:change-email', ['--id' => $user->id, '--email' => 'new@example.test'])->assertFailed();
        $this->artisan('cms:security:change-email', ['--id' => $user->id, '--email' => 'new@example.test', '--confirm' => true])->assertSuccessful();

        $this->assertSame('new@example.test', $user->fresh()->email);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_no_http_recovery_endpoint_exists(): void
    {
        $uris = collect(app('router')->getRoutes()->getRoutes())->map(fn ($r) => $r->uri())->filter(fn ($u) => str_contains($u, 'security/recover') || str_contains($u, 'approve-identities'));

        $this->assertTrue($uris->isEmpty());
    }
}
