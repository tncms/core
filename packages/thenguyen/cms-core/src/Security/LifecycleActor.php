<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security;

use Illuminate\Contracts\Auth\Authenticatable;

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
 *
 * The lifecycle services take it as their last argument; a missing actor is
 * refused (fail closed). Trusted PHP can still construct one: installed code is
 * outside the application boundary (10 R-T2).
 */
final class LifecycleActor
{
    private function __construct(
        private readonly ?Authenticatable $user,
        private readonly ?SystemContext $system,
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
        $reason = $actor === null ? 'lifecycle_actor_required' : $actor->refusal();

        if ($reason === null) {
            return;
        }

        app('cms.security_audit')->recordDenial($operation, $actor?->securityActor() ?? SecurityActor::guest(), 'extension', null, $reason);

        throw new SecurityInvariantViolation($reason, match ($reason) {
            'reauth_required' => 'Confirm your password first (recent authentication is required to change installed code).',
            'lifecycle_actor_required' => 'This operation needs an explicit lifecycle actor (Super Administrator or trusted command).',
            default => 'Only a Super Administrator can install, activate, deactivate, update or delete plugins and themes.',
        });
    }

    public function securityActor(): SecurityActor
    {
        return SecurityActor::from($this->system ?? $this->user);
    }

    private function refusal(): ?string
    {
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
