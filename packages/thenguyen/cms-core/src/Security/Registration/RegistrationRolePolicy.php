<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Registration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Services\PermissionManager;

/**
 * Registration-role eligibility,
 * default-deny. A role is eligible only when ALL hold:
 *  1. it exists and carries the Super-Administrator-set registration flag;
 *  2. it is not super-admin or admin;
 *  3. every permission it actually holds (database membership, read fresh) is
 *     registration-safe under the permission metadata contract (unknown,
 *     non-delegable, protected or prohibited-namespace permissions are not).
 *
 * Never inferred from the slug, from the absence of admin.access, from the
 * delegable flag or from the permissions' source.
 */
final class RegistrationRolePolicy
{
    public const ROLE_MISSING = 'registration_role_missing';

    public const NOT_FLAGGED = 'registration_role_not_flagged';

    public const PROTECTED_ROLE = 'registration_role_protected';

    public const UNSAFE_PERMISSION = 'registration_role_unsafe_permission';

    public const STATE_UNAVAILABLE = 'registration_state_unavailable';

    public function __construct(private readonly PermissionManager $permissions) {}

    /** Why the role may not receive public registrations, or null when it may. */
    public function refusal(int $roleId): ?string
    {
        try {
            if (! Schema::hasColumn('cms_roles', Role::REGISTRATION_ELIGIBLE)) {
                return self::STATE_UNAVAILABLE;
            }

            $role = DB::table('cms_roles')->where('id', $roleId)->first(['slug', Role::REGISTRATION_ELIGIBLE]);
        } catch (\Throwable) {
            return self::STATE_UNAVAILABLE;
        }

        if ($role === null) {
            return self::ROLE_MISSING;
        }

        if ($role->slug === Role::SUPER_ADMIN || $role->slug === Role::ADMIN) {
            return self::PROTECTED_ROLE;
        }

        if (! (bool) $role->{Role::REGISTRATION_ELIGIBLE}) {
            return self::NOT_FLAGGED;
        }

        return $this->unsafePermissionsOf($roleId) === [] ? null : self::UNSAFE_PERMISSION;
    }

    /**
     * Permissions the role holds that are not registration-safe.
     *
     * @return list<string>
     */
    public function unsafePermissionsOf(int $roleId): array
    {
        return $this->unsafeAmong($this->membership($roleId));
    }

    /**
     * @param  list<string>  $slugs
     * @return list<string>
     */
    public function unsafeAmong(array $slugs): array
    {
        return array_values(array_filter($slugs, fn (string $slug): bool => ! $this->permissions->isRegistrationSafe($slug)));
    }

    /** @return list<string> */
    private function membership(int $roleId): array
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
}
