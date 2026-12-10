<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use TheNguyen\CMS\Security\Rbac\CorePermissionClassification;
use Illuminate\Support\Facades\Schema;
use TheNguyen\CMS\Models\Permission;
use TheNguyen\CMS\Models\Role;

/**
 * Permission registry + authorization resolver (v1.0.0-beta.3).
 *
 * Holds the canonical list of permission slugs (declared in code, registered in
 * the constructor and extensible at runtime by plugins) and answers "can this
 * user do X?". The rules live here and nowhere else:
 *
 *   1. **Fail closed**. When the RBAC state is
 *      missing, empty, inconsistent (no super-admin role) or unreadable, nothing
 *      is granted. Fresh installation and recovery do not use this path: the
 *      installer and the trusted `cms:security:*` commands act through an
 *      explicit {@see \TheNguyen\CMS\Security\SystemContext}.
 *   2. **Super-admin bypass.** A user holding the protected "super-admin" role is
 *      granted everything. E-mail addresses confer nothing
 *      `cms.super_admin_emails` is read only by the
 *      upgrade preflight.
 *   3. Otherwise the user is granted a permission only if one of their roles has
 *      it in cms_role_permissions.
 *
 * Resolution is memoised per user for the request (the manager is a singleton),
 * and every database touch is guarded so a missing table can never 500 — it
 * denies instead.
 */
class PermissionManager
{
    /**
     * Registered permissions, keyed by slug.
     *
     * @var array<string, array{slug: string, name: string, group: ?string, description: ?string}>
     */
    private array $registered = [];

    /**
     * Per-request resolution cache, keyed by user id:
     * ['super' => bool, 'slugs' => array<int, string>].
     *
     * @var array<int, array{super: bool, slugs: array<int, string>}>
     */
    private array $resolveCache = [];

    private ?bool $initialized = null;

    public const CORE_OWNER = 'core';

    /**
     * Set N: Core capabilities that no role edit or
     * delegated assignment can confer. They take precedence over any extension
     * registration. Holding a role that contains one makes an account a
     * privileged identity. The operations behind them check for a Super
     * Administrator directly.
     */
    public const CORE_NON_DELEGABLE = CorePermissionClassification::NON_DELEGABLE;

    /**
     * The authoritative delegation classification of
     * every other Core-owned permission. Core permissions are classified here, in
     * code, never by the source of a registration: a host, theme or plugin slug
     * that declares nothing stays unknown.
     */
    public const CORE_DELEGABLE = CorePermissionClassification::DELEGABLE;

    /**
     * The only Core permissions that may be part of a
     * public-registration role. Every other Core permission is registration-unsafe.
     */
    public const CORE_REGISTRATION_SAFE = CorePermissionClassification::REGISTRATION_SAFE;

    /** Slug prefixes that are never registration-safe, whoever registers them. */
    private const REGISTRATION_PROHIBITED_PREFIXES = [
        'admin.', 'users.', 'roles.', 'settings.', 'plugins.', 'themes.', 'theme_options.', 'system.',
        'trusted_scripts.', 'content.authority.', 'content.ownership.', 'profile_fields.', 'security.',
    ];

    /** Durable registration-safety metadata column (independent of delegation). */
    public const REGISTRATION_COLUMN = 'registration';

    public const REGISTRATION_SAFE = 'safe';

    public const REGISTRATION_UNSAFE = 'unsafe';

    /** @var array<string, bool> slug => explicit `registrationSafe` declaration */
    private array $declaredRegistration = [];

    /** @var array<string, string|null>|null slug => persisted registration class */
    private ?array $persistedRegistration = null;

    private bool $persistedRegistrationReadable = false;

    /** @var array<string, true> extension slugs registered as non-delegable */
    private array $nonDelegable = [];

    /**
     * Durable delegation metadata in
     * `cms_permissions.delegation`. Classes: delegable, non_delegable, unknown.
     */
    public const DELEGATION_COLUMN = 'delegation';

