<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands\Security;

use Illuminate\Console\Command;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityService;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Security\SystemContext;

/**
 * Trusted recovery: grant the protected role to ONE explicitly identified account
 * after the operator confirmed its ownership out of band.
 */
final class GrantSuperAdminCommand extends Command
{
    use ResolvesIdentityTarget;

    protected $signature = 'cms:security:grant-super-admin {--id=} {--email=} {--confirm-ownership : You verified who controls this account}';

    protected $description = 'Grant the Super Administrator role to one account (trusted operator recovery).';

    public function handle(PrivilegedIdentityService $identities): int
    {
        if (! $this->option('confirm-ownership')) {
            $this->error('Refused: confirm you verified the account owner with --confirm-ownership.');

            return self::FAILURE;
        }

        $target = $this->resolveTarget();

        if ($target === null) {
            return self::FAILURE;
        }

        try {
            $identities->grantSuperAdmin($target, SystemContext::console($this->getName() ?? 'cms:security:grant-super-admin'), 'cli_confirmed_ownership');
        } catch (SecurityInvariantViolation $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Account #'.$target->getKey().' now holds the Super Administrator role.');

        return self::SUCCESS;
    }
}
