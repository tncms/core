<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Identity;

use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * One place that turns an e-mail into an identity
 * query. After the identity cutover the lookup uses the database-generated,
 * uniquely indexed `users.email_canonical`; before it (upgrade preflight, recovery
 * on an un-migrated schema) it falls back to `LOWER(email)`.
 */
final class IdentityLookup
{
    public const COLUMN = 'email_canonical';

    public const UNIQUE_INDEX = 'users_email_canonical_unique';

    private static ?bool $cutover = null;

    /**
     * @param  BuilderContract|\Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    public static function whereEmail(mixed $query, string $email): void
    {
        $canonical = CanonicalEmail::canonical($email);

        if (self::cutoverApplied()) {
            $query->where(self::COLUMN, $canonical);

            return;
        }

        $query->whereRaw('LOWER(email) = ?', [$canonical]);
    }

    /**
     * Whether another account already uses $email's canonical identity.
     */
    public static function taken(string $email, ?int $ignoreUserId = null): bool
    {
        $query = DB::table('users');
        self::whereEmail($query, $email);

        if ($ignoreUserId !== null) {
            $query->where('id', '!=', $ignoreUserId);
        }

        return $query->exists();
    }

    public static function cutoverApplied(): bool
    {
        if (self::$cutover === true) {
            return true;
        }

        try {
            // The cutover counts as applied only once the
            // database enforces canonical uniqueness (the unique index implies the
            // column), never on a column left without its index by a failed run.
            return self::$cutover = Schema::hasIndex('users', self::UNIQUE_INDEX, 'unique');
        } catch (Throwable) {
            return false;
        }
    }

    public static function flushSchemaCache(): void
    {
        self::$cutover = null;
    }
}
