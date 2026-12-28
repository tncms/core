<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation\Recovery;

use Illuminate\Contracts\Auth\Authenticatable;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Security\SecurityRevision;
use TheNguyen\CMS\Security\SerializedTransaction;
use TheNguyen\CMS\Security\Settings\ProtectedSettingGrant;
use Throwable;

/**
 * The independent recovery session (AR-1 §5). Never a normal session: no guard login,
 * no StartSession, no remember token, no recent-auth proof, no Login event. One record per
 * site in the SYSTEM-class key `extensions.recovery_session` (NOD-6 provisional:
 * cms_settings, autoload=false, is_public=false), single owner: this class. Read with
 * readCommitted on every request; storage failure refuses (no fallback store).
 *
 * The cookie `tncms_recovery` carries a 256-bit random token; the server keeps only its
 * SHA-256. The session is bound to the recovery instance (trigger fingerprint), to the
 * site-wide recovery generation and to the bound user's security revision, and expires
 * after 30 min absolute / 10 min idle at most.
 */
final class RecoverySessions
{
    public const KEY = 'extensions.recovery_session';

    public const COOKIE = 'tncms_recovery';

    /**
     * Create the one recovery session of the site, revoking any previous one. Must run inside
     * the caller's EXTENSION_STATE transaction (the login commit).
     *
     * @return string the session token (cookie value)
     */
    public function start(Authenticatable $user, string $instance): string
    {
        SerializedTransaction::lockWithin(SerializedTransaction::EXTENSION_STATE);
        $state = $this->read();
        $token = bin2hex(random_bytes(32));
        $now = \Illuminate\Support\Carbon::now()->getTimestamp();

        $state['session'] = [
            'token_hash' => hash('sha256', $token),
            'instance_fingerprint' => $instance,
            'recovery_generation' => (int) ($state['generation'] ?? 0),
            'user_id' => (int) $user->getAuthIdentifier(),
            'user_revision' => SecurityRevision::of($user),
            'created_at' => $now,
            'last_seen_at' => $now,
            'absolute_expiry' => $now + RecoveryPolicy::SESSION_ABSOLUTE_SECONDS,
            'idle_expiry' => $now + RecoveryPolicy::SESSION_IDLE_SECONDS,
            'csrf_hash' => hash('sha256', self::csrfFor($token)),
            'revoked_at' => null,
            'mutations' => 0,
        ];

        $this->write($state);

        return $token;
    }

    /**
     * Entry check of a request (L4). Returns the session, or null (refused). A session that
     * fails a check is revoked server-side. Extends the idle expiry within the absolute one.
     *
     * @return array<string, mixed>|null
     */
    public function validate(?string $token): ?array
    {
        if (! is_string($token) || preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return null;
        }

        return SerializedTransaction::run(SerializedTransaction::EXTENSION_STATE, function () use ($token): ?array {
            $state = $this->read();
            $session = $this->check($state, $token);

            if ($session === null) {
                return null;
            }

            $now = \Illuminate\Support\Carbon::now()->getTimestamp();
            $state['session']['last_seen_at'] = $now;
            $state['session']['idle_expiry'] = min((int) $session['absolute_expiry'], $now + RecoveryPolicy::SESSION_IDLE_SECONDS);
            $this->write($state);

            return $state['session'];
        });
    }

    /**
     * Check-at-use inside the caller's EXTENSION_STATE transaction, immediately before a
     * mutation commits (AR-1 §5, NF-7a). Records that the instance committed a mutation.
     *
     * @throws SecurityInvariantViolation when the session is no longer valid
     */
    public function assertValidForMutation(string $token): array
    {
        SerializedTransaction::lockWithin(SerializedTransaction::EXTENSION_STATE);
        $state = $this->read();
        $session = $this->check($state, $token);

        if ($session === null) {
            throw new SecurityInvariantViolation('recovery_session_invalid', 'The recovery session has ended.');
        }

        $state['session']['mutations'] = (int) ($session['mutations'] ?? 0) + 1;
        $this->write($state);

        return $state['session'];
    }

