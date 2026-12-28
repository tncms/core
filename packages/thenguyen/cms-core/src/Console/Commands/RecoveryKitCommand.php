<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands;

use Illuminate\Console\Command;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryCredentials;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryPolicy;
use TheNguyen\CMS\Security\SystemContext;

/**
 * Issue or revoke a Super Administrator's recovery kit from the shell (AR-1 §3.1: the CLI
 * issuance path for shell operators). The codes are printed ONCE and never stored in plaintext.
 */
class RecoveryKitCommand extends Command
{
    protected $signature = 'cms:recovery:kit {email : E-mail of the Super Administrator who will hold the kit} {--revoke : Revoke the kit instead of issuing one}';

    protected $description = 'Issue (or revoke) a single-use recovery code kit for a Super Administrator.';

    public function handle(RecoveryCredentials $credentials): int
    {
        $model = config('auth.providers.users.model');
        $user = $model::query()->where('email', (string) $this->argument('email'))->first();

        if ($user === null) {
            $this->error('No such user.');

            return self::FAILURE;
        }

        $context = SystemContext::console($this->getName() ?? 'cms:recovery:kit');

        try {
            if ($this->option('revoke')) {
                $credentials->revoke($user, $context);
                $this->info('Recovery kit revoked.');

                return self::SUCCESS;
            }

            $codes = $credentials->issue($user, $context);
        } catch (\Throwable $e) {
            $this->error('Refused: '.class_basename($e).'.');

            return self::FAILURE;
        }

        $this->warn('Store these codes offline. Each works once, together with this user\'s password, for '.RecoveryPolicy::KIT_LIFETIME_DAYS.' days. They are not shown again.');
        foreach ($codes as $code) {
            $this->line($code);
        }

        return self::SUCCESS;
    }
}
