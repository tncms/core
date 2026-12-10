<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands\Security;

use Illuminate\Console\Command;
use TheNguyen\CMS\Security\Identity\IdentityCutoverGate;
use TheNguyen\CMS\Security\Identity\IdentityLookup;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityPreflight;

/**
 * Read-only privileged identity preflight (24 G-0A). Prints the full review list
 * to the operator's console and writes a masked copy to
 * storage/app/security/identity-preflight.json.
 */
final class SecurityPreflightCommand extends Command
{
    protected $signature = 'cms:security:preflight {--json : Print the raw report as JSON}';

    protected $description = 'Review privileged identities before the security identity cutover (read-only).';

    public function handle(): int
    {
        $report = (new PrivilegedIdentityPreflight)->run();
        $dir = storage_path('app/security');

        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        @file_put_contents($dir.'/identity-preflight.json', json_encode(PrivilegedIdentityPreflight::masked($report), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->line('Status: '.$report['status'].($report['blocking'] !== [] ? ' ('.implode(', ', $report['blocking']).')' : ''));
        $this->line('Cutover applied: '.(IdentityLookup::cutoverApplied() ? 'yes' : 'no'));
        $this->line('Super Admin role holders (review each; membership alone does not prove legitimate ownership):');
        $this->table(['id', 'name', 'email', 'assigned_at', 'usable password', 'verified'], array_map(static fn (array $r): array => [
            $r['id'], $r['name'], $r['email'], $r['assigned_at'] ?? '-', $r['usable_password'] ? 'yes' : 'NO', $r['verified'] ? 'yes' : 'no',
        ], $report['role_holders']));

        if ($report['email_only'] !== []) {
            $this->warn('Legacy CMS_SUPER_ADMIN_EMAILS accounts WITHOUT the role (no authority; never promoted automatically):');
            foreach ($report['email_only'] as $e) {
                $this->line(sprintf('  #%d %s  -> if legitimate: php artisan cms:security:grant-super-admin --id=%d --confirm-ownership', $e['id'], $e['email'], $e['id']));
            }
        }

        if ($report['missing_configured'] > 0) {
            $this->warn($report['missing_configured'].' configured legacy e-mail(s) have no account.');
        }

        foreach ($report['collisions'] as $c) {
            $this->error('Canonical e-mail collision on accounts #'.implode(', #', $c['ids']).' — change one with cms:security:change-email.');
        }

        if ($report['non_ascii'] !== []) {
            $this->error('Non-ASCII identity e-mail on accounts #'.implode(', #', $report['non_ascii']).' — change them with cms:security:change-email.');
        }

        $this->newLine();
        $this->line('Fingerprint: '.$report['fingerprint']);

        if ($report['status'] === 'ready_for_approval') {
            $this->info('After reviewing the accounts above: php artisan cms:security:approve-identities '.$report['fingerprint']);
        }

        $approval = IdentityCutoverGate::approvalValue();

        if ($approval !== null) {
            $this->line('Present approval: '.(hash_equals($report['fingerprint'], $approval) ? 'matches the current state' : 'STALE (does not match; it will be refused)'));

            if (IdentityLookup::cutoverApplied()) {
                $this->warn('The cutover is applied: delete storage/'.IdentityCutoverGate::APPROVAL_FILE.' and/or TN_CMS_SECURITY_IDENTITY_APPROVAL (then php artisan config:clear).');
            }
        }

        return self::SUCCESS;
    }
}
