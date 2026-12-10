<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands\Security;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityAudit;
use TheNguyen\CMS\Security\SecurityRevision;
use TheNguyen\CMS\Security\SystemContext;

/**
 * Trusted recovery: invalidate every existing session of one account or of all
 * accounts (raises the security revision).
 */
final class RevokeSessionsCommand extends Command
{
    protected $signature = 'cms:security:revoke-sessions {--user= : One account id} {--all : Every account}';

    protected $description = 'Invalidate existing sessions (trusted operator recovery).';

    public function handle(SecurityAudit $audit): int
    {
        $user = $this->option('user');
        $all = (bool) $this->option('all');

        if (($user === null) === ! $all || ! SecurityRevision::columnPresent()) {
            $this->error('Pass exactly one of --user=ID or --all (after php artisan migrate).');

            return self::FAILURE;
        }

        $context = SystemContext::console($this->getName() ?? 'cms:security:revoke-sessions');

        $count = DB::transaction(function () use ($user, $audit, $context): int {
            $query = DB::table('users');

            if ($user !== null) {
                $query->where('id', (int) $user);
            }

            $count = $query->increment(SecurityRevision::COLUMN);
            DB::table('users')->when($user !== null, fn ($q) => $q->where('id', (int) $user))->update(['remember_token' => null]);
            $audit->recordMutation('identity.sessions.revoke', SecurityActor::system($context), 'user', $user === null ? null : (int) $user, null, ['accounts' => $count], $user === null ? 'all' : 'one');

            return $count;
        });

        $this->info($count.' account(s): existing sessions and remember-me tokens invalidated.');

        return self::SUCCESS;
    }
}