    public const DELEGABLE = 'delegable';

    public const NON_DELEGABLE = 'non_delegable';

    public const UNKNOWN = 'unknown';

    /** @var array<string, true> extension slugs explicitly registered with `nonDelegable: false` */
    private array $declaredDelegable = [];

    /** @var array<string, string|null>|null slug => persisted class; null = not loaded */
    private ?array $persistedDelegation = null;

    private bool $persistedDelegationReadable = false;

    /** @var array<string, string> slug => owner */
    private array $owners = [];

    /** @var list<array{slug: string, owner: string, reason: string}> */
    private array $diagnostics = [];

    private bool $registeringCore = false;

    public function __construct()
    {
        $this->registeringCore = true;

        try {
            $this->registerCorePermissions();
        } finally {
            $this->registeringCore = false;
        }
    }

    // ---------------------------------------------------------------------
    // Registry
    // ---------------------------------------------------------------------

    /**
     * Register (or overwrite) a permission in the in-memory registry. Plugins
     * call this from their service provider to add permissions; nothing is
     * persisted until syncDefaults() runs.
     */
    public function register(string $slug, string $name, ?string $group = null, ?string $description = null, ?bool $nonDelegable = null, ?bool $registrationSafe = null): void
    {
        if ($slug === '') {
            return;
        }

        // Definition ownership: a slug
        // belongs to whoever registered it first (Core or a plugin, derived from
        // the calling file); another owner can never redefine it.
        $owner = $this->registeringCore ? self::CORE_OWNER : $this->callerOwner();
        $existing = $this->owners[$slug] ?? null;

        if ($existing !== null && $existing !== $owner) {
            $this->diagnostics[] = ['slug' => $slug, 'owner' => $owner, 'reason' => 'owned by '.$existing];

            return;
        }

        $this->owners[$slug] = $owner;

        // Optional security metadata. It restricts this
        // process at once and becomes durable when the trusted lifecycle persists
        // the slug (persist / syncDefaults); it can tighten, never relax, what is
        // persisted. A registration that declares nothing (null) stays unknown,
        // whatever its source (plugin, theme, host): only an explicit
        // `nonDelegable: false` / `registrationSafe: true` classifies it. Core
        // slugs are classified in code and ignore these declarations.
        if ($nonDelegable === true) {
            $this->nonDelegable[$slug] = true;
        } elseif ($nonDelegable === false) {
            $this->declaredDelegable[$slug] = true;
        }

        if ($registrationSafe !== null) {
            $this->declaredRegistration[$slug] = $registrationSafe;
        }

        $this->registered[$slug] = [
            'slug' => $slug,
            'name' => $name,
            'group' => $group,
            'description' => $description,
        ];
    }

    /**
     * Whether a permission slug belongs to the non-delegable
     * set N (Core list, or an extension registration with `nonDelegable: true`).
     */
    public function isNonDelegable(string $slug): bool
    {
        return $this->delegationClassOf($slug) !== self::DELEGABLE;
    }

    /**
     * The authoritative delegation class of a slug.
     * Order: Core set N (code) > in-process non-delegable registration >
     * persisted metadata > unknown. The stricter source always wins; registration
     * without persisted metadata is not durable and stays unknown. Unknown (no
     * row, no value, unreadable column) is never delegable. Permission USAGE
     * (userCan) is unaffected: this only governs delegation.
     */
    public function delegationClassOf(string $slug): string
    {
        if (in_array($slug, self::CORE_NON_DELEGABLE, true) || isset($this->nonDelegable[$slug])) {
            return self::NON_DELEGABLE;
        }

        $persisted = $this->persistedDelegation()[$slug] ?? null;

        return $persisted === self::NON_DELEGABLE || $persisted === self::DELEGABLE ? $persisted : self::UNKNOWN;
    }

