<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Rbac;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use TheNguyen\CMS\Models\Permission;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\RecentAuthentication;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityAudit;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Security\SecurityRevision;
use TheNguyen\CMS\Security\SerializedTransaction;
use TheNguyen\CMS\Services\PermissionManager;

/**
 * The single authority for role definitions —
 * create, rename, delete, permission membership and the delegable-assignment
 * flag. Effective Super Administrators only, with recent authentication.
 *
 * System invariants hold even for a Super Administrator:
 * - `super-admin` always keeps every permission and is never delegable;
 * - `admin` is never delegable;
 * - system roles keep their slug and are never deleted;
 * - a delegable role never holds a non-delegable capability (set N).
 *
 * Each mutation runs in the privileged-identity serialized transaction, re-resolves
 * the actor inside it, writes its audit row in the same transaction and raises the
 * security revision of every holder whose authority changed.
 */
final class RoleDefinitionService
{
    public function __construct(
        private readonly SecurityAudit $audit,
        private readonly PermissionManager $permissions,
    ) {}

    /**
     * @param  array{name: string, slug: string, description?: string|null}  $attributes
     * @param  list<string>  $permissionSlugs
     */
    public function create(array $attributes, array $permissionSlugs, bool $delegable, Authenticatable $actor, ?bool $registrationEligible = null): Role
    {
        $role = null;

        $this->serialized($actor, 'rbac.role.create', null, function () use ($attributes, $permissionSlugs, $delegable, $actor, $registrationEligible, &$role): void {
            $role = new Role;
            $role->name = (string) $attributes['name'];
            $role->slug = (string) $attributes['slug'];
            $role->description = $attributes['description'] ?? null;
            $role->is_system = false;
            $role->save();

            $slugs = $this->applyPermissions($role, $permissionSlugs);
            $this->applyFlag($role, $delegable, $slugs, $actor);
            $this->applyRegistrationFlag($role, $registrationEligible ?? false, $slugs, $actor);

            $this->audit->recordMutation('rbac.role.create', SecurityActor::from($actor), 'role', (int) $role->getKey(), null, [
                'slug' => $role->slug,
                'permissions' => $slugs,
                'delegable' => $delegable,
                'registration_eligible' => (bool) $role->getAttribute(Role::REGISTRATION_ELIGIBLE),
            ]);
        });

        return $role;
    }

    /**
     * @param  array{name?: string, slug?: string, description?: string|null}  $attributes
     * @param  list<string>  $permissionSlugs
     */
    public function update(Role $role, array $attributes, array $permissionSlugs, bool $delegable, Authenticatable $actor, ?bool $registrationEligible = null): Role
    {
        $this->serialized($actor, 'rbac.role.update', (int) $role->getKey(), function () use ($role, $attributes, $permissionSlugs, $delegable, $actor, $registrationEligible): void {
            /** @var Role|null $fresh */
            $fresh = Role::query()->whereKey($role->getKey())->lockForUpdate()->first();

            if ($fresh === null) {
                throw new SecurityInvariantViolation(DelegationPolicy::ROLE_MISSING, 'The role no longer exists.');
            }

            $beforeSlugs = $this->currentSlugs($fresh);
            $before = ['slug' => $fresh->slug, 'name' => $fresh->name, 'permissions' => $beforeSlugs, 'delegable' => (bool) $fresh->getAttribute(Role::DELEGABLE_ASSIGNMENT), 'registration_eligible' => (bool) $fresh->getAttribute(Role::REGISTRATION_ELIGIBLE)];
            $eligibleBefore = $this->registration()->isEligible((int) $fresh->getKey());

            $fresh->name = (string) ($attributes['name'] ?? $fresh->name);
            $fresh->description = array_key_exists('description', $attributes) ? $attributes['description'] : $fresh->description;

            // System and protected roles keep their slug (request tampering cannot
            // rename them; renaming super-admin would bypass).
            if (! $fresh->is_system && ! (new DelegationPolicy($this->permissions))->isProtectedSlug((string) $fresh->slug) && isset($attributes['slug'])) {
                $fresh->slug = (string) $attributes['slug'];
            }

            $fresh->save();

            $slugs = $this->applyPermissions($fresh, $permissionSlugs);
            $this->applyFlag($fresh, $delegable, $slugs, $actor);

            if ($registrationEligible !== null) {
                $this->applyRegistrationFlag($fresh, $registrationEligible, $slugs, $actor);
            }

            // The configured registration role never silently becomes unsafe.
            $this->permissions->flushResolutionCache();
            $inUse = $this->registration()->mutationRefusal((int) $fresh->getKey(), $eligibleBefore);

            if ($inUse !== null) {
                $this->refuse($actor, 'rbac.role.update', (int) $fresh->getKey(), $inUse, 'This role receives public registrations; choose another registration role before making it ineligible.');
            }

            if ($registrationEligible === null && (bool) $fresh->getAttribute(Role::REGISTRATION_ELIGIBLE)
                && ($unsafe = (new \TheNguyen\CMS\Security\Registration\RegistrationRolePolicy($this->permissions))->unsafeAmong($slugs)) !== []) {
                // A flagged role never silently keeps its flag while gaining
                // a permission that is not registration-safe.
                $this->refuse($actor, 'rbac.role.registration_flag', (int) $fresh->getKey(), \TheNguyen\CMS\Security\Registration\RegistrationRolePolicy::UNSAFE_PERMISSION, 'A role that can receive public registrations cannot gain a permission that is not registration-safe ('.implode(', ', $unsafe).'). Clear the flag first.');
            }

            $after = ['slug' => $fresh->slug, 'name' => $fresh->name, 'permissions' => $slugs, 'delegable' => (bool) $fresh->getAttribute(Role::DELEGABLE_ASSIGNMENT), 'registration_eligible' => (bool) $fresh->getAttribute(Role::REGISTRATION_ELIGIBLE)];
            $role->setRawAttributes($fresh->getAttributes(), true);

            if ($before === $after) {
                return;
            }

            // A super-admin holder's effective authority is always "everything", so
            // re-syncing that role's rows changes no one's authority.
            if ($beforeSlugs !== $slugs && ! $fresh->isSuperAdmin()) {
                $this->bumpHolders((int) $fresh->getKey());
            }

            $this->audit->recordMutation('rbac.role.update', SecurityActor::from($actor), 'role', (int) $fresh->getKey(), $before, $after);
        });

        return $role;
    }

