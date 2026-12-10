<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Per-user security revision.
 *
 * Terms:
 *  - session-ID rotation keeps the login and changes the id (Laravel regenerate);
 *  - session invalidation ends the login ({@see \TheNguyen\CMS\Http\Middleware\EnforceSecurityRevision});
 *  - authorization-cache invalidation is PermissionManager::flushResolutionCache();
 *  - the security revision is `users.security_revision`, incremented whenever the
 *    user's password, e-mail or privileged role membership changes.
 *
 * Each authenticated session remembers the (user id, revision) it was established
 * with. A later request whose user's revision differs is logged out, so revoked
 * authority and credentials are not usable on subsequent requests of OTHER
 * sessions. The session that performed the user's own change is re-stamped.
 */
final class SecurityRevision
{
    public const SESSION_KEY = 'tncms_security_revision';

    public const COLUMN = 'security_revision';

    private static ?bool $columnPresent = null;

    /**
     * Increment a user's revision in the database (inside the caller's transaction
     * when there is one). Returns the new value, or null when the column is absent.
     */
    public static function bump(int $userId): ?int
    {
        if (! self::columnPresent()) {
            return null;
        }

        // The remember-me token is cycled in the same statement,
        // so a remember cookie cannot restore a login the revision ended.
        DB::table('users')->where('id', $userId)->update([
            self::COLUMN => DB::raw(self::COLUMN.' + 1'),
            'remember_token' => Str::random(60),
        ]);
        $value = DB::table('users')->where('id', $userId)->value(self::COLUMN);

        if ($value === null) {
            return null;
        }

        self::restampIfCurrent($userId, (int) $value);

        return (int) $value;
    }

    /**
     * Model `saving` hook: a password or e-mail change raises the revision in the
     * same UPDATE statement.
     */
    public static function onSaving(Model $user): void
    {
        if (! $user->exists || ! self::columnPresent()) {
            return;
        }

        if ($user->isDirty('password') || $user->isDirty('email')) {
            // Atomic in the same UPDATE; never derived from a possibly stale model value.
            $user->setAttribute(self::COLUMN, DB::raw(self::COLUMN.' + 1'));

            // Other devices' remember cookies end with the revision.
            if (! $user->isDirty('remember_token')) {
                $user->setAttribute('remember_token', Str::random(60));
            }
        }
    }

    /**
     * Model `saved` hook: keep the acting user's own session valid after the user
     * changed their own password or e-mail.
     */
    public static function onSaved(Model $user): void
    {
        if (! $user->getAttribute(self::COLUMN) instanceof \Illuminate\Contracts\Database\Query\Expression) {
            return;
        }

        $user->setAttribute(self::COLUMN, (int) DB::table($user->getTable())->where($user->getKeyName(), $user->getKey())->value(self::COLUMN));
        $user->syncOriginalAttribute(self::COLUMN);

        if (! $user instanceof Authenticatable) {
            return;
        }

        self::restampCurrentSessionFor($user, (int) $user->getAttribute(self::COLUMN));
    }

    /**
     * Re-stamp the current request's session when it belongs to $user.
     *
     * @param  int|null  $revision  the revision read inside the caller's transaction;
     *                              never re-read after commit (D review R2)
     */
    public static function restampCurrentSessionFor(Authenticatable $user, ?int $revision = null): void
    {
        try {
            if (! app()->bound('request') || ! request()->hasSession()) {
                return;
            }

            $current = auth()->user();

            if ($current === null || (string) $current->getAuthIdentifier() !== (string) $user->getAuthIdentifier()) {
                return;
            }

            $session = request()->session();
            $id = (string) $user->getAuthIdentifier();
            $revision ??= (int) DB::table('users')->where('id', $id)->value(self::COLUMN);
            self::afterCommit(static function () use ($session, $id, $revision): void {
                $session->put(self::SESSION_KEY, ['id' => $id, 'rev' => $revision]);
            });
        } catch (Throwable) {
            // No usable request/session (console): nothing to re-stamp.
        }
    }

    private static function restampIfCurrent(int $userId, int $revision): void
    {
        try {
            if (app()->bound('request') && request()->hasSession() && (string) auth()->id() === (string) $userId) {
                $session = request()->session();
                self::afterCommit(static function () use ($session, $userId, $revision): void {
                    $session->put(self::SESSION_KEY, ['id' => (string) $userId, 'rev' => $revision]);
                });
            }
        } catch (Throwable) {
            // No usable request/session.
        }
    }

    /**
     * A session stamp publishes the revision to the acting session, so it is
     * written only once the change is committed; a rolled-back change publishes
     * nothing and the session keeps the committed revision. The published value is
     * the one captured inside the transaction (under the row lock), never a value
     * re-read after commit, which could absorb a concurrent revocation (D review R2).
     */
    private static function afterCommit(\Closure $publish): void
    {
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($publish);

            return;
        }

        $publish();
    }

    public static function stamp(Session $session, Authenticatable $user): void
    {
        $session->put(self::SESSION_KEY, [
            'id' => (string) $user->getAuthIdentifier(),
            'rev' => self::of($user),
        ]);
    }

    /**
     * The revision carried by a freshly resolved user model (the guard reloads the
     * user from the database on every request).
     */
    public static function of(Authenticatable $user): int
    {
        if ($user instanceof Model) {
            return (int) $user->getAttribute(self::COLUMN);
        }

        return 0;
    }

    public static function columnPresent(): bool
    {
        if (self::$columnPresent === true) {
            return true;
        }

        try {
            return self::$columnPresent = Schema::hasColumn('users', self::COLUMN);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Forget the memoised schema probe (tests, long-lived workers after migrate).
     */
    public static function flushSchemaCache(): void
    {
        self::$columnPresent = null;
    }
}
