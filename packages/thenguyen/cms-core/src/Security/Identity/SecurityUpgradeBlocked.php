<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Identity;

use RuntimeException;

/**
 * The identity cutover was refused before any schema change.
 *
 * The exception states only what it knows: the cutover migration changed nothing and the security
 * patch is not applied ({@see IdentityCutoverGate::BLOCKED}). It never claims that a previous release or
 * database was restored: a manual `php artisan migrate` restores nothing, and inside the Core updater the
 * updater itself reports whether its rollback was verified ({@see IdentityCutoverGate::FAILED_RESTORED}
 * only then).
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
            '%s (fingerprint %s): security identity cutover blocked (%s). The security patch was NOT applied and this migration changed nothing. '
            .'Review the privileged accounts, resolve the listed blockers, then approve by writing the fingerprint to storage/%s '
            .'(no shell needed), or review with `php artisan cms:security:preflight` '
            .'(tools/security/tncms-security-preflight.php for a site still on the old release) '
            .'and approve with `php artisan cms:security:approve-identities %s`. '
            .'A manual `php artisan migrate` restores nothing: migrations applied before this one stay applied and the site keeps its new files. '
            .'Only the Core updater restores, and it reports separately whether that restore was verified.',
            IdentityCutoverGate::BLOCKED,
            $fingerprint,
            implode(', ', $reasons),
            IdentityCutoverGate::APPROVAL_FILE,
            $fingerprint,
        ));
    }
}
