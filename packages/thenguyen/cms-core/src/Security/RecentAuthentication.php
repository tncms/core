<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security;

use Illuminate\Contracts\Auth\Authenticatable;
use Throwable;

/**
 * Recent authentication for high-risk identity actions.
 *
 * The proof is kept server-side in the session store only, never read from
 * request input, and bound to: the same user, the same session id, a 15-minute
 * window, and the user's current security revision (a password, e-mail or role
 * change, or a session-id regeneration at login/logout, invalidates it).
 *
 * Laravel's `password.confirm` timestamp is not used: it is not bound to the user,
 * the session id or the security revision.
 */
final class RecentAuthentication
{
    public const SESSION_KEY = 'tncms_security_reauth';

    public const WINDOW_SECONDS = 900;

    public static function confirm(Authenticatable $user): void
    {
        $session = self::session();

        $session->put(self::SESSION_KEY, [
            'user_id' => (string) $user->getAuthIdentifier(),
            'session_id' => $session->getId(),
            'at' => now()->getTimestamp(),
            'revision' => self::currentRevision($user),
        ]);
    }

    public static function isValidFor(?Authenticatable $user): bool
    {
        if ($user === null) {
            return false;
        }

        try {
            $session = self::session();
            $proof = $session->get(self::SESSION_KEY);
        } catch (Throwable) {
            return false;
        }

        if (! is_array($proof)) {
            return false;
        }

        return ($proof['user_id'] ?? null) === (string) $user->getAuthIdentifier()
            && ($proof['session_id'] ?? null) === $session->getId()
            && is_int($proof['at'] ?? null)
            && now()->getTimestamp() - $proof['at'] <= self::WINDOW_SECONDS
            && now()->getTimestamp() - $proof['at'] >= 0
            && ($proof['revision'] ?? null) === self::currentRevision($user);
    }

    /** The persisted revision (the in-memory model may be stale). */
    private static function currentRevision(Authenticatable $user): ?int
    {
        if (! SecurityRevision::columnPresent()) {
            return null;
        }

        $value = \Illuminate\Support\Facades\DB::table('users')->where('id', $user->getAuthIdentifier())->value(SecurityRevision::COLUMN);

        return $value === null ? null : (int) $value;
    }

    public static function forget(): void
    {
        try {
            self::session()->forget(self::SESSION_KEY);
        } catch (Throwable) {
            // No usable session.
        }
    }

    /**
     * The application session store: the same store StartSession attaches to the
     * HTTP request. Outside HTTP (queue, CLI) it is an unstarted, empty store, so
     * no proof exists there.
     */
    private static function session(): \Illuminate\Contracts\Session\Session
    {
        return app('session.store');
    }
}