    /**
     * Whether a permission may be part of a
     * public-registration role. Independent of delegation, but never weaker:
     * a non-delegable or unknown-delegation permission is never registration-safe.
     */
    public function isRegistrationSafe(string $slug): bool
    {
        return $this->registrationClassOf($slug) === self::REGISTRATION_SAFE;
    }

    /**
     * Registration class of a slug: 'safe', 'unsafe' or 'unknown'. Order:
     * delegation (non-delegable or unknown is never safe) > Core classification
     * (code) > prohibited namespaces > in-process `registrationSafe: false` >
     * persisted metadata > unknown. Unknown is never safe.
     */
    public function registrationClassOf(string $slug): string
    {
        $delegation = $this->delegationClassOf($slug);

        if ($delegation !== self::DELEGABLE) {
            return $delegation === self::NON_DELEGABLE ? self::REGISTRATION_UNSAFE : self::UNKNOWN;
        }

        if ($this->isCoreClassified($slug)) {
            return in_array($slug, self::CORE_REGISTRATION_SAFE, true) ? self::REGISTRATION_SAFE : self::REGISTRATION_UNSAFE;
        }

        foreach (self::REGISTRATION_PROHIBITED_PREFIXES as $prefix) {
            if (str_starts_with($slug, $prefix)) {
                return self::REGISTRATION_UNSAFE;
            }
        }

        if (($this->declaredRegistration[$slug] ?? null) === false) {
            return self::REGISTRATION_UNSAFE;
        }

        $persisted = $this->persistedRegistration()[$slug] ?? null;

        return $persisted === self::REGISTRATION_SAFE || $persisted === self::REGISTRATION_UNSAFE ? $persisted : self::UNKNOWN;
    }

    /** Whether Core classifies the slug in code (set N or the Core delegable list). */
    public function isCoreClassified(string $slug): bool
    {
        return in_array($slug, self::CORE_NON_DELEGABLE, true) || in_array($slug, self::CORE_DELEGABLE, true);
    }

    /**
     * The delegation class a trusted registration persists for a registered slug.
     * Core slugs: their code classification. Any other slug (plugin, theme, host):
     * non-delegable on `nonDelegable: true`, delegable only on an explicit
     * `nonDelegable: false`, otherwise nothing (null: the row stays unknown). The
     * ratchet (never relax non_delegable) is enforced by the conditional write.
     */
    private function classToPersist(string $slug): ?string
    {
        if (in_array($slug, self::CORE_NON_DELEGABLE, true) || isset($this->nonDelegable[$slug])) {
            return self::NON_DELEGABLE;
        }

        if (in_array($slug, self::CORE_DELEGABLE, true) || isset($this->declaredDelegable[$slug])) {
            return self::DELEGABLE;
        }

        return null;
    }

    /** The registration class a trusted registration persists; null = nothing declared. */
    private function registrationToPersist(string $slug): ?string
    {
        if ($this->isCoreClassified($slug)) {
            return in_array($slug, self::CORE_REGISTRATION_SAFE, true) ? self::REGISTRATION_SAFE : self::REGISTRATION_UNSAFE;
        }

        $declared = $this->declaredRegistration[$slug] ?? null;

        return $declared === null ? null : ($declared ? self::REGISTRATION_SAFE : self::REGISTRATION_UNSAFE);
    }

    /** @return array<string, string|null> */
    private function persistedRegistration(): array
    {
        if ($this->persistedRegistration !== null) {
            return $this->persistedRegistration;
        }

        try {
            $this->persistedRegistrationReadable = Schema::hasTable('cms_permissions') && Schema::hasColumn('cms_permissions', self::REGISTRATION_COLUMN);
            $this->persistedRegistration = $this->persistedRegistrationReadable
                ? DB::table('cms_permissions')->pluck(self::REGISTRATION_COLUMN, 'slug')->map(static fn ($v): ?string => $v === null ? null : (string) $v)->all()
                : [];
        } catch (\Throwable) {
            $this->persistedRegistrationReadable = false;
            $this->persistedRegistration = []; // fail closed: nothing outside Core is registration-safe
        }

        return $this->persistedRegistration;
    }

