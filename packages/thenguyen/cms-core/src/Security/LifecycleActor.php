<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security;

use Illuminate\Contracts\Auth\Authenticatable;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext;

/**
 * Who performs an executable-code lifecycle operation
 * (plugin activate/deactivate/install/update/delete, theme activate/deactivate/
 * install/update/delete).
 *
 * - {@see user()}: the service verifies, at the operation, that the user is an
 *   effective Super Administrator (re-resolved) with a recent, session-bound
 *   password confirmation. No permission slug suffices.
 * - {@see system()}: a {@see SystemContext} carrying
 *   {@see SystemContext::CAP_EXTENSION_LIFECYCLE} (trusted Artisan commands).
 * - {@see recovery()}: the HTTP recovery operator (Fault Isolation AR-2 L5). It carries ONLY
 *   `plugin.deactivate` and the `theme.fallback` switch to `default`; it never satisfies
 *   CAP_EXTENSION_LIFECYCLE and is refused for every other operation.
 *
 * In ANY recovery-context process (HTTP or CLI) only those two operations are allowed,
 * whatever the actor ("leave recovery first").
 *
 * The lifecycle services take it as their last argument; a missing actor is
 * refused (fail closed). Trusted PHP can still construct one: installed code is
 * outside the application boundary (10 R-T2).
 */
final class LifecycleActor
{
    /** Operations a recovery context allows: operation => allowed target (null = any). */
    private const RECOVERY_OPERATIONS = ['plugin.deactivate' => null, 'theme.fallback' => 'default'];

    /**
     * @param  array{instance: string, generation: int, at_use: \Closure}|null  $recovery
     */
    private function __construct(
        private readonly ?Authenticatable $user,
        private readonly ?SystemContext $system,
        private readonly ?array $recovery = null,
    ) {}

    public static function user(Authenticatable $user): self
    {
        return new self($user, null);
    }

    public static function system(SystemContext $context): self
    {
        return new self(null, $context);
    }

    /**
     * The authenticated HTTP recovery operator. $atUse re-validates the recovery session; the
     * state-changing services call {@see atUse()} inside the EXTENSION_STATE transaction that
     * commits the change (check-at-use, AR-1 §5).
     */
    public static function recovery(Authenticatable $user, string $instance, int $generation, \Closure $atUse): self
    {
        return new self($user, null, ['instance' => $instance, 'generation' => $generation, 'at_use' => $atUse]);
    }

    /**
     * The signed-in user of the current request, or a refusal-only guest actor.
     */
    public static function current(): self
    {
        $user = auth()->user();

        return $user instanceof Authenticatable ? self::user($user) : new self(null, null);
    }

    /**
     * Presentation check for admin pages (show or hide lifecycle actions). The
     * services re-check at the operation.
     */
    public static function mayRun(?Authenticatable $user = null): bool
    {
        return app('cms.permission')->isSuperAdmin($user ?? auth()->user());
    }

    /**
     * Refuse unless this actor may run $operation on $target. A refusal is
     * recorded as a (rate-limited) security denial and thrown.
     *
     * @throws SecurityInvariantViolation
     */
    public static function authorize(?self $actor, string $operation, string $target): void
    {
        $reason = $actor === null ? 'lifecycle_actor_required' : $actor->refusal($operation, $target);

        if ($reason === null) {
            return;
        }

        app('cms.security_audit')->recordDenial($operation, $actor?->securityActor() ?? SecurityActor::guest(), 'extension', null, $reason);

        throw new SecurityInvariantViolation($reason, match ($reason) {
            'reauth_required' => 'Confirm your password first (recent authentication is required to change installed code).',
            'lifecycle_actor_required' => 'This operation needs an explicit lifecycle actor (Super Administrator or trusted command).',
            'recovery_context' => 'Recovery mode allows only deactivation and the switch to the Core default theme. Leave recovery first.',
            default => 'Only a Super Administrator can install, activate, deactivate, update or delete plugins and themes.',
        });
    }

    /**
     * The signed-in user this actor runs as, for a decision only an interactive Super Administrator may make
     * (the package-trust override). Null for system, console and recovery actors: they fail closed.
     */
    public function interactiveUser(): ?Authenticatable
    {
        return $this->system === null && $this->recovery === null ? $this->user : null;
    }

    public function securityActor(): SecurityActor
    {
        return SecurityActor::from($this->system ?? $this->user);
    }

    public function isRecovery(): bool
    {
        return $this->recovery !== null;
    }

    /** Check-at-use hook (no-op for non-recovery actors). Throws when the recovery session ended. */
    public function atUse(): void
    {
        if ($this->recovery !== null) {
            ($this->recovery['at_use'])();
        }
    }

    /**
     * Journal annotation (AR-1 §9): every lifecycle row executed in a recovery context carries
     * context=recovery, the instance fingerprint prefix and the recovery generation.
     *
     * @return array<string, mixed>
     */
    public function journalContext(): array
    {
        if ($this->recovery !== null) {
            return ['context' => 'recovery', 'recovery_instance' => substr($this->recovery['instance'], 0, 12), 'recovery_generation' => $this->recovery['generation']];
        }

        if (RecoveryContext::active()) {
            return ['context' => 'recovery', 'recovery_instance' => substr((string) (RecoveryContext::instanceFingerprint() ?? 'cli'), 0, 12), 'recovery_generation' => self::generation()];
        }

        return [];
    }

    private static function generation(): int
    {
        try {
            return app(\TheNguyen\CMS\FaultIsolation\Recovery\RecoverySessions::class)->generation();
        } catch (\Throwable) {
            return -1;
        }
    }

    private function refusal(string $operation, string $target): ?string
    {
        // Operation-aware (NF-7b): in a recovery context, or for the recovery actor anywhere,
        // only the allowlisted operations exist.
        if ($this->recovery !== null || RecoveryContext::active()) {
            if (! array_key_exists($operation, self::RECOVERY_OPERATIONS)
                || (self::RECOVERY_OPERATIONS[$operation] !== null && self::RECOVERY_OPERATIONS[$operation] !== $target)) {
                return 'recovery_context';
            }
        }

        if ($this->recovery !== null) {
            // The bound user must still be an effective Super Administrator (re-resolved). No recent-auth
            // proof exists or is created in recovery; the recovery session is the authentication.
            $permissions = app('cms.permission');
            $permissions->flushResolutionCache();

            return $this->user !== null && $permissions->isSuperAdmin($this->user) ? null : 'not_super_admin';
        }

        if ($this->system !== null) {
            return $this->system->allows(SystemContext::CAP_EXTENSION_LIFECYCLE) ? null : 'system_context_not_allowed';
        }

        if ($this->user === null) {
            return 'not_super_admin';
        }

        $permissions = app('cms.permission');
        $permissions->flushResolutionCache();

        if (! $permissions->isSuperAdmin($this->user)) {
            return 'not_super_admin';
        }

        return RecentAuthentication::isValidFor($this->user) ? null : 'reauth_required';
    }
}
