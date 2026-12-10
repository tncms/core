<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Rbac;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Services\PermissionManager;

/**
 * The conservative delegation model.
 *
 * Pure decisions over the committed RBAC state; callers run them inside the
 * privileged-identity serialized transaction and turn a returned reason into a
 * refusal. Every unknown or inconsistent state is a refusal (fail closed).
 *
 * - A **privileged role** is `super-admin`, `admin`, or any role holding a
 *   non-delegable capability (set N, {@see PermissionManager::isNonDelegable()}).
 * - A **privileged identity** holds a privileged role.
 * - A **delegated actor** (not an effective Super Administrator) may assign or
 *   remove only roles that are flagged delegable by a Super Administrator, are not
 *   privileged, and grant nothing beyond the actor's own authority; and only on
 *   targets within its scope: not privileged, not itself, and with no authority
 *   beyond the actor's (so an account takeover can never widen the actor's reach).
 */
final class DelegationPolicy
{
    public const ROLE_MISSING = 'role_missing';

    public const ROLE_PROTECTED = 'role_protected';

    public const ROLE_NOT_DELEGABLE = 'role_not_delegable';

    public const ROLE_HAS_NON_DELEGABLE_CAPABILITY = 'role_has_non_delegable_capability';

    public const ROLE_EXCEEDS_ACTOR = 'role_exceeds_actor_authority';

    public const TARGET_PRIVILEGED = 'protected_account';

    public const TARGET_EXCEEDS_ACTOR = 'target_exceeds_actor_authority';

    public const TARGET_SELF = 'self_role_change';

    public const STATE_UNAVAILABLE = 'rbac_state_unavailable';

    public function __construct(private readonly PermissionManager $permissions) {}

    /**
     * @return list<string>
     */
    public function rolePermissionSlugs(int $roleId): array
    {
        return DB::table('cms_role_permissions')
            ->join('cms_permissions', 'cms_permissions.id', '=', 'cms_role_permissions.permission_id')
            ->where('cms_role_permissions.role_id', $roleId)
            ->pluck('cms_permissions.slug')
            ->map(static fn ($slug): string => (string) $slug)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $slugs
     * @return list<string>
     */
    public function nonDelegableAmong(array $slugs): array
    {
        return array_values(array_filter($slugs, fn (string $slug): bool => $this->permissions->isNonDelegable($slug)));
    }

    public function isPrivilegedRole(int $roleId): bool
    {
        $slug = DB::table('cms_roles')->where('id', $roleId)->value('slug');

        if ($slug === null) {
            return true; // unknown role: treat as protected
        }

        return $this->isProtectedSlug((string) $slug) || $this->nonDelegableAmong($this->rolePermissionSlugs($roleId)) !== [];
    }

    public function isProtectedSlug(string $slug): bool
    {
        return $slug === Role::SUPER_ADMIN || $slug === Role::ADMIN;
    }

    /**
     * Ids among $userIds that hold a privileged role. Orphan role rows (no user)
     * are ignored; an unknown role id counts as privileged.
     *
     * @param  list<int>  $userIds
     * @return list<int>
     */
    public function privilegedAmong(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $rows = DB::table('cms_role_user')->whereIn('user_id', $userIds)->get(['user_id', 'role_id']);
        $privilegedRole = [];
        $result = [];

        foreach ($rows as $row) {
            $roleId = (int) $row->role_id;
            $privilegedRole[$roleId] ??= $this->isPrivilegedRole($roleId);

            if ($privilegedRole[$roleId]) {
                $result[(int) $row->user_id] = true;
            }
        }

        $ids = array_keys($result);
        sort($ids);

        return $ids;
    }

    public function isPrivilegedIdentity(int $userId): bool
    {
        return $this->privilegedAmong([$userId]) !== [];
    }

    /**
     * Why a delegated actor may not assign or remove $roleId, or null when it may.
     *
     * @param  list<string>  $actorSlugs  the actor's effective permissions
     */
    public function delegatedRoleRefusal(int $roleId, array $actorSlugs): ?string
    {
        $role = DB::table('cms_roles')->where('id', $roleId)->first();

        if ($role === null) {
            return self::ROLE_MISSING;
        }

        if ($this->isProtectedSlug((string) $role->slug)) {
            return self::ROLE_PROTECTED;
        }

        if (! $this->flagColumnPresent() || ! (bool) ($role->{Role::DELEGABLE_ASSIGNMENT} ?? false)) {
            return self::ROLE_NOT_DELEGABLE;
        }

        $slugs = $this->rolePermissionSlugs($roleId);

        if ($this->nonDelegableAmong($slugs) !== []) {
            return self::ROLE_HAS_NON_DELEGABLE_CAPABILITY;
        }

        if (array_diff($slugs, $actorSlugs) !== []) {
            return self::ROLE_EXCEEDS_ACTOR;
        }

        return null;
    }

    /**
     * Why a delegated actor may not manage (edit identity, assign roles, delete)
     * the target account, or null when it may. Self-management of roles is
     * checked separately ({@see TARGET_SELF}).
     */
    public function delegatedTargetRefusal(Authenticatable $actor, int $targetId): ?string
    {
        if ($this->isPrivilegedIdentity($targetId)) {
            return self::TARGET_PRIVILEGED;
        }

        $actorAuthority = $this->permissions->authorityOf($actor);
        $targetSlugs = $this->userPermissionSlugs($targetId);

        if ($targetSlugs === null) {
            return self::STATE_UNAVAILABLE;
        }

        if (! $actorAuthority['super'] && array_diff($targetSlugs, $actorAuthority['slugs']) !== []) {
            return self::TARGET_EXCEEDS_ACTOR;
        }

        return null;
    }

    /**
     * Permissions granted through the target's roles, read directly (no
     * per-request memo, so a concurrent change committed before the lock is seen).
     *
     * @return list<string>|null null when the state cannot be read
     */
    public function userPermissionSlugs(int $userId): ?array
    {
        try {
            return DB::table('cms_role_user')
                ->join('cms_role_permissions', 'cms_role_permissions.role_id', '=', 'cms_role_user.role_id')
                ->join('cms_permissions', 'cms_permissions.id', '=', 'cms_role_permissions.permission_id')
                ->where('cms_role_user.user_id', $userId)
                ->pluck('cms_permissions.slug')
                ->map(static fn ($slug): string => (string) $slug)
                ->unique()
                ->values()
                ->all();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Roles a delegated actor could assign now (form options only; the service
     * re-checks every submitted id).
     *
     * @return list<int>
     */
    public function delegableRoleIdsFor(?Authenticatable $actor): array
    {
        if ($actor === null || ! $this->flagColumnPresent()) {
            return [];
        }

        $authority = $this->permissions->authorityOf($actor);
        $ids = DB::table('cms_roles')->where(Role::DELEGABLE_ASSIGNMENT, true)->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        return array_values(array_filter($ids, fn (int $id): bool => $this->delegatedRoleRefusal($id, $authority['slugs']) === null));
    }

    public function flagColumnPresent(): bool
    {
        try {
            return Schema::hasColumn('cms_roles', Role::DELEGABLE_ASSIGNMENT);
        } catch (\Throwable) {
            return false;
        }
    }
}
