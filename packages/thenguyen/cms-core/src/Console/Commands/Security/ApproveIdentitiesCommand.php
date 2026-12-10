<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands\Security;

use Illuminate\Console\Command;
use TheNguyen\CMS\Security\Identity\IdentityCutoverGate;
use TheNguyen\CMS\Security\Identity\IdentityLookup;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityPreflight;

/**
 * The infrastructure operator approves the privileged identity set they reviewed.
 * The approval is the fingerprint of the CURRENT state; any later identity change
 * makes it stale, and the cutover migration revalidates it.
 */
final class ApproveIdentitiesCommand extends Command
{
    protected $signature = 'cms:security:approve-identities {fingerprint : The fingerprint printed by cms:security:preflight}';

    protected $description = 'Approve the reviewed privileged identity set for the security identity cutover.';

    public function handle(): int
    {
        if (IdentityLookup::cutoverApplied()) {
            $this->error('The identity cutover is already applied; nothing to approve.');

            return self::FAILURE;
        }

        $report = (new PrivilegedIdentityPreflight)->run();

        if ($report['status'] !== 'ready_for_approval') {
            $this->error('Not approvable: '.($report['blocking'] === [] ? $report['status'] : implode(', ', $report['blocking'])).'. Run cms:security:preflight.');

            return self::FAILURE;
        }

        if (! hash_equals($report['fingerprint'], trim((string) $this->argument('fingerprint')))) {
            $this->error('The fingerprint does not match the current privileged identity state. Re-run cms:security:preflight and review again.');

            return self::FAILURE;
        }

        $file = IdentityCutoverGate::writeApprovalFile($report['fingerprint']);
        $this->info('Approved. Written to '.$file.'. Run the upgrade/migration now; any identity change before then invalidates this approval.');

        return self::SUCCESS;
    }
}
