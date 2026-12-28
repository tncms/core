<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Traits;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Services\PermissionManager;

/**
 * Adds CMS role/permission awareness to a user model (v1.0.0-beta.3).
 *
 * Applied to App\Models\User. All permission logic is delegated to the
 * PermissionManager so the rules (super-admin role bypass, fail-closed when the
 * RBAC state is unavailable) live in exactly one place.
 *
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Role> $roles
 */
trait HasCmsRoles
{
    /**
     * A password or e-mail change raises the user's
     * security revision; the acting user's own session is re-stamped.
     */
    public static function bootHasCmsRoles(): void
    {
        static::saving(static fn ($user) => \TheNguyen\CMS\Security\SecurityRevision::onSaving($user));
        static::saved(static fn ($user) => \TheNguyen\CMS\Security\SecurityRevision::onSaved($user));
    }

    /**
     * Roles assigned to this user.
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(
            Role::class,
            'cms_role_user',
            'user_id',
            'role_id',
        )->withTimestamps();
    }

    public function hasRole(string $slug): bool
    {
        return $this->roles()->where('slug', $slug)->exists();
    }

    /**
     * @param  array<int, string>  $slugs
     */
    public function hasAnyRole(array $slugs): bool
    {
        if ($slugs === []) {
            return false;
        }

        return $this->roles()->whereIn('slug', $slugs)->exists();
    }

    public function hasPermission(string $permission): bool
    {
        return $this->permissionManager()->userCan($this, $permission);
    }

    /**
     * True only for a holder of the protected super-admin role; an e-mail address confers nothing.
     */
    public function isSuperAdmin(): bool
    {
        return $this->permissionManager()->isSuperAdmin($this);
    }

    private function permissionManager(): PermissionManager
    {
        /** @var PermissionManager $manager */
        $manager = app('cms.permission');

        return $manager;
    }
}