    /**
     * Terminate the recovery instance server-side (RA-7 and every other revocation): revoke the
     * session and increment the site-wide recovery generation, in one EXTENSION_STATE
     * transaction with the audit row. Returns whether a mutation had committed in the instance.
     */
    public function terminate(string $cause, ?Authenticatable $actor = null): bool
    {
        return SerializedTransaction::run(SerializedTransaction::EXTENSION_STATE, function () use ($cause, $actor): bool {
            $state = $this->read();
            $mutated = (int) ($state['session']['mutations'] ?? 0) > 0;

            if (is_array($state['session'] ?? null)) {
                $state['session']['revoked_at'] = \Illuminate\Support\Carbon::now()->getTimestamp();
            }

            $state['generation'] = (int) ($state['generation'] ?? 0) + 1;
            $this->write($state);
            app('cms.security_audit')->recordMutation('recovery.end', $actor !== null ? SecurityActor::user($actor) : SecurityActor::guest(), 'recovery', null, null, ['cause' => $cause, 'generation' => $state['generation'], 'mutated' => $mutated]);

            if ($mutated && RecoveryPolicy::NOD2_POLICY === 'B') {
                $this->endAdminPanelSessions();
            }

            return $mutated;
        });
    }

    /** CSRF token of a session (derived, so the server needs only its hash). */
    public static function csrfFor(string $token): string
    {
        return hash_hmac('sha256', 'tncms-recovery-csrf|'.$token, (string) config('app.key'));
    }

    public function csrfValid(array $session, string $token, mixed $posted): bool
    {
        return is_string($posted) && hash_equals((string) $session['csrf_hash'], hash('sha256', $posted)) && hash_equals(self::csrfFor($token), $posted);
    }

    /** @return array<string, mixed> committed state (never the settings cache) */
    public function read(): array
    {
        $value = settings()->readCommitted(self::KEY, []);

        return is_array($value) ? $value : [];
    }

    /** The site-wide recovery generation. */
    public function generation(): int
    {
        return (int) ($this->read()['generation'] ?? 0);
    }

    /** @param  array<string, mixed>  $state */
    private function write(array $state): void
    {
        settings()->writeProtected(ProtectedSettingGrant::issue(), self::KEY, $state, 'array', [
            'is_public' => false,
            'autoload' => false,
            'description' => 'Recovery session (Fault Isolation AR-1)',
        ]);
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>|null
     */
    private function check(array &$state, string $token): ?array
    {
        $session = $state['session'] ?? null;

        if (! is_array($session) || ! hash_equals((string) ($session['token_hash'] ?? ''), hash('sha256', $token))) {
            return null;
        }

        $now = \Illuminate\Support\Carbon::now()->getTimestamp();
        $instance = RecoveryContext::instanceFingerprint();
        $user = $this->resolveUser((int) $session['user_id']);
        $valid = ($session['revoked_at'] ?? null) === null
            && (int) $session['recovery_generation'] === (int) ($state['generation'] ?? 0)
            && $instance !== null && hash_equals((string) $session['instance_fingerprint'], $instance)
            && (int) $session['absolute_expiry'] > $now
            && (int) $session['idle_expiry'] > $now
            && $user !== null
            && SecurityRevision::of($user) === (int) $session['user_revision']
            && $this->isSuperAdmin($user);

        if (! $valid) {
            // Any failed check ends the session server-side (a copied cookie is worthless).
            if (($session['revoked_at'] ?? null) === null) {
                $state['session']['revoked_at'] = $now;
                $this->write($state);
            }

            return null;
        }

        return $session;
    }

    private function resolveUser(int $id): ?Authenticatable
    {
        $model = config('auth.providers.users.model');
        $user = is_string($model) && class_exists($model) ? $model::query()->find($id) : null;

        return $user instanceof Authenticatable ? $user : null;
    }

    private function isSuperAdmin(Authenticatable $user): bool
    {
        try {
            $permissions = app('cms.permission');
            $permissions->flushResolutionCache();

            return $permissions->isSuperAdmin($user);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * NOD-2 option B (provisional): end the normal sessions and remember tokens of every user
     * who can access the admin panel, through the existing revision seam. Frontend members are
     * unaffected.
     */
    private function endAdminPanelSessions(): void
    {
        $model = config('auth.providers.users.model');

        if (! is_string($model) || ! class_exists($model) || ! SecurityRevision::columnPresent()) {
            return;
        }

        $panel = null;
        try {
            $panel = \Filament\Facades\Filament::getPanel('admin');
        } catch (Throwable) {
        }

        foreach ($model::query()->cursor() as $user) {
            $canAccess = method_exists($user, 'canAccessPanel') && $panel !== null
                ? $user->canAccessPanel($panel)
                : $this->isSuperAdmin($user);

            if ($canAccess) {
                SecurityRevision::bump((int) $user->getKey());
            }
        }
    }
}
