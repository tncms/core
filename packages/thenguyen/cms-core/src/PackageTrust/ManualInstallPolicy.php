<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * Maps a {@see PackageTrustResult} to a manual-install outcome.
 * Pure: no I/O, no crypto.
 *
 *   TRUSTED_SIGNED            → ALLOW
 *   TRUSTED_TEST              → ALLOW in TEST only, otherwise DENY
 *   UNSIGNED / UNKNOWN_SIGNER → REQUIRE_OVERRIDE (Super Admin) / ALLOW when that
 *                               Super Admin confirmed THESE exact bytes / else DENY
 *   INVALID / REVOKED / ROLLBACK → DENY, never overridable
 */
final class ManualInstallPolicy
{
    /**
     * @param  string|null  $confirmedSha256  sha256 the Super Admin confirmed for this attempt (null = no override)
     * @param  bool  $actorMayOverride  the current actor is a Super Admin
     */
    public function decide(PackageTrustMode $mode, PackageTrustResult $result, ?string $confirmedSha256 = null, bool $actorMayOverride = false): ManualInstallDecision
    {
        if (! $mode->isActive()) {
            // LEGACY never consults a trust result; never call this to label a package.
            return new ManualInstallDecision(ManualInstallOutcome::Allow, $mode, 'legacy_unenforced');
        }

        $deny = fn (string $reason): ManualInstallDecision => new ManualInstallDecision(ManualInstallOutcome::Deny, $mode, $reason, $result);

        return match ($result->classification) {
            TrustClassification::TrustedSigned => new ManualInstallDecision(ManualInstallOutcome::Allow, $mode, 'trusted', $result),
            TrustClassification::TrustedTest => $mode === PackageTrustMode::Test
                ? new ManualInstallDecision(ManualInstallOutcome::Allow, $mode, 'trusted_test', $result)
                : $deny('trusted_test_not_permitted'),
            TrustClassification::Unsigned, TrustClassification::UnknownSigner => $this->overridable($mode, $result, $confirmedSha256, $actorMayOverride),
            TrustClassification::Invalid, TrustClassification::Revoked, TrustClassification::Rollback => $deny($result->reason),
        };
    }

    private function overridable(PackageTrustMode $mode, PackageTrustResult $result, ?string $confirmed, bool $actorMayOverride): ManualInstallDecision
    {
        if (! $actorMayOverride) {
            return new ManualInstallDecision(ManualInstallOutcome::Deny, $mode, 'override_requires_super_admin', $result);
        }
        if ($confirmed !== null && $result->sha256 !== null && hash_equals($result->sha256, strtolower($confirmed))) {
            return new ManualInstallDecision(ManualInstallOutcome::Allow, $mode, 'override_accepted', $result, overridden: true);
        }

        return new ManualInstallDecision(ManualInstallOutcome::RequireOverride, $mode, 'override_required', $result);
    }
}