    /** Write durable registration metadata for one registered slug (ratchet: unsafe is never relaxed). */
    private function persistRegistration(string $slug): void
    {
        $this->persistedRegistration();

        if (! $this->persistedRegistrationReadable) {
            return;
        }

        $class = $this->registrationToPersist($slug);

        if ($class === null) {
            return;
        }

        $write = DB::table('cms_permissions')->where('slug', $slug);

        if ($class === self::REGISTRATION_SAFE && ! $this->isCoreClassified($slug)) {
            $write->where(fn ($q) => $q->whereNull(self::REGISTRATION_COLUMN)->orWhere(self::REGISTRATION_COLUMN, '<>', self::REGISTRATION_UNSAFE));
        }

        $write->update([self::REGISTRATION_COLUMN => $class]);
        $stored = DB::table('cms_permissions')->where('slug', $slug)->value(self::REGISTRATION_COLUMN);
        $this->persistedRegistration[$slug] = $stored === null ? null : (string) $stored;
    }

    /** @return array<string, string|null> */
    private function persistedDelegation(): array
    {
        if ($this->persistedDelegation !== null) {
            return $this->persistedDelegation;
        }

        try {
            $this->persistedDelegationReadable = Schema::hasTable('cms_permissions') && Schema::hasColumn('cms_permissions', self::DELEGATION_COLUMN);
            $this->persistedDelegation = $this->persistedDelegationReadable
                ? DB::table('cms_permissions')->pluck(self::DELEGATION_COLUMN, 'slug')->map(static fn ($v): ?string => $v === null ? null : (string) $v)->all()
                : [];
        } catch (\Throwable) {
            $this->persistedDelegationReadable = false;
            $this->persistedDelegation = []; // fail closed: everything outside set N is unknown
        }

        return $this->persistedDelegation;
    }

    /**
     * Upgrade path (B-R1 migration): classify existing rows whose slug is
     * registered in this process. Never creates or deletes rows; unregistered rows
     * stay unknown (fail closed) until their owner's trusted lifecycle persists them.
     *
     * @return int rows classified
     */
    public function classifyPersisted(): int
    {
        $this->persistedDelegation = null;
        $count = 0;

        $this->persistedRegistration = null;

        foreach (array_keys($this->persistedDelegation()) as $slug) {
            if (isset($this->registered[$slug]) || $this->isCoreClassified($slug)) {
                $this->persistDelegation($slug);
                $this->persistRegistration($slug);
                $count++;
            }
        }

        return $count;
    }

    /** Write durable metadata for one registered slug (trusted registration path). */
    private function persistDelegation(string $slug): void
    {
        $this->persistedDelegation();

        if (! $this->persistedDelegationReadable) {
            return;
        }

        $class = $this->classToPersist($slug);

        if ($class === null) {
            return;
        }

        $write = DB::table('cms_permissions')->where('slug', $slug);

        if ($class === self::DELEGABLE) {
            // Ratchet in SQL: a concurrent or earlier non_delegable is never relaxed,
            // whatever this process's memo says.
            $write->where(fn ($q) => $q->whereNull(self::DELEGATION_COLUMN)->orWhere(self::DELEGATION_COLUMN, '<>', self::NON_DELEGABLE));
        }

        $write->update([self::DELEGATION_COLUMN => $class]);
        $stored = DB::table('cms_permissions')->where('slug', $slug)->value(self::DELEGATION_COLUMN);
        $this->persistedDelegation[$slug] = $stored === null ? null : (string) $stored;
    }

