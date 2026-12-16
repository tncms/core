<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TheNguyen\CMS\Security\Identity\IdentityCutoverGate;
use TheNguyen\CMS\Security\Identity\SecurityUpgradeBlocked;

/**
 * An operator without a shell must read the full fingerprint from the
 * old (.41) updater's failure page, which cuts operator messages at 300 characters.
 */
final class NoShellApprovalMessageTest extends TestCase
{
    #[Test]
    public function the_full_fingerprint_fits_in_what_an_old_updater_shows(): void
    {
        $fingerprint = 'TNSEC1-'.str_repeat('a', 40);
        $worst = ['canonical_collision', 'non_ascii_privileged_identity', 'no_recoverable_super_admin', 'operator_approval_stale_or_mismatched'];
        $message = SecurityUpgradeBlocked::because($worst, $fingerprint)->getMessage();

        $shown = mb_substr($message, 0, 300); // .41 UpgradeManager::safeMessage()
        $this->assertStringStartsWith(IdentityCutoverGate::BLOCKED, $shown);
        // The migration never claims a restore: only the updater reports one, after verifying it.
        $this->assertStringNotContainsString(IdentityCutoverGate::FAILED_RESTORED, $message);
        $this->assertStringNotContainsStringIgnoringCase("is restored", $message);
        $this->assertStringContainsString($fingerprint, $shown);
        $this->assertStringContainsString('storage/'.IdentityCutoverGate::APPROVAL_FILE, $message);
    }
}
