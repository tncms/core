<?php

declare(strict_types=1);

namespace Tests\Feature\Security\A;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\Identity\IdentityCutoverGate;
use TheNguyen\CMS\Security\Identity\IdentityLookup;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityPreflight;
use TheNguyen\CMS\Security\Identity\SecurityUpgradeBlocked;

/**
 * Legacy upgrade preflight, trusted approval, and the
 * cutover migration gates (24 G-0B/G-1/G-2, amended by 28; G-3 runtime).
 *
 * The "legacy" state is produced by reverting the cutover migration, which is
 * the schema of a `.41` installation.
 */
final class IdentityCutoverGateTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    private const MIGRATION = 'packages/thenguyen/cms-core/database/migrations/2026_12_01_000004_security_identity_cutover.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        $this->removeApprovalFile();
    }

    protected function tearDown(): void
    {
        $this->removeApprovalFile();
        parent::tearDown();
    }

    private function removeApprovalFile(): void
    {
        @unlink(storage_path(IdentityCutoverGate::APPROVAL_FILE));
        config(['cms.security.identity_approval' => null]);
    }

    private function migration(): object
    {
        return require base_path(self::MIGRATION);
    }

    private function revertToLegacy(): void
    {
        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('users', IdentityLookup::COLUMN));
    }

    private function cutover(): void
    {
        $this->migration()->up();
    }

    private function fingerprint(): string
    {
        return (new PrivilegedIdentityPreflight)->run()['fingerprint'];
    }

    private function assertBlocked(string $reason): void
    {
        try {
            $this->cutover();
            $this->fail('cutover was not blocked');
        } catch (SecurityUpgradeBlocked $e) {
            $this->assertContains($reason, $e->reasons);
            $this->assertStringContainsString(IdentityCutoverGate::BLOCKED, $e->getMessage());
            $this->assertStringNotContainsString(IdentityCutoverGate::FAILED_RESTORED, $e->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('users', IdentityLookup::COLUMN), 'schema unchanged on refusal');
    }

    public function test_fresh_installation_needs_no_approval(): void
    {
        $this->revertToLegacy();
        $before = DB::table('cms_security_events')->where('action', 'identity.cutover')->count();
        $this->cutover();

        $this->assertTrue(Schema::hasColumn('users', IdentityLookup::COLUMN));
        $this->assertSame($before + 1, DB::table('cms_security_events')->where('action', 'identity.cutover')->count());
        $this->assertSame(0, DB::table('cms_security_events')->where('action', PrivilegedIdentityPreflight::CONSUMED_ACTION)->count());
    }

    public function test_populated_legacy_site_is_blocked_without_approval_and_denies_at_runtime(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->revertToLegacy();

        $this->assertBlocked('operator_approval_required');

        // G-3: the new source never authorizes before the cutover is applied.
        app('cms.permission')->flushResolutionCache();
        $this->assertFalse(app('cms.permission')->isSuperAdmin($owner));
        $this->assertFalse(app('cms.permission')->userCan($owner, 'admin.access'));
    }

    public function test_matching_approval_applies_the_cutover_and_is_consumed(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->revertToLegacy();
        IdentityCutoverGate::writeApprovalFile($this->fingerprint());

        $this->cutover();

        $this->assertTrue(Schema::hasColumn('users', IdentityLookup::COLUMN));
        $this->assertSame(1, DB::table('cms_security_events')->where('action', PrivilegedIdentityPreflight::CONSUMED_ACTION)->count());
        app('cms.permission')->flushResolutionCache();
        $this->assertTrue(app('cms.permission')->isSuperAdmin($owner));
    }

    public function test_approval_replay_is_rejected(): void
    {
        $this->userWithRole('super-admin');
        $this->revertToLegacy();
        $approval = $this->fingerprint();
        config(['cms.security.identity_approval' => $approval]);
        $this->cutover();

        // The same approval presented again (e.g. left in .env) does not match a
        // later cutover attempt: consumption is part of the fingerprint.
        $this->revertToLegacy();
        $this->assertNotSame($approval, $this->fingerprint());
        $this->assertBlocked('operator_approval_stale_or_mismatched');
    }

    public function test_a_login_after_approval_does_not_make_it_stale(): void
    {
        // A-R1 (WU-A02): a login writes frontend_last_login_at and updated_at; the
        // Super Admin must log in to reach the web updater after the approval.
        $owner = $this->userWithRole('super-admin');
        $this->revertToLegacy();
        config(['cms.security.identity_approval' => $this->fingerprint()]);
        DB::table('users')->where('id', $owner->id)->update(['frontend_last_login_at' => now()->addMinute(), 'updated_at' => now()->addMinute()]);

        $this->cutover();

        $this->assertTrue(Schema::hasColumn('users', IdentityLookup::COLUMN));
    }

    public function test_profile_and_session_metadata_changes_after_approval_do_not_make_it_stale(): void
    {
        // OQ-A-R1-01: only authority-affecting identity state is fingerprinted.
        // Sign-in is by e-mail only, so the username is profile metadata.
        $owner = $this->userWithRole('super-admin');
        $this->revertToLegacy();
        config(['cms.security.identity_approval' => $this->fingerprint()]);
        DB::table('users')->where('id', $owner->id)->update([
            'name' => 'Renamed Owner',
            'username' => 'renamed-owner',
            'phone' => '+10000000000',
            'bio' => 'changed',
            'timezone' => 'Asia/Ho_Chi_Minh',
            'admin_locale' => 'vi',
            'frontend_locale' => 'vi',
            'remember_token' => str_repeat('r', 60),
            'frontend_session_version' => 7,
            'frontend_last_login_at' => now()->addMinute(),
            'updated_at' => now()->addMinute(),
        ]);

        $this->cutover();

        $this->assertTrue(Schema::hasColumn('users', IdentityLookup::COLUMN));
    }

    public function test_canonical_e_mail_change_of_a_holder_after_approval_makes_it_stale(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->revertToLegacy();
        config(['cms.security.identity_approval' => $this->fingerprint()]);
        DB::table('users')->where('id', $owner->id)->update(['email' => 'moved-owner@example.test']);

        $this->assertBlocked('operator_approval_stale_or_mismatched');
    }

    public function test_role_holder_removal_after_approval_makes_it_stale(): void
    {
        $this->userWithRole('super-admin');
        $second = $this->userWithRole('super-admin');
        $this->revertToLegacy();
        config(['cms.security.identity_approval' => $this->fingerprint()]);
        DB::table('cms_role_user')->where('user_id', $second->id)->delete();

        $this->assertBlocked('operator_approval_stale_or_mismatched');
    }

    public function test_role_re_grant_after_approval_makes_it_stale(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->revertToLegacy();
        config(['cms.security.identity_approval' => $this->fingerprint()]);
        $role = $this->roleId('super-admin');
        DB::table('cms_role_user')->where('user_id', $owner->id)->delete();
        DB::table('cms_role_user')->insert(['role_id' => $role, 'user_id' => $owner->id, 'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute()]);

        $this->assertBlocked('operator_approval_stale_or_mismatched');
    }

    public function test_e_mail_verification_change_after_approval_makes_it_stale(): void
    {
        $owner = $this->userWithRole('super-admin', ['email_verified_at' => null]);
        $this->revertToLegacy();
        config(['cms.security.identity_approval' => $this->fingerprint()]);
        DB::table('users')->where('id', $owner->id)->update(['email_verified_at' => now()]);

        $this->assertBlocked('operator_approval_stale_or_mismatched');
    }

    public function test_identity_change_after_approval_makes_it_stale(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->revertToLegacy();
        config(['cms.security.identity_approval' => $this->fingerprint()]);

        DB::table('users')->where('id', $owner->id)->update(['password' => bcrypt('changed-after-review')]);

        $this->assertBlocked('operator_approval_stale_or_mismatched');
    }

    public function test_new_role_holder_after_approval_makes_it_stale(): void
    {
        $this->userWithRole('super-admin');
        $this->revertToLegacy();
        config(['cms.security.identity_approval' => $this->fingerprint()]);

        $this->userWithRole('super-admin');

        $this->assertBlocked('operator_approval_stale_or_mismatched');
    }

    public function test_arbitrary_approval_value_is_rejected(): void
    {
        $this->userWithRole('super-admin');
        $this->revertToLegacy();
        config(['cms.security.identity_approval' => 'TNSEC1-0000000000000000000000000000000000000000']);

        $this->assertBlocked('operator_approval_stale_or_mismatched');
    }

    public function test_canonical_collision_blocks_even_with_matching_approval(): void
    {
        $this->userWithRole('super-admin');
        $this->revertToLegacy();
        User::factory()->create(['email' => 'Twin@Example.test']);

        if (DB::connection()->getDriverName() !== 'sqlite') {
            // MySQL/MariaDB: the legacy case-insensitive `users_email_unique` already
            // rejects the twin, so a canonical collision cannot exist on these servers.
            $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
            User::factory()->create(['email' => 'twin@example.test']);

            return;
        }

        User::factory()->create(['email' => 'twin@example.test']);
        config(['cms.security.identity_approval' => $this->fingerprint()]);

        $this->assertBlocked('canonical_email_collision');
    }

    public function test_non_ascii_identity_blocks(): void
    {
        $this->userWithRole('super-admin');
        $this->revertToLegacy();
        User::factory()->create(['email' => 'müller@example.test']);
        config(['cms.security.identity_approval' => $this->fingerprint()]);

        $this->assertBlocked('non_ascii_identity_email');
    }

    public function test_no_recoverable_super_admin_blocks(): void
    {
        $this->userWithRole('editor');
        $this->revertToLegacy();
        config(['cms.security.identity_approval' => $this->fingerprint()]);

        $this->assertBlocked('no_recoverable_super_admin');
    }

    public function test_email_only_legacy_identity_is_reported_but_never_promoted(): void
    {
        $this->userWithRole('super-admin');
        $legacy = User::factory()->create(['email' => 'legacy@example.test']);
        config(['cms.super_admin_emails' => ['legacy@example.test', 'gone@example.test']]);
        $this->revertToLegacy();

        $report = (new PrivilegedIdentityPreflight)->run();
        $this->assertSame([['id' => $legacy->id, 'email' => 'legacy@example.test']], $report['email_only']);
        $this->assertSame(1, $report['missing_configured']);

        config(['cms.security.identity_approval' => $report['fingerprint']]);
        $this->cutover();

        app('cms.permission')->flushResolutionCache();
        $this->assertFalse(app('cms.permission')->isSuperAdmin($legacy->fresh()));
    }

    public function test_cutover_removes_orphan_role_rows(): void
    {
        $this->userWithRole('super-admin');
        $this->revertToLegacy();
        DB::table('cms_role_user')->insert(['role_id' => $this->roleId('super-admin'), 'user_id' => 999999, 'created_at' => now(), 'updated_at' => now()]);
        config(['cms.security.identity_approval' => $this->fingerprint()]);

        $this->cutover();

        $this->assertSame(0, DB::table('cms_role_user')->where('user_id', 999999)->count());
    }

    public function test_orphan_privileged_role_row_is_not_a_recoverable_super_admin(): void
    {
        // A legacy site whose only super-admin role row belongs to a
        // deleted account has no recoverable owner; the cutover must refuse.
        $this->userWithRole('editor');
        $this->revertToLegacy();
        DB::table('cms_role_user')->insert(['role_id' => $this->roleId('super-admin'), 'user_id' => 999999, 'created_at' => now(), 'updated_at' => now()]);
        config(['cms.security.identity_approval' => $this->fingerprint()]);

        $this->assertBlocked('no_recoverable_super_admin');
        $this->assertSame(1, DB::table('cms_role_user')->where('user_id', 999999)->count(), 'data unchanged on refusal');
    }

    /**
     * MySQL/MariaDB commit implicitly on the cutover DDL. Inside a test that ends
     * the RefreshDatabase wrapping transaction, so the migration's own transaction
     * becomes a savepoint of a transaction that no longer exists and its rollback
     * cannot be observed. On those engines the same atomicity is proven against a
     * real database by the A-R1 MySQL 8.4 upgrade rehearsal (steps R11 and R12).
     */
    private function requireTransactionalDdl(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('DDL ends the RefreshDatabase transaction on this engine; see the A-R1 rehearsal R11/R12');
        }
    }

    public function test_audit_failure_in_the_cutover_leaves_no_unaudited_change_and_can_be_rerun(): void
    {
        $this->requireTransactionalDdl();
        // A-R1: the orphan removal and the consumption/cutover audit records commit
        // together; a failure of the second audit insert keeps all three undone.
        $this->userWithRole('super-admin');
        $this->revertToLegacy();
        DB::table('cms_role_user')->insert(['role_id' => $this->roleId('super-admin'), 'user_id' => 999999, 'created_at' => now(), 'updated_at' => now()]);
        config(['cms.security.identity_approval' => $this->fingerprint()]);
        // The install-time (fresh) cutover of this test database already left one record.
        $events = fn (): int => DB::table('cms_security_events')->whereIn('action', ['identity.approval.consumed', 'identity.cutover'])->count();
        $before = $events();

        $fail = true;
        DB::connection()->beforeExecuting(static function (string $query, array $bindings) use (&$fail): void {
            if ($fail && str_starts_with(ltrim($query), 'insert') && str_contains($query, 'cms_security_events') && in_array('identity.cutover', $bindings, true)) {
                throw new \RuntimeException('simulated audit storage failure');
            }
        });

        try {
            $this->cutover();
            $this->fail('cutover reported success without its audit record');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        }

        $this->assertSame(1, DB::table('cms_role_user')->where('user_id', 999999)->count(), 'orphan removal rolled back');
        $this->assertSame($before, $events(), 'no partial audit');

        $fail = false;
        $this->cutover();

        $this->assertSame(0, DB::table('cms_role_user')->where('user_id', 999999)->count());
        $this->assertSame($before + 2, $events(), 'consumption and cutover recorded once');
        $event = DB::table('cms_security_events')->where('action', 'identity.cutover')->orderByDesc('id')->first();
        $this->assertNotNull($event);
        $this->assertStringContainsString('"orphan_role_rows_removed":1', (string) $event->after_state);
    }

    public function test_column_without_its_unique_index_is_not_an_applied_cutover_and_a_rerun_builds_the_index(): void
    {
        // A-R1 (review F1): on MySQL/MariaDB the column commits before the index; a
        // failed index build must neither count as applied nor be skipped on re-run.
        $this->userWithRole('super-admin');
        $this->revertToLegacy();
        Schema::table('users', function (\Illuminate\Database\Schema\Blueprint $table): void {
            $table->string(IdentityLookup::COLUMN)->nullable()->virtualAs('LOWER(email)');
        });
        IdentityLookup::flushSchemaCache();

        $this->assertFalse(IdentityLookup::cutoverApplied(), 'column alone is not an applied cutover');
        app('cms.permission')->flushResolutionCache();

        config(['cms.security.identity_approval' => $this->fingerprint()]);
        $this->cutover();

        $this->assertTrue(Schema::hasIndex('users', IdentityLookup::UNIQUE_INDEX, 'unique'));
        IdentityLookup::flushSchemaCache();
        $this->assertTrue(IdentityLookup::cutoverApplied());
    }

    public function test_refusal_after_the_ddl_consumes_nothing_and_changes_no_data(): void
    {
        $this->requireTransactionalDdl();
        // A-R1 (review F2): the effective-Super-Admin check runs inside the same
        // transaction as the orphan removal and the consumption audit.
        $this->userWithRole('super-admin');
        $this->revertToLegacy();
        DB::table('cms_role_user')->insert(['role_id' => $this->roleId('super-admin'), 'user_id' => 999999, 'created_at' => now(), 'updated_at' => now()]);
        config(['cms.security.identity_approval' => $this->fingerprint()]);
        $consumed = fn (): int => DB::table('cms_security_events')->where('action', 'identity.approval.consumed')->count();
        $before = $consumed();

        // The last real holder disappears after the gate passed (simulated by a
        // statement hook on the orphan removal, inside the cutover transaction).
        $done = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$done): void {
            if (! $done && str_starts_with(ltrim($query), 'delete') && str_contains($query, 'cms_role_user')) {
                $done = true;
                DB::table('cms_role_user')->where('user_id', '!=', 999999)->delete();
            }
        });

        try {
            $this->cutover();
            $this->fail('cutover succeeded without an effective Super Admin');
        } catch (SecurityUpgradeBlocked $e) {
            $this->assertContains('no_effective_super_admin_after_cutover', $e->reasons);
        }

        $this->assertSame($before, $consumed(), 'approval not consumed');
        $this->assertSame(1, DB::table('cms_role_user')->where('user_id', 999999)->count(), 'orphan removal rolled back');
    }

    public function test_masked_report_hides_addresses(): void
    {
        $this->userWithRole('super-admin', ['email' => 'owner.person@example.test']);
        $masked = PrivilegedIdentityPreflight::masked((new PrivilegedIdentityPreflight)->run());

        $this->assertStringNotContainsString('owner.person@', (string) json_encode($masked));
        $this->assertSame('ow***@example.test', $masked['role_holders'][0]['email']);
    }
}