    /**
     * An account's effective authority for delegation
     * decisions. Fails closed: unreadable or uninitialised RBAC state yields no
     * authority at all.
     *
     * @return array{super: bool, slugs: list<string>}
     */
    public function authorityOf(?Authenticatable $user): array
    {
        if ($user === null || ! $this->systemInitialized()) {
            return ['super' => false, 'slugs' => []];
        }

        $resolved = $this->resolve($user);

        return ['super' => $resolved['super'], 'slugs' => array_values($resolved['slugs'])];
    }

    /** Owner of a registered slug: 'core', a plugin slug, or null when unregistered. */
    public function ownerOf(string $slug): ?string
    {
        return $this->owners[$slug] ?? null;
    }

    /** @return list<array{slug: string, owner: string, reason: string}> refused registrations */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    /**
     * Persist a subset of REGISTERED definitions into cms_permissions (idempotent
     * upsert by slug). A plugin caller can only persist slugs it owns; Core can
     * persist any. Never grants or removes a role permission, never deletes a row.
     *
     * @param  array<int, string>  $slugs
     * @return list<string> the slugs persisted
     */
    public function persist(array $slugs): array
    {
        if (! Schema::hasTable('cms_permissions')) {
            return [];
        }

        $caller = $this->callerOwner();
        $persisted = [];

        foreach (array_unique($slugs) as $slug) {
            $definition = $this->registered[$slug] ?? null;

            if ($definition === null || ($caller !== self::CORE_OWNER && ($this->owners[$slug] ?? null) !== $caller)) {
                continue;
            }

            Permission::query()->updateOrCreate(
                ['slug' => $slug],
                ['name' => $definition['name'], 'group' => $definition['group'], 'description' => $definition['description']],
            );
            $this->persistDelegation($slug);
            $this->persistRegistration($slug);
            $persisted[] = $slug;
        }

        return $persisted;
    }

    /**
     * Persist every registered definition owned by one plugin.
     *
     * @return list<string>
     */
    public function persistOwnedBy(string $owner): array
    {
        return $this->persist(array_keys(array_filter($this->owners, static fn (string $o): bool => $o === $owner)));
    }

