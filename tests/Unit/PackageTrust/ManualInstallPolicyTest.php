<?php

declare(strict_types=1);

namespace Tests\Unit\PackageTrust;

use PHPUnit\Framework\TestCase;
use TheNguyen\CMS\PackageTrust\ManualInstallOutcome as O;
use TheNguyen\CMS\PackageTrust\ManualInstallPolicy;
use TheNguyen\CMS\PackageTrust\PackageTrustMode as M;
use TheNguyen\CMS\PackageTrust\PackageTrustResult;
use TheNguyen\CMS\PackageTrust\TrustClassification as C;

/**
 * §22 classification → manual-install outcome. TRUSTED_SIGNED here is a
 * deterministic policy fixture, not a production signature (no production root exists).
 */
final class ManualInstallPolicyTest extends TestCase
{
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function test_mapping_for_every_classification_and_mode(): void
    {
        $p = new ManualInstallPolicy;
        $cases = [
            // [classification, reason, mode, superAdmin, confirmed, outcome, policyReason]
            [C::TrustedSigned, 'trusted', M::Enforced, false, null, O::Allow, 'trusted'],
            [C::TrustedSigned, 'trusted', M::Test, false, null, O::Allow, 'trusted'],
            [C::TrustedTest, 'trusted_test', M::Test, false, null, O::Allow, 'trusted_test'],
            [C::TrustedTest, 'trusted_test', M::Enforced, true, self::SHA, O::Deny, 'trusted_test_not_permitted'],
            [C::Unsigned, 'unsigned', M::Enforced, false, self::SHA, O::Deny, 'override_requires_super_admin'],
            [C::Unsigned, 'unsigned', M::Enforced, true, null, O::RequireOverride, 'override_required'],
            [C::Unsigned, 'unsigned', M::Enforced, true, str_repeat('b', 64), O::RequireOverride, 'override_required'],
            [C::Unsigned, 'unsigned', M::Enforced, true, self::SHA, O::Allow, 'override_accepted'],
            [C::UnknownSigner, 'unknown_signer', M::Test, true, strtoupper(self::SHA), O::Allow, 'override_accepted'],
            [C::Invalid, 'signature_invalid', M::Test, true, self::SHA, O::Deny, 'signature_invalid'],
            [C::Invalid, 'trust_store_unavailable', M::Enforced, true, self::SHA, O::Deny, 'trust_store_unavailable'],
            [C::Invalid, 'test_key_rejected', M::Enforced, true, self::SHA, O::Deny, 'test_key_rejected'],
            [C::Revoked, 'revoked_signer', M::Test, true, self::SHA, O::Deny, 'revoked_signer'],
            [C::Rollback, 'rollback_detected', M::Enforced, true, self::SHA, O::Deny, 'rollback_detected'],
        ];
        foreach ($cases as $i => [$class, $reason, $mode, $admin, $confirmed, $outcome, $policyReason]) {
            $result = new PackageTrustResult($class, $reason, 'm', self::SHA, 10);
            $d = $p->decide($mode, $result, $confirmed, $admin);
            $this->assertSame([$outcome, $policyReason], [$d->outcome, $d->reason], "case $i");
            $this->assertSame($result, $d->result, 'the C-3 result is carried unchanged');
            $this->assertSame($outcome === O::Allow && in_array($class, [C::Unsigned, C::UnknownSigner], true), $d->overridden);
        }
    }

    public function test_legacy_never_labels_a_package(): void
    {
        $d = (new ManualInstallPolicy)->decide(M::Legacy, new PackageTrustResult(C::TrustedSigned, 'trusted', 'm', self::SHA, 1));
        $this->assertSame([O::Allow, 'legacy_unenforced', null], [$d->outcome, $d->reason, $d->result]);
    }

    public function test_mode_selection_is_explicit_and_fails_closed(): void
    {
        $this->assertSame(M::Enforced, M::tryFrom('bogus') ?? M::Enforced);
        $this->assertFalse(M::Legacy->isActive());
        $this->assertTrue(M::Test->isActive());
        $this->assertTrue(M::Enforced->isActive());
    }
}
