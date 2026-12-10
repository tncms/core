<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Identity;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\Rbac\DelegationPolicy;
use TheNguyen\CMS\Security\RecentAuthentication;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityAudit;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Security\SecurityRevision;
use TheNguyen\CMS\Security\SerializedTransaction;
use TheNguyen\CMS\Security\SystemContext;

/**
 * The single authority for the protected `super-admin` role
 * (grants, Super Admin targets and the last-Super-Admin rule).
 *
 * - Granting or removing `super-admin` requires an effective Super Admin actor, or
 *   a {@see SystemContext} carrying the bootstrap/recovery capability (installer,
 *   trusted CLI). E-mail addresses confer nothing.
 * - Every mutation that can reduce the set of effective Super Admins runs inside a
 *   {@see SerializedTransaction} on the privileged-identity lock and re-counts the
 *   remaining Super Admins INSIDE that transaction; it aborts at zero.
 * - Each committed mutation writes its audit row in the same transaction and
 *   raises the target's security revision (other sessions are invalidated).
 *
 * Adds the delegation model ({@see DelegationPolicy}):
 * - privileged identities (holders of `super-admin`, `admin` or any role with a
 *   non-delegable capability) are managed by effective Super Admins only, with
 *   recent authentication;
 * - a delegated actor assigns or removes only delegable, non-privileged roles
 *   within its own authority, on in-scope targets other than itself;
 * - account create/update and role changes run in one serialized transaction that
 *   re-resolves the actor, writes the audit row and raises security revisions.
 */
final class PrivilegedIdentityService
{
    private ?DelegationPolicy $policy = null;

    public function __construct(private readonly SecurityAudit $audit) {}

    public function delegation(): DelegationPolicy
    {
        return $this->policy ??= new DelegationPolicy(app('cms.permission'));
    }

    public function isPrivilegedIdentity(Model $target): bool
    {
        return $this->delegation()->isPrivilegedIdentity((int) $target->getKey());
    }

    public function isEffectiveSuperAdmin(?Authenticatable $user): bool
    {
        return app('cms.permission')->isSuperAdmin($user);
    }

    /**
     * Whether $actor may change $target's identity (e-mail, password, roles) or
     * delete it. Privileged identities are reserved to Super Admin actors and
     * trusted recovery contexts; a delegated actor manages only in-scope targets
     * UI gate only: every mutation re-checks inside its transaction.
     */
    public function mayManage(Authenticatable|SystemContext|null $actor, Model $target): bool
    {
        $privileged = $this->isPrivilegedIdentity($target);

        if ($actor instanceof SystemContext) {
            return ! $privileged || $actor->allows(SystemContext::CAP_IDENTITY_RECOVERY);
        }

        if ($actor === null) {
            return ! $privileged;
        }

        if ($this->isEffectiveSuperAdmin($actor)) {
            return true;
        }

        return $this->delegation()->delegatedTargetRefusal($actor, (int) $target->getKey()) === null;
    }

    /**
     * Role ids the actor may offer in the user form (Super Admin: all).
     *
     * @return list<int>|null null = no restriction
     */
    public function assignableRoleIds(?Authenticatable $actor): ?array
    {
        if ($actor !== null && $this->isEffectiveSuperAdmin($actor)) {
            return null;
        }

        return $this->delegation()->delegableRoleIdsFor($actor);
    }