    public function delete(Role $role, Authenticatable $actor): void
    {
        $this->serialized($actor, 'rbac.role.delete', (int) $role->getKey(), function () use ($role, $actor): void {
            /** @var Role|null $fresh */
            $fresh = Role::query()->whereKey($role->getKey())->lockForUpdate()->first();

            if ($fresh === null) {
                return;
            }

            if ($fresh->is_system || $fresh->isSuperAdmin()) {
                throw new SecurityInvariantViolation('system_role', 'System roles cannot be deleted.');
            }

            $inUse = $this->registration()->mutationRefusal((int) $fresh->getKey(), $this->registration()->isEligible((int) $fresh->getKey()), true);

            if ($inUse !== null) {
                $this->refuse($actor, 'rbac.role.delete', (int) $fresh->getKey(), $inUse, 'This role receives public registrations; choose another registration role before deleting it.');
            }

            $before = ['slug' => $fresh->slug, 'permissions' => $this->currentSlugs($fresh), 'holders' => DB::table('cms_role_user')->where('role_id', $fresh->getKey())->count()];

            $this->bumpHolders((int) $fresh->getKey());
            DB::table('cms_role_user')->where('role_id', $fresh->getKey())->delete();
            DB::table('cms_role_permissions')->where('role_id', $fresh->getKey())->delete();
            $fresh->delete();

            $this->audit->recordMutation('rbac.role.delete', SecurityActor::from($actor), 'role', (int) $role->getKey(), $before, ['deleted' => true]);
        });
    }

    // ------------------------------------------------------------------

    /**
     * @param  list<string>  $requested
     * @return list<string> the role's permission slugs after the change
     */
    private function applyPermissions(Role $role, array $requested): array
    {
        if ($role->isSuperAdmin()) {
            // Invariant: the super-admin role always keeps every permission.
            $ids = Permission::query()->pluck('id')->all();
        } else {
            $slugs = array_values(array_unique(array_map('strval', $requested)));
            // A registered definition without a row yet is persisted first;
            // unregistered slugs are never created.
            $this->permissions->persist($slugs);
            $ids = Permission::query()->whereIn('slug', $slugs)->pluck('id')->all();
        }

        $role->permissions()->sync($ids);

        return $this->currentSlugs($role);
    }

