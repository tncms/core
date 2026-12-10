<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Identity;

use RuntimeException;

/**
 * The identity cutover was refused before any schema change. Inside the Core web
 * updater this failure makes the updater restore the previous release, which is
 * still VULNERABLE: the outcome is reported as
 * {@see IdentityCutoverGate::FAILED_RESTORED}, never as a successful upgrade.
 */
final class SecurityUpgradeBlocked extends RuntimeException
{
    /**
     * @param  list<string>  $reasons
     */
    private function __construct(public readonly array $reasons, public readonly string $fingerprint, string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param  list<string>  $reasons
     */
    public static function because(array $reasons, string $fingerprint): self
    {
        // The fingerprint comes first: old updaters cut the message they show at 300 characters, and an
        // operator without a shell approves by writing exactly this value to the approval file.
        return new self($reasons, $fingerprint, sprintf(
            '%s (fingerprint %s): security identity cutover blocked (%s). The security patch was NOT applied; '
            .'if this ran inside the Core updater the previous, vulnerable release is restored. '
            .'Review the privileged accounts, resolve the listed blockers, then approve by writing the fingerprint to storage/%s '
            .'(no shell needed), or review with `php artisan cms:security:preflight` '
            .'(tools/security/tncms-security-preflight.php for a site still on the old release) '
            .'and approve with `php artisan cms:security:approve-identities %s`.',
            IdentityCutoverGate::FAILED_RESTORED,
            $fingerprint,
            implode(', ', $reasons),
            IdentityCutoverGate::APPROVAL_FILE,
            $fingerprint,
        ));
    }
}