    public function grantSuperAdmin(Model $target, Authenticatable|SystemContext $actor, string $reason = 'grant'): void
    {
        $roleId = $this->superAdminRoleId();

        $this->serialized(function () use ($target, $actor, $roleId, $reason): void {
            $this->assertMayChangeProtectedRole($actor, $target, 'identity.super_admin.grant');
            $this->assertRecentAuthentication($actor, 'identity.super_admin.grant', $target);
            $this->assertActorStillAuthorized($actor);

            $exists = DB::table('cms_role_user')->where('role_id', $roleId)->where('user_id', $target->getKey())->exists();

            if ($exists) {
                return;
            }

            DB::table('cms_role_user')->insert([
                'role_id' => $roleId,
                'user_id' => $target->getKey(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            SecurityRevision::bump((int) $target->getKey());
            $this->audit->recordMutation('identity.super_admin.grant', SecurityActor::from($actor), 'user', (int) $target->getKey(), ['super_admin' => false], ['super_admin' => true], $reason);
        });
    }

    public function revokeSuperAdmin(Model $target, Authenticatable|SystemContext $actor, string $reason = 'revoke'): void
    {
        $roleId = $this->superAdminRoleId();

        $this->serialized(function () use ($target, $actor, $roleId, $reason): void {
            $this->assertMayChangeProtectedRole($actor, $target, 'identity.super_admin.revoke');
            $this->assertRecentAuthentication($actor, 'identity.super_admin.revoke', $target);
            $this->assertActorStillAuthorized($actor);

            $holds = DB::table('cms_role_user')->where('role_id', $roleId)->where('user_id', $target->getKey())->exists();

            if (! $holds) {
                return;
            }

            $this->assertNotLastSuperAdmin([(int) $target->getKey()], $actor, 'identity.super_admin.revoke');

            DB::table('cms_role_user')->where('role_id', $roleId)->where('user_id', $target->getKey())->delete();

            SecurityRevision::bump((int) $target->getKey());
            $this->audit->recordMutation('identity.super_admin.revoke', SecurityActor::from($actor), 'user', (int) $target->getKey(), ['super_admin' => true], ['super_admin' => false], $reason);
        });
    }

    /**
     * Replace a user's role set (admin user form). Super Admin membership follows
     * the grant/revoke rules; every other change follows the delegation model.
     * One serialized transaction: authorization re-resolved, audit, revision.
     *
     * @param  array<int, int|string>  $roleIds
     */
    public function syncRoles(Model $target, array $roleIds, Authenticatable|SystemContext|null $actor, string $permission = 'users.edit'): void
    {
        $this->serialized(function () use ($target, $actor, $roleIds, $permission): void {
            $this->applyRoles($target, $roleIds, $actor, $permission, 'roles_sync');
        });
    }

    /**
     * Create an account and its roles through the authority (admin user form).
     * $create persists the user row; it runs only after the role set was
     * authorized, inside the same transaction.
     *
     * @param  \Closure(): Model  $create
     * @param  array<int, int|string>  $roleIds
     */
    public function createAccount(\Closure $create, array $roleIds, Authenticatable $actor): Model
    {
        $created = null;

        $this->serialized(function () use ($create, $roleIds, $actor, &$created): void {
            $this->assertActorHolds($actor, 'users.create', 'identity.account.create', null);
            $wanted = $this->normalizeRoleIds($roleIds);
            $this->authorizeRoleChange(null, $wanted, [], $actor, 'identity.account.create');

            /** @var Model $user */
            $user = $create();
            $user->roles()->sync($wanted);
            $created = $user;

            $this->audit->recordMutation('identity.account.create', SecurityActor::from($actor), 'user', (int) $user->getKey(), null, [
                'email' => SecurityAudit::hashIdentifier((string) $user->getAttribute('email')),
                'roles' => $this->roleSlugs($wanted),
            ]);

            if (in_array($this->superAdminRoleId(), $wanted, true)) {
                $this->audit->recordMutation('identity.super_admin.grant', SecurityActor::from($actor), 'user', (int) $user->getKey(), ['super_admin' => false], ['super_admin' => true], 'account_create');
            }
        });

        return $created;
    }

    /**
     * Update an account's attributes and (optionally) its roles through the
     * authority. Privileged targets: effective Super Admin with recent
     * authentication only. Delegated actors: in-scope targets only.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, int|string>|null  $roleIds  null = roles unchanged
     */
    public function updateAccount(Model $target, array $attributes, ?array $roleIds, Authenticatable $actor): Model
    {
        $this->serialized(function () use ($target, $attributes, $roleIds, $actor): void {
            $this->assertActorHolds($actor, 'users.edit', 'identity.account.update', $target);

            $fresh = $target->newQuery()->whereKey($target->getKey())->lockForUpdate()->first();

            if ($fresh === null) {
                throw new SecurityInvariantViolation('target_missing', 'The account no longer exists.');
            }

            $privileged = $this->isPrivilegedIdentity($fresh);

            if (! $this->isEffectiveSuperAdmin($actor)) {
                $refusal = $privileged ? DelegationPolicy::TARGET_PRIVILEGED : $this->delegation()->delegatedTargetRefusal($actor, (int) $fresh->getKey());

                if ($refusal !== null) {
                    $this->deny($actor, 'identity.account.update', $fresh, $refusal);
                }
            }

            $fresh->fill($attributes);
            $dirty = array_keys($fresh->getDirty());

            $security = array_values(array_intersect($dirty, ['email', 'password']));
            $self = (int) $fresh->getKey() === (int) $actor->getAuthIdentifier();

            // Privileged targets, and one's own credentials (a hijacked session
            // must not be able to lock the owner out), need recent authentication.
            if (($dirty !== [] && $privileged) || ($self && $security !== [])) {
                $this->assertRecentAuthentication($actor, 'identity.account.update', $fresh);
            }

            // Roles first: a credential save raises the revision, which would
            // invalidate the actor's own confirmation for the role check.
            if ($roleIds !== null) {
                $this->applyRoles($fresh, $roleIds, $actor, 'users.edit', 'account_update');
            }

            $beforeEmail = (string) $fresh->getOriginal('email');
            $fresh->save();

            if ($security !== []) {
                $this->audit->recordMutation(
                    'identity.account.update',
                    SecurityActor::from($actor),
                    'user',
                    (int) $fresh->getKey(),
                    ['email' => SecurityAudit::hashIdentifier($beforeEmail)],
                    ['email' => SecurityAudit::hashIdentifier((string) $fresh->getAttribute('email')), 'changed' => $security],
                    $privileged ? 'privileged_target' : null,
                );
            }

            $target->setRawAttributes($fresh->getAttributes(), true);
        });

        return $target;
    }

    /**
     * @param  array<int, int|string>  $roleIds
     */
    private function applyRoles(Model $target, array $roleIds, Authenticatable|SystemContext|null $actor, string $permission, string $reason): void
    {
        $superRoleId = $this->superAdminRoleId();
        $wanted = $this->normalizeRoleIds($roleIds);
        $current = $this->normalizeRoleIds(DB::table('cms_role_user')->where('user_id', $target->getKey())->pluck('role_id')->all());

        $added = array_values(array_diff($wanted, $current));
        $removed = array_values(array_diff($current, $wanted));

        if ($added === [] && $removed === []) {
            return;
        }

        if ($actor instanceof Authenticatable) {
            $this->assertActorHolds($actor, $permission, 'identity.roles.sync', $target);
        }

        $this->authorizeRoleChange($target, $added, $removed, $actor, 'identity.roles.sync');

        $target->roles()->sync($wanted);
        SecurityRevision::bump((int) $target->getKey());

        $this->audit->recordMutation(
            'identity.roles.sync',
            SecurityActor::from($actor),
            'user',
            (int) $target->getKey(),
            ['roles' => $this->roleSlugs($current)],
            ['roles' => $this->roleSlugs($wanted)],
            $reason,
        );

        $hadSuper = in_array($superRoleId, $current, true);
        $wantsSuper = in_array($superRoleId, $wanted, true);

        if ($hadSuper !== $wantsSuper) {
            $this->audit->recordMutation(
                $wantsSuper ? 'identity.super_admin.grant' : 'identity.super_admin.revoke',
                SecurityActor::from($actor),
                'user',
                (int) $target->getKey(),
                ['super_admin' => $hadSuper],
                ['super_admin' => $wantsSuper],
                $reason,
            );
        }
    }

    /**
     * Authorize adding/removing roles, inside the serialized transaction.
     *
     * @param  list<int>  $added
     * @param  list<int>  $removed
     */
    private function authorizeRoleChange(?Model $target, array $added, array $removed, Authenticatable|SystemContext|null $actor, string $action): void
    {
        $superRoleId = $this->superAdminRoleId();
        $changed = array_values(array_unique(array_merge($added, $removed)));
        $policy = $this->delegation();
        $touchesSuper = in_array($superRoleId, $changed, true);
        $touchesPrivileged = $touchesSuper || array_filter($changed, static fn (int $id): bool => $policy->isPrivilegedRole($id)) !== [];
        $privilegedTarget = $target !== null && $this->isPrivilegedIdentity($target);

        if ($actor instanceof SystemContext) {
            if ($touchesSuper && ! $this->actorMayChangeProtectedRole($actor)) {
                $this->deny($actor, $action, $target, 'not_super_admin');
            }

            if ($target !== null && in_array($superRoleId, $removed, true)) {
                $this->assertNotLastSuperAdmin([(int) $target->getKey()], $actor, 'identity.super_admin.revoke');
            }

            return;
        }

        if ($actor === null) {
            // Trusted PHP without an actor: never privileged roles or targets.
            if ($touchesPrivileged || $privilegedTarget) {
                $this->deny(null, $action, $target, $touchesSuper ? 'not_super_admin' : DelegationPolicy::TARGET_PRIVILEGED);
            }

            return;
        }

        $this->flush();

        if ($this->isEffectiveSuperAdmin($actor)) {
            if ($touchesPrivileged || $privilegedTarget) {
                $this->assertRecentAuthentication($actor, $touchesSuper ? 'identity.super_admin.change' : $action, $target);
            }

            if ($target !== null && in_array($superRoleId, $removed, true)) {
                $this->assertNotLastSuperAdmin([(int) $target->getKey()], $actor, 'identity.super_admin.revoke');
            }

            return;
        }

        if ($touchesSuper) {
            $this->deny($actor, in_array($superRoleId, $added, true) ? 'identity.super_admin.grant' : 'identity.super_admin.revoke', $target, 'not_super_admin');
        }

        if ($target !== null) {
            if ((int) $target->getKey() === (int) $actor->getAuthIdentifier()) {
                $this->deny($actor, $action, $target, DelegationPolicy::TARGET_SELF);
            }

            $refusal = $privilegedTarget ? DelegationPolicy::TARGET_PRIVILEGED : $policy->delegatedTargetRefusal($actor, (int) $target->getKey());

            if ($refusal !== null) {
                $this->deny($actor, $action, $target, $refusal);
            }
        }

        $actorSlugs = app('cms.permission')->authorityOf($actor)['slugs'];

        foreach ($changed as $roleId) {
            $refusal = $policy->delegatedRoleRefusal($roleId, $actorSlugs);

            if ($refusal !== null) {
                $this->deny($actor, $action, $target, $refusal);
            }
        }
    }

    /**
     * Re-resolved inside the transaction: the actor still holds $permission (an
     * effective Super Admin holds every permission).
     */
    private function assertActorHolds(Authenticatable $actor, string $permission, string $action, ?Model $target): void
    {
        $this->flush();

        if (! app('cms.permission')->userCan($actor, $permission)) {
            $this->deny($actor, $action, $target, 'not_authorized');
        }
    }

    /**
     * @param  array<int, mixed>  $roleIds
     * @return list<int>
     */
    private function normalizeRoleIds(array $roleIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $roleIds)));
        sort($ids);

        return $ids;
    }