    /** Whether a slug has a cms_permissions row. */
    public function isPersisted(string $slug): bool
    {
        try {
            return Schema::hasTable('cms_permissions') && Permission::query()->where('slug', $slug)->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /** 'core' for host/Core code, the owning plugin slug for plugin code ('' when unowned). */
    private function callerOwner(): string
    {
        try {
            $identity = app('cms.extension_identity');

            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                $file = $frame['file'] ?? null;

                if (is_string($file) && $identity->isUnderPluginsRoot($file)) {
                    return $identity->ownerOfFile($file) ?? '';
                }
            }
        } catch (\Throwable) {
            // identity unavailable (isolated unit tests): treat as Core
        }

        return self::CORE_OWNER;
    }

    /**
     * All registered permissions, in registration order.
     *
     * @return array<int, array{slug: string, name: string, group: ?string, description: ?string}>
     */
    public function allRegistered(): array
    {
        return array_values($this->registered);
    }

    /**
     * Registered permissions bucketed by group (for the role editor UI).
     *
     * @return array<string, array<int, array{slug: string, name: string, group: ?string, description: ?string}>>
     */
    public function grouped(): array
    {
        $groups = [];

        foreach ($this->registered as $permission) {
            $group = $permission['group'] ?? 'General';
            $groups[$group][] = $permission;
        }

        return $groups;
    }

    /**
     * Mirror every registered permission into the cms_permissions table.
     * Idempotent (updateOrCreate by slug); never deletes unknown rows.
     */
    public function syncDefaults(): void
    {
        if (! Schema::hasTable('cms_permissions')) {
            return;
        }

        foreach ($this->registered as $permission) {
            Permission::query()->updateOrCreate(
                ['slug' => $permission['slug']],
                [
                    'name' => $permission['name'],
                    'group' => $permission['group'],
                    'description' => $permission['description'],
                ],
            );
            $this->persistDelegation($permission['slug']);
            $this->persistRegistration($permission['slug']);
        }
    }

    // ---------------------------------------------------------------------
    // Authorization
    // ---------------------------------------------------------------------

    /**
     * Whether the user is granted the given permission slug.
     */
    public function userCan(?Authenticatable $user, string $permission): bool
    {
        if ($user === null) {
            return false;
        }

        if (! $this->systemInitialized()) {
            return false;
        }

        $resolved = $this->resolve($user);

        if ($resolved['super']) {
            return true;
        }

        return in_array($permission, $resolved['slugs'], true);
    }

    /**
     * Strict variant of {@see userCan()} for security-sensitive authority
     * — NEVER fail-open. Granted only to a super admin
     * or through an explicit role permission in an initialised RBAC system.
     */
    public function userCanStrict(?Authenticatable $user, string $permission): bool
    {
        if ($user === null || ! $this->systemInitialized()) {
            return false;
        }

        $resolved = $this->resolve($user);

        if ($resolved['super']) {
            return true;
        }

        return in_array($permission, $resolved['slugs'], true);
    }

    /**
     * Explicit-grant check for the most sensitive authority
     * — true only when one of the user's roles
     * OTHER than super-admin carries the permission in an initialised RBAC
     * system. Super-admin status (role or configured email) never implies it,
     * so the grant is always a deliberate operator decision.
     */
    public function userHasExplicitGrant(?Authenticatable $user, string $permission): bool
    {
        $id = $user === null ? null : $this->userId($user);

        if ($id === null || ! $this->systemInitialized()) {
            return false;
        }

        try {
            return DB::table('cms_role_user')
                ->join('cms_roles', 'cms_roles.id', '=', 'cms_role_user.role_id')
                ->join('cms_role_permissions', 'cms_role_permissions.role_id', '=', 'cms_roles.id')
                ->join('cms_permissions', 'cms_permissions.id', '=', 'cms_role_permissions.permission_id')
                ->where('cms_role_user.user_id', $id)
                ->where('cms_roles.slug', '!=', Role::SUPER_ADMIN)
                ->where('cms_permissions.slug', $permission)
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Forget the memoised per-user grants. A normal HTTP
     * request starts with an empty cache; long-lived workers and tests call this after a
     * role or grant change so the next check reads the current assignments.
     */
    public function flushResolutionCache(): void
    {
        $this->resolveCache = [];
        $this->initialized = null;
        $this->persistedDelegation = null;
        $this->persistedRegistration = null;
    }

    /**
     * Whether the user is a super admin: holds the protected `super-admin` role in
     * an available RBAC state. Never derived from the e-mail address.
     */
    public function isSuperAdmin(?Authenticatable $user): bool
    {
        if ($user === null || ! $this->systemInitialized()) {
            return false;
        }

        return $this->resolve($user)['super'];
    }

    /**
     * Whether a specific role grants a permission (super-admin grants all).
     */
    public function roleHas(Role $role, string $permission): bool
    {
        if ($role->isSuperAdmin()) {
            return true;
        }

        return $role->permissions()->where('slug', $permission)->exists();
    }

    /**
     * Count of users holding the super-admin role — used by the UI to protect
     * the last super admin. Returns 0 safely when the tables are absent.
     */
    public function superAdminUserCount(): int
    {
        try {
            if (! Schema::hasTable('cms_role_user') || ! Schema::hasTable('cms_roles')) {
                return 0;
            }

            // Only existing accounts count (no FK on user_id).
            return (int) DB::table('cms_role_user')
                ->join('cms_roles', 'cms_roles.id', '=', 'cms_role_user.role_id')
                ->join('users', 'users.id', '=', 'cms_role_user.user_id')
                ->where('cms_roles.slug', Role::SUPER_ADMIN)
                ->distinct()
                ->count('cms_role_user.user_id');
        } catch (\Throwable) {
            return 0;
        }
    }

    // ---------------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------------

    /**
     * Resolve and memoise a user's super flag + granted permission slugs.
     *
     * @return array{super: bool, slugs: array<int, string>}
     */
    private function resolve(Authenticatable $user): array
    {
        $super = false;
        $id = $this->userId($user);

        if ($id === null) {
            return ['super' => false, 'slugs' => []];
        }

        if (isset($this->resolveCache[$id])) {
            return $this->resolveCache[$id];
        }

        $slugs = [];

        try {
            $roleIds = DB::table('cms_role_user')->where('user_id', $id)->pluck('role_id')->all();

            if ($roleIds !== []) {
                $super = DB::table('cms_roles')
                    ->whereIn('id', $roleIds)
                    ->where('slug', Role::SUPER_ADMIN)
                    ->exists();

                if (! $super) {
                    $slugs = DB::table('cms_role_permissions')
                        ->join('cms_permissions', 'cms_permissions.id', '=', 'cms_role_permissions.permission_id')
                        ->whereIn('cms_role_permissions.role_id', $roleIds)
                        ->pluck('cms_permissions.slug')
                        ->all();
                }
            }
        } catch (\Throwable $e) {
            // Unreadable RBAC state: deny everything for this request (fail closed).
            $this->reportUnavailable($e);

            return ['super' => false, 'slugs' => []];
        }

        return $this->resolveCache[$id] = [
            'super' => $super,
            'slugs' => array_values(array_unique(array_map('strval', $slugs))),
        ];
    }

    private function systemInitialized(): bool
    {
        if ($this->initialized !== null) {
            return $this->initialized;
        }

        try {
            // The identity cutover must be applied before
            // anything is authorized on this source.
            $this->initialized = Schema::hasTable('cms_roles')
                && DB::table('cms_roles')->where('slug', Role::SUPER_ADMIN)->exists()
                && \TheNguyen\CMS\Security\Identity\IdentityLookup::cutoverApplied();
        } catch (\Throwable $e) {
            $this->reportUnavailable($e);

            return $this->initialized = false;
        }

        if (! $this->initialized) {
            $this->reportUnavailable(null);
        }

        return $this->initialized;
    }

    /**
     * Whether the RBAC state is present and consistent enough to authorize anything.
     * False means every check denies.
     */
    public function rbacAvailable(): bool
    {
        return $this->systemInitialized();
    }

    private bool $unavailableReported = false;

    private function reportUnavailable(?\Throwable $e): void
    {
        if ($this->unavailableReported) {
            return;
        }

        $this->unavailableReported = true;

        try {
            \Illuminate\Support\Facades\Log::critical('TN CMS authorization state is unavailable; all permission checks deny until it is restored (php artisan migrate, or php artisan cms:security:recover).', [
                'error' => $e === null ? 'cms_roles missing or without the super-admin role, or the identity cutover migration is not applied' : class_basename($e),
            ]);
        } catch (\Throwable) {
            // Logging must never turn a denial into an error.
        }
    }

    private function userId(Authenticatable $user): ?int
    {
        $id = $user->getAuthIdentifier();

        if (is_int($id)) {
            return $id;
        }

        return is_string($id) && ctype_digit($id) ? (int) $id : null;
    }

    /**
     * The canonical TN CMS permission set (v1.0.0-beta.3).
     */
    private function registerCorePermissions(): void
    {
        $core = [
            // Dashboard
            ['admin.access', 'Access admin panel', 'Dashboard'],

            // Content (generic)
            ['content.view', 'View content', 'Content'],
            ['content.create', 'Create content', 'Content'],
            ['content.edit', 'Edit content', 'Content'],
            ['content.delete', 'Delete content', 'Content'],
            ['content.publish', 'Publish content', 'Content'],
            ['content.authority.recover', 'Detach extension-managed content', 'Content'],
            ['content.ownership.adopt', 'Let an extension adopt existing content', 'Content'],

            // Pages
            ['pages.view', 'View pages', 'Pages'],
            ['pages.create', 'Create pages', 'Pages'],
            ['pages.edit', 'Edit pages', 'Pages'],
            ['pages.delete', 'Delete pages', 'Pages'],
            ['pages.publish', 'Publish pages', 'Pages'],
            ['pages.edit_others', "Edit other users' pages", 'Pages'],
            ['pages.delete_others', "Delete other users' pages", 'Pages'],

            // Posts
            ['posts.view', 'View posts', 'Posts'],
            ['posts.create', 'Create posts', 'Posts'],
            ['posts.edit', 'Edit posts', 'Posts'],
            ['posts.delete', 'Delete posts', 'Posts'],
            ['posts.publish', 'Publish posts', 'Posts'],
            ['posts.edit_others', "Edit other users' posts", 'Posts'],
            ['posts.delete_others', "Delete other users' posts", 'Posts'],

            // Taxonomy
            ['taxonomy.manage', 'Manage taxonomies & terms', 'Taxonomy'],

            // Media
            ['media.view', 'View media', 'Media'],
            ['media.upload', 'Upload media', 'Media'],
            ['media.edit', 'Edit media', 'Media'],
            ['media.delete', 'Delete media', 'Media'],
            // Frontend own-media library: never implies admin.access.
            ['media.view_own', 'View and select own media (frontend)', 'Media'],
            ['media.upload_own', 'Upload own media (frontend)', 'Media'],
            ['media.delete_own', 'Delete own media (frontend)', 'Media'],

            // Menus
            ['menus.manage', 'Manage menus', 'Menus'],

            // Settings
            ['settings.manage', 'Manage settings', 'Settings'],
            // SMTP / transport configuration; non-delegable,
            // the Mail settings page is reserved to Super Administrators.
            ['settings.mail', 'Manage mail (SMTP) settings', 'Settings'],
            ['languages.manage', 'Manage languages & translation files', 'Settings'],

            // XML sitemap admin: never granted to editors/authors.
            ['sitemap.view', 'View XML sitemap settings and status', 'SEO'],
            ['sitemap.manage', 'Manage XML sitemap settings', 'SEO'],
            ['sitemap.diagnostics', 'Run XML sitemap diagnostics', 'SEO'],
            ['sitemap.cache_refresh', 'Refresh the XML sitemap cache', 'SEO'],

            // Themes
            ['themes.view', 'View themes', 'Themes'],
            ['themes.activate', 'Activate themes', 'Themes'],
            ['themes.install', 'Install themes', 'Themes'],
            ['themes.delete', 'Delete themes', 'Themes'],
            ['theme_options.manage', 'Manage theme options', 'Themes'],
            ['themes.import', 'Import theme & plugin demos', 'Themes'],
            ['widgets.manage', 'Manage widgets', 'Themes'],

            // Plugins
            ['plugins.view', 'View plugins', 'Plugins'],
            ['plugins.activate', 'Activate / deactivate plugins', 'Plugins'],
            ['plugins.install', 'Install plugins', 'Plugins'],
            ['plugins.delete', 'Delete plugins', 'Plugins'],

            // Users
            ['users.view', 'View users', 'Users'],
            ['users.create', 'Create users', 'Users'],
            ['users.edit', 'Edit users', 'Users'],
            ['users.delete', 'Delete users', 'Users'],
            ['roles.manage', 'Manage roles & permissions', 'Users'],

            // System
            ['system.health', 'View system health', 'System'],
            ['system.maintenance.manage', 'Manage maintenance mode', 'System'],
            ['system.maintenance.bypass', 'Bypass maintenance mode', 'System'],
            ['system.upgrade.manage', 'Run Core upgrades', 'System'],
        ];

        foreach ($core as [$slug, $name, $group]) {
            $this->register($slug, $name, $group);
        }
    }
}
