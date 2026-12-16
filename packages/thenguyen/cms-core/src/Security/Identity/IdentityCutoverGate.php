<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Identity;

use Illuminate\Support\Facades\DB;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityAudit;
use TheNguyen\CMS\Security\SystemContext;

/**
 * The security upgrade gates evaluated by the identity
 * cutover migration (24, as amended by 28):
 *
 *  G-0B  approval revalidation: the operator's approval must equal the fingerprint
 *        of the CURRENT privileged identity state, recomputed now. Missing, stale
 *        or mismatched approval fails closed. Approval sources are server-side
 *        only: the file storage/app/security/identity-approval, or the config value
 *        cms.security.identity_approval (env TN_CMS_SECURITY_IDENTITY_APPROVAL).
 *  G-1   migration invariants: no canonical collisions, no non-ASCII identity
 *        e-mails, at least one recoverable role-based Super Admin.
 *  G-2   post-migration: an effective Super Admin still exists.
 *
 * A fresh installation (no users yet) needs no approval: its owner is created by
 * the installer afterwards. Approval never grants a role. Consumption is recorded
 * in cms_security_events and is part of the fingerprint, so a spent approval can
 * never match again (replay), while a database restore by the updater also
 * restores the "not consumed" state.
 */
final class IdentityCutoverGate
{
    public const APPROVAL_FILE = 'app/security/identity-approval';

    /** Refusal by the migration gate itself: nothing changed, nothing is claimed about a restore. */
    public const BLOCKED = 'SECURITY_UPGRADE_BLOCKED_PATCH_NOT_APPLIED';

    /** Updater outcome only: the cutover was refused AND the updater verified its rollback. */
    public const FAILED_RESTORED = 'SECURITY_UPGRADE_FAILED_VULNERABLE_VERSION_RESTORED';

    /** Updater outcome only: the cutover was refused and the rollback could not be verified. */
    public const FAILED_RECOVERY_REQUIRED = 'SECURITY_UPGRADE_FAILED_RECOVERY_REQUIRED';

    /**
     * @return array<string, mixed> the preflight report the decision was based on
     */
    public function assertReadyForCutover(): array
    {
        $report = (new PrivilegedIdentityPreflight)->run();

        if ($report['fresh']) {
            return $report;
        }

        if ($report['blocking'] !== []) {
            throw SecurityUpgradeBlocked::because($report['blocking'], $report['fingerprint']);
        }

        $approval = self::approvalValue();

        if ($approval === null) {
            throw SecurityUpgradeBlocked::because(['operator_approval_required'], $report['fingerprint']);
        }

        if (! hash_equals($report['fingerprint'], $approval)) {
            throw SecurityUpgradeBlocked::because(['operator_approval_stale_or_mismatched'], $report['fingerprint']);
        }

        return $report;
    }

    /**
     * Record the consumed approval (non-transactional DDL context; the row write
     * itself fails closed).
     *
     * @param  array<string, mixed>  $report
     */
    public function recordConsumed(array $report, SystemContext $context): void
    {
        $audit = app(SecurityAudit::class);

        if (! $report['fresh']) {
            $audit->recordOperation(PrivilegedIdentityPreflight::CONSUMED_ACTION, SecurityAudit::OUTCOME_SUCCEEDED, SecurityActor::system($context), null, null, [
                'fingerprint' => $report['fingerprint'],
                'reviewed_super_admins' => count($report['role_holders']),
                'email_only_reported' => count($report['email_only']),
            ]);
        }

        $audit->recordOperation('identity.cutover', SecurityAudit::OUTCOME_SUCCEEDED, SecurityActor::system($context), null, null, [
            'migration' => PrivilegedIdentityPreflight::MIGRATION_ID,
            'fresh' => $report['fresh'],
            'orphan_role_rows_removed' => (int) ($report['orphan_role_rows_removed'] ?? 0),
        ]);
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function assertEffectiveSuperAdminAfterCutover(array $report): void
    {
        if ($report['fresh']) {
            return;
        }

        $count = (int) DB::table('cms_role_user')
            ->join('cms_roles', 'cms_roles.id', '=', 'cms_role_user.role_id')
            ->join('users', 'users.id', '=', 'cms_role_user.user_id')
            ->where('cms_roles.slug', 'super-admin')
            ->count();

        if ($count < 1) {
            throw SecurityUpgradeBlocked::because(['no_effective_super_admin_after_cutover'], $report['fingerprint']);
        }
    }

    public static function approvalValue(): ?string
    {
        $file = storage_path(self::APPROVAL_FILE);

        if (is_file($file)) {
            $value = trim((string) file_get_contents($file));

            if ($value !== '') {
                return $value;
            }
        }

        $config = config('cms.security.identity_approval');

        return is_string($config) && trim($config) !== '' ? trim($config) : null;
    }

    public static function writeApprovalFile(string $fingerprint): string
    {
        $file = storage_path(self::APPROVAL_FILE);
        $dir = dirname($file);

        if (! is_dir($dir)) {
            mkdir($dir, 0750, true);
        }

        file_put_contents($file, $fingerprint.PHP_EOL);

        return $file;
    }
}
