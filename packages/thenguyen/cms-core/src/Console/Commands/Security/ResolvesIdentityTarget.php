<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands\Security;

use Illuminate\Database\Eloquent\Model;
use TheNguyen\CMS\Security\Identity\IdentityLookup;

/**
 * Shared target resolution for the trusted `cms:security:*` commands: exactly one
 * account by --id or by canonical --email; ambiguity is an error, never a choice.
 */
trait ResolvesIdentityTarget
{
    private function resolveTarget(): ?Model
    {
        /** @var class-string<Model> $model */
        $model = (string) config('auth.providers.users.model', \App\Models\User::class);
        $id = $this->option('id');
        $email = $this->option('email');

        if (($id === null) === ($email === null)) {
            $this->error('Pass exactly one of --id or --email.');

            return null;
        }

        $query = $model::query();

        if ($id !== null) {
            $query->whereKey((int) $id);
        } else {
            IdentityLookup::whereEmail($query, (string) $email);
        }

        $matches = $query->limit(2)->get();

        if ($matches->count() !== 1) {
            $this->error($matches->isEmpty() ? 'No matching account.' : 'More than one account matches; resolve the conflict first (cms:security:preflight).');

            return null;
        }

        return $matches->first();
    }
}
