<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands\Security;

use Illuminate\Console\Command;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityService;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Security\SystemContext;

/**
 * Trusted recovery: remove the protected role from one account (never the last
 * effective Super Admin). Use after a suspected compromise.
 */
final class RevokeSuperAdminCommand extends Command
{
    use ResolvesIdentityTarget;

    protected $signature = 'cms:security:revoke-super-admin {--id=} {--email=}';

    protected $description = 'Remove the Super Administrator role from one account (trusted operator recovery).';

    public function handle(PrivilegedIdentityService $identities): int
    {
        $target = $this->resolveTarget();

        if ($target === null) {
            return self::FAILURE;
        }

        try {
            $identities->revokeSuperAdmin($target, SystemContext::console($this->getName() ?? 'cms:security:revoke-super-admin'), 'cli_revoke');
        } catch (SecurityInvariantViolation $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Account #'.$target->getKey().' no longer holds the Super Administrator role; its sessions are invalidated.');

        return self::SUCCESS;
    }
}
