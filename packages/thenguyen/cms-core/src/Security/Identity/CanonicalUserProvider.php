<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Identity;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The Eloquent user provider with canonical e-mail
 * lookups. Every credential lookup by `email` (admin login, frontend password
 * reset broker, email-verification resend, any `Auth::attempt()`) resolves through
 * `users.email_canonical`, so behavior is identical on case-sensitive (SQLite) and
 * case-insensitive (MySQL/MariaDB) collations.
 */
final class CanonicalUserProvider extends EloquentUserProvider
{
    public function retrieveByCredentials(array $credentials): ?Authenticatable
    {
        if (! array_key_exists('email', $credentials) || ! is_string($credentials['email'])) {
            return parent::retrieveByCredentials($credentials);
        }

        $email = $credentials['email'];
        unset($credentials['email']);

        $query = $this->newModelQuery();
        IdentityLookup::whereEmail($query, $email);

        foreach ($credentials as $key => $value) {
            if (str_contains((string) $key, 'password')) {
                continue;
            }

            if (is_array($value) || $value instanceof \Illuminate\Contracts\Support\Arrayable) {
                $query->whereIn($key, $value);
            } elseif ($value instanceof \Closure) {
                $value($query);
            } else {
                $query->where($key, $value);
            }
        }

        /** @var Authenticatable|null $user */
        $user = $query->first();

        return $user;
    }
}
