<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands\Security;

use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use TheNguyen\CMS\Security\Identity\CanonicalEmail;
use TheNguyen\CMS\Security\Identity\IdentityLookup;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityService;
use TheNguyen\CMS\Security\SystemContext;

/**
 * Trusted recovery: create a NEW owner account with the protected role. The
 * password is read interactively (never from an argument, so it is not left in
 * shell history or process listings).
 */
final class CreateSuperAdminCommand extends Command
{
    protected $signature = 'cms:security:create-super-admin {--name=} {--email=}';

    protected $description = 'Create a new Super Administrator account (trusted operator recovery).';

    public function handle(PrivilegedIdentityService $identities): int
    {
        $context = SystemContext::console($this->getName() ?? 'cms:security:create-super-admin');
        $name = trim((string) ($this->option('name') ?? $this->ask('Name')));
        $email = (string) ($this->option('email') ?? $this->ask('E-mail'));

        if ($name === '' || ! CanonicalEmail::isValidIdentity($email)) {
            $this->error('A name and a plain ASCII e-mail address are required.');

            return self::FAILURE;
        }

        if (IdentityLookup::taken($email)) {
            $this->error('An account already uses this e-mail; use cms:security:grant-super-admin for it instead.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('Password (min. 12 characters)');

        if (strlen($password) < 12 || $password !== (string) $this->secret('Repeat password')) {
            $this->error('The passwords are empty, too short or do not match.');

            return self::FAILURE;
        }

        /** @var class-string<\Illuminate\Database\Eloquent\Model> $model */
        $model = (string) config('auth.providers.users.model', \App\Models\User::class);
        $user = new $model;
        $user->name = $name;
        $user->email = $email;
        $user->password = $password;

        try {
            $user->save();
        } catch (UniqueConstraintViolationException) {
            $this->error('An account already uses this e-mail.');

            return self::FAILURE;
        }

        $identities->grantSuperAdmin($user, $context, 'cli_create_owner');
        $this->info('Created Super Administrator account #'.$user->getKey().'.');

        return self::SUCCESS;
    }
}