    /**
     * @param  list<int>  $roleIds
     * @return list<string>
     */
    private function roleSlugs(array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        return DB::table('cms_roles')->whereIn('id', $roleIds)->orderBy('slug')->pluck('slug')->map(static fn ($slug): string => (string) $slug)->all();
    }

    /**
     * Called by the user deletion authority inside its transaction (after the
     * target row is locked): refuses deleting a Super Admin by a non-Super-Admin
     * actor and deleting the last effective Super Admin.
     *
     * @param  list<int>  $targetIds
     */
    public function assertDeletionAllowed(array $targetIds, ?Authenticatable $actor): void
    {
        SerializedTransaction::lockWithin(SerializedTransaction::PRIVILEGED_IDENTITY);
        $privilegedTargets = $this->delegation()->privilegedAmong($targetIds);
        // Every Super Admin is privileged: one bounded lookup when no target is.
        $superTargets = $privilegedTargets === [] ? [] : $this->superAdminIdsAmong($privilegedTargets);

        if ($actor === null) {
            // A deletion without an actor (job, plugin code) is refused for
            // privileged targets: use cms:security:revoke-super-admin first.
            if ($privilegedTargets !== []) {
                $this->deny(null, 'identity.user.delete', null, 'protected_account', $privilegedTargets[0]);
            }

            return;
        }

        // Re-resolved inside the lock: a decision taken earlier in the request is
        // not reused after a concurrent demotion.
        $this->flush();

        if (! $this->isEffectiveSuperAdmin($actor)) {
            if ($privilegedTargets !== []) {
                $this->deny($actor, 'identity.user.delete', null, 'protected_account', $privilegedTargets[0]);
            }

            $actorId = (int) $actor->getAuthIdentifier();
            $onlySelf = array_diff($targetIds, [$actorId]) === [];

            // users.delete on in-scope ordinary targets only;
            // deleting one's own ordinary account (self-service) needs no permission.
            if (! $onlySelf && ! app('cms.permission')->userCan($actor, 'users.delete')) {
                $this->deny($actor, 'identity.user.delete', null, 'not_authorized', $targetIds[0] ?? null);
            }

            foreach ($targetIds as $id) {
                if ($id === $actorId) {
                    continue; // deleting one's own ordinary account widens no authority
                }

                $refusal = $this->delegation()->delegatedTargetRefusal($actor, $id);

                if ($refusal !== null) {
                    $this->deny($actor, 'identity.user.delete', null, $refusal, $id);
                }
            }

            $this->auditOrdinaryDeletions($targetIds, $actor);

            return;
        }

        $this->auditOrdinaryDeletions(array_values(array_diff($targetIds, $privilegedTargets)), $actor);

        if ($privilegedTargets === []) {
            return;
        }

        $this->assertRecentAuthentication($actor, 'identity.user.delete', null, $privilegedTargets[0]);

        if ($superTargets !== []) {
            $this->assertNotLastSuperAdmin($superTargets, $actor, 'identity.user.delete');
            $this->audit->recordMutation('identity.super_admin.delete', SecurityActor::from($actor), 'user', $superTargets[0], ['super_admin' => true], ['deleted' => true], count($superTargets) > 1 ? 'batch' : null);
        }

        foreach (array_diff($privilegedTargets, $superTargets) as $id) {
            $this->audit->recordMutation('identity.privileged.delete', SecurityActor::from($actor), 'user', (int) $id, ['privileged' => true], ['deleted' => true], count($privilegedTargets) > 1 ? 'batch' : null);
        }
    }

