<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands\Security;

use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use TheNguyen\CMS\Security\Identity\CanonicalEmail;
use TheNguyen\CMS\Security\Identity\IdentityLookup;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityAudit;
use TheNguyen\CMS\Security\SystemContext;

/**
 * Trusted operator resolution of a canonical e-mail collision or a non-ASCII
 * identity address: changes ONE account's e-mail to an address the operator
 * chose. Nothing is merged, deleted or picked automatically.
 */
final class ChangeIdentityEmailCommand extends Command
{
    protected $signature = 'cms:security:change-email {--id= : The account to change} {--email= : The new ASCII e-mail} {--confirm : You verified this change with the account owner}';

    protected $description = 'Change one account e-mail to resolve an identity conflict (trusted operator).';

    public function handle(SecurityAudit $audit): int
    {
        $id = (int) $this->option('id');
        $email = (string) $this->option('email');

        if ($id < 1 || ! $this->option('confirm')) {
            $this->error('Pass --id, --email and --confirm.');

            return self::FAILURE;
        }

        if (! CanonicalEmail::isValidIdentity($email) || IdentityLookup::taken($email, $id)) {
            $this->error('The new e-mail must be a plain ASCII address not used by another account.');

            return self::FAILURE;
        }

        $context = SystemContext::console($this->getName() ?? 'cms:security:change-email');
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $model */
        $model = (string) config('auth.providers.users.model', \App\Models\User::class);

        try {
            DB::transaction(function () use ($model, $id, $email, $audit, $context): void {
                $user = $model::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $before = (string) $user->getAttribute('email');
                $user->setAttribute('email', $email);
                $user->setAttribute('email_verified_at', null);
                $user->save();
                $audit->recordMutation('identity.email.operator_change', SecurityActor::system($context), 'user', $id, ['email' => $before], ['email' => $email], 'conflict_resolution');
            });
        } catch (UniqueConstraintViolationException) {
            $this->error('Another account already uses this e-mail.');

            return self::FAILURE;
        }

        $this->info('Account #'.$id.' e-mail changed; it must be verified again and its other sessions are invalidated.');

        return self::SUCCESS;
    }
}