    /**
     * @param  list<string>  $slugs
     */
    private function applyFlag(Role $role, bool $delegable, array $slugs, Authenticatable $actor): void
    {
        $policy = new DelegationPolicy($this->permissions);

        if (! $policy->flagColumnPresent()) {
            if ($delegable) {
                throw new SecurityInvariantViolation(DelegationPolicy::STATE_UNAVAILABLE, 'Delegated assignment is unavailable until the database is migrated.');
            }

            return;
        }

        if ($delegable && $policy->isProtectedSlug((string) $role->slug)) {
            $this->refuse($actor, 'rbac.role.flag', (int) $role->getKey(), DelegationPolicy::ROLE_PROTECTED, 'The Super Administrator and Administrator roles are never delegable.');
        }

        if ($delegable && $policy->nonDelegableAmong($slugs) !== []) {
            $this->refuse($actor, 'rbac.role.flag', (int) $role->getKey(), DelegationPolicy::ROLE_HAS_NON_DELEGABLE_CAPABILITY, 'A role holding a non-delegable permission ('.implode(', ', $policy->nonDelegableAmong($slugs)).') cannot be delegable.');
        }

        if ((bool) $role->getAttribute(Role::DELEGABLE_ASSIGNMENT) !== $delegable) {
            $role->forceFill([Role::DELEGABLE_ASSIGNMENT => $delegable])->save();
        }
    }

    /**
     * The registration-eligibility flag. Setting it
     * requires a non-protected role whose permissions are all registration-safe.
     *
     * @param  list<string>  $slugs
     */
    private function applyRegistrationFlag(Role $role, bool $eligible, array $slugs, Authenticatable $actor): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('cms_roles', Role::REGISTRATION_ELIGIBLE)) {
            if ($eligible) {
                throw new SecurityInvariantViolation(DelegationPolicy::STATE_UNAVAILABLE, 'Registration eligibility is unavailable until the database is migrated.');
            }

            return;
        }

        if ($eligible) {
            if ((new DelegationPolicy($this->permissions))->isProtectedSlug((string) $role->slug)) {
                $this->refuse($actor, 'rbac.role.registration_flag', (int) $role->getKey(), \TheNguyen\CMS\Security\Registration\RegistrationRolePolicy::PROTECTED_ROLE, 'The Super Administrator and Administrator roles can never receive public registrations.');
            }

            $unsafe = (new \TheNguyen\CMS\Security\Registration\RegistrationRolePolicy($this->permissions))->unsafeAmong($slugs);

            if ($unsafe !== []) {
                $this->refuse($actor, 'rbac.role.registration_flag', (int) $role->getKey(), \TheNguyen\CMS\Security\Registration\RegistrationRolePolicy::UNSAFE_PERMISSION, 'A role holding a permission that is not registration-safe ('.implode(', ', $unsafe).') cannot receive public registrations.');
            }
        }

        if ((bool) $role->getAttribute(Role::REGISTRATION_ELIGIBLE) !== $eligible) {
            $role->forceFill([Role::REGISTRATION_ELIGIBLE => $eligible])->save();
        }
    }

    private function registration(): \TheNguyen\CMS\Security\Registration\RegistrationRoleService
    {
        return app(\TheNguyen\CMS\Security\Registration\RegistrationRoleService::class);
    }

    /**
     * @return list<string>
     */
    private function currentSlugs(Role $role): array
    {
        $slugs = $role->permissions()->pluck('slug')->map(static fn ($slug): string => (string) $slug)->all();
        sort($slugs);

        return array_values(array_unique($slugs));
    }

    private function bumpHolders(int $roleId): void
    {
        foreach (DB::table('cms_role_user')->where('role_id', $roleId)->orderBy('user_id')->pluck('user_id') as $userId) {
            SecurityRevision::bump((int) $userId);
        }
    }

    /**
     * Authorize (re-resolved inside the lock) and run the mutation. A refusal
     * is audited after the rollback.
     */
    private function serialized(Authenticatable $actor, string $action, ?int $roleId, \Closure $mutation): void
    {
        try {
            SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, function () use ($actor, $action, $roleId, $mutation): void {
                $this->permissions->flushResolutionCache();

                if (! $this->permissions->isSuperAdmin($actor)) {
                    $this->refuse($actor, $action, $roleId, 'not_super_admin', 'Only a Super Administrator can change role definitions.');
                }

                if (! RecentAuthentication::isValidFor($actor)) {
                    $this->refuse($actor, $action, $roleId, 'reauth_required', 'Confirm your password first (recent authentication is required to change role definitions).');
                }

                $mutation();
            });
        } catch (SecurityInvariantViolation $e) {
            $denial = $e->takePendingDenial();

            if ($denial !== null) {
                $this->audit->recordDenial($denial['action'], $denial['actor'], 'role', $denial['target_id'], $denial['reason']);
            }

            throw $e;
        } finally {
            $this->permissions->flushResolutionCache();
        }
    }

    private function refuse(Authenticatable $actor, string $action, ?int $roleId, string $reason, string $message): never
    {
        throw (new SecurityInvariantViolation($reason, $message))->withPendingDenial([
            'action' => $action,
            'actor' => SecurityActor::from($actor),
            'target_id' => $roleId,
            'reason' => $reason,
        ]);
    }
}