    /**
     * An attributed deletion of an ordinary account commits with its audit row.
     *
     * @param  list<int>  $ids
     */
    private function auditOrdinaryDeletions(array $ids, Authenticatable $actor): void
    {
        foreach ($ids as $id) {
            $this->audit->recordMutation('identity.user.delete', SecurityActor::from($actor), 'user', (int) $id, ['exists' => true], ['deleted' => true], count($ids) > 1 ? 'batch' : null);
        }
    }

    /**
     * Number of effective Super Admins (role holders). Call inside a serialized
     * transaction for decisions.
     */
    public function superAdminCount(): int
    {
        return (int) DB::table('cms_role_user')
            ->join('cms_roles', 'cms_roles.id', '=', 'cms_role_user.role_id')
            ->join('users', 'users.id', '=', 'cms_role_user.user_id')
            ->where('cms_roles.slug', Role::SUPER_ADMIN)
            ->distinct()
            ->count('cms_role_user.user_id');
    }

    public function targetIsSuperAdmin(Model $target): bool
    {
        return $this->superAdminIdsAmong([(int) $target->getKey()]) !== [];
    }

    // ------------------------------------------------------------------

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function superAdminIdsAmong(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('cms_role_user')
            ->join('cms_roles', 'cms_roles.id', '=', 'cms_role_user.role_id')
            ->where('cms_roles.slug', Role::SUPER_ADMIN)
            ->whereIn('cms_role_user.user_id', $ids)
            ->orderBy('cms_role_user.user_id')
            ->pluck('cms_role_user.user_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $leavingIds
     */
    private function assertNotLastSuperAdmin(array $leavingIds, Authenticatable|SystemContext|null $actor, string $action): void
    {
        // Joined with users: cms_role_user.user_id has no FK, so a deleted account
        // can leave an orphan role row that must never count as a Super Admin.
        $remaining = (int) DB::table('cms_role_user')
            ->join('cms_roles', 'cms_roles.id', '=', 'cms_role_user.role_id')
            ->join('users', 'users.id', '=', 'cms_role_user.user_id')
            ->where('cms_roles.slug', Role::SUPER_ADMIN)
            ->whereNotIn('cms_role_user.user_id', $leavingIds)
            ->distinct()
            ->count('cms_role_user.user_id');

        if ($remaining < 1) {
            $this->deny($actor, $action, null, 'last_super_admin', $leavingIds[0] ?? null);
        }
    }

    private function assertMayChangeProtectedRole(Authenticatable|SystemContext $actor, Model $target, string $action): void
    {
        if (! $this->actorMayChangeProtectedRole($actor)) {
            $this->deny($actor, $action, $target, 'not_super_admin');
        }
    }

    private function actorMayChangeProtectedRole(Authenticatable|SystemContext|null $actor): bool
    {
        if ($actor instanceof SystemContext) {
            return $actor->allows(SystemContext::CAP_IDENTITY_BOOTSTRAP) || $actor->allows(SystemContext::CAP_IDENTITY_RECOVERY);
        }

        return $actor !== null && $this->isEffectiveSuperAdmin($actor);
    }

    /**
     * A user actor needs a recent, session-bound password confirmation for
     * Super Admin identity changes. Trusted system contexts (installer, CLI) are
     * infrastructure trust and do not re-authenticate.
     */
    public function assertRecentAuthentication(Authenticatable|SystemContext|null $actor, string $action, ?Model $target = null, ?int $targetId = null): void
    {
        if ($actor instanceof SystemContext) {
            return;
        }

        if (! RecentAuthentication::isValidFor($actor)) {
            $this->deny($actor, $action, $target, 'reauth_required', $targetId);
        }
    }

    /**
     * Re-resolve a user actor's authority inside the serialized transaction, so a
     * decision taken earlier in the request is not reused after a concurrent
     * demotion.
     */
    private function assertActorStillAuthorized(Authenticatable|SystemContext|null $actor): void
    {
        if (! $actor instanceof Authenticatable) {
            return;
        }

        app('cms.permission')->flushResolutionCache();

        if (! $this->isEffectiveSuperAdmin($actor)) {
            $this->deny($actor, 'identity.super_admin.change', null, 'actor_revoked');
        }
    }

    /**
     * Run inside the privileged-identity serialized transaction; a refusal is
     * audited after the rollback (a denial row written inside the transaction
     * would be discarded with it).
     */
    private function serialized(\Closure $callback): void
    {
        try {
            SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, $callback);
        } catch (SecurityInvariantViolation $e) {
            $this->recordPendingDenial($e);

            throw $e;
        } finally {
            $this->flush();
        }
    }

    /**
     * For authorities that own their transaction (user deletion): call after
     * rolling back.
     */
    public function recordPendingDenial(SecurityInvariantViolation $e): void
    {
        $denial = $e->takePendingDenial();

        if ($denial !== null) {
            $this->audit->recordDenial($denial['action'], $denial['actor'], 'user', $denial['target_id'], $denial['reason']);
        }
    }

    private function deny(Authenticatable|SystemContext|null $actor, string $action, ?Model $target, string $reason, ?int $targetId = null): never
    {
        $id = $target !== null ? (int) $target->getKey() : $targetId;
        $denial = ['action' => $action, 'actor' => SecurityActor::from($actor), 'target_id' => $id, 'reason' => $reason];

        if (\Illuminate\Support\Facades\DB::transactionLevel() === 0) {
            $this->audit->recordDenial($action, $denial['actor'], 'user', $id, $reason);
            $denial = null;
        }

        $e = new SecurityInvariantViolation($reason, match ($reason) {
            'last_super_admin' => 'At least one Super Administrator must remain.',
            'protected_account' => 'Only a Super Administrator can change or delete a privileged account.',
            'actor_revoked' => 'Your Super Administrator authority changed; reload and try again.',
            'reauth_required' => 'Confirm your password first (recent authentication is required for privileged identity changes).',
            'not_authorized' => 'You are not allowed to perform this change.',
            DelegationPolicy::TARGET_SELF => 'You cannot change your own roles.',
            DelegationPolicy::TARGET_EXCEEDS_ACTOR => 'This account has permissions beyond your own; only a Super Administrator can manage it.',
            DelegationPolicy::ROLE_MISSING => 'A selected role does not exist.',
            DelegationPolicy::ROLE_PROTECTED, DelegationPolicy::ROLE_HAS_NON_DELEGABLE_CAPABILITY => 'Only a Super Administrator can assign or remove this role.',
            DelegationPolicy::ROLE_NOT_DELEGABLE => 'This role is not enabled for delegated assignment; ask a Super Administrator.',
            DelegationPolicy::ROLE_EXCEEDS_ACTOR => 'This role grants permissions beyond your own.',
            DelegationPolicy::STATE_UNAVAILABLE => 'The permission state could not be verified; nothing was changed.',
            'target_missing' => 'The account no longer exists.',
            default => 'Only a Super Administrator can grant or remove the Super Administrator role.',
        });

        throw $denial === null ? $e : $e->withPendingDenial($denial);
    }

    private function superAdminRoleId(): int
    {
        $id = Role::query()->where('slug', Role::SUPER_ADMIN)->value('id');

        if ($id === null) {
            throw new SecurityInvariantViolation('super_admin_role_missing', 'The super-admin role is missing; run php artisan cms:security:recover.');
        }

        return (int) $id;
    }

    private function flush(): void
    {
        app('cms.permission')->flushResolutionCache();
    }
}
