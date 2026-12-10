<?php

declare(strict_types=1);

namespace Tests\Feature\Security\B\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use TheNguyen\CMS\Models\Permission;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityService;
use TheNguyen\CMS\Security\SecurityInvariantViolation;

trait DelegationFixtures
{
    use SecurityIdentityFixtures;

    /**
     * A custom role with exactly $permissions (and the delegable flag as given).
     *
     * @param  list<string>  $permissions
     */
    protected function customRole(string $slug, array $permissions, bool $delegable = false): Role
    {
        $role = Role::query()->create(['name' => ucfirst($slug), 'slug' => $slug, 'is_system' => false]);
        $role->forceFill([Role::DELEGABLE_ASSIGNMENT => $delegable])->save();
        $role->permissions()->sync(Permission::query()->whereIn('slug', $permissions)->pluck('id')->all());
        app('cms.permission')->flushResolutionCache();

        return $role;
    }

    /**
     * A delegated user manager: every editor permission plus users.view/create/edit
     * (and optionally users.delete). Not privileged.
     */
    protected function userManager(bool $canDelete = false, array $extra = []): User
    {
        $editor = Role::query()->where('slug', 'editor')->firstOrFail();
        $permissions = array_merge(
            $editor->permissions()->pluck('slug')->all(),
            ['users.view', 'users.create', 'users.edit'],
            $canDelete ? ['users.delete'] : [],
            $extra,
        );
        $slug = 'manager-'.substr(md5(implode(',', $permissions).microtime()), 0, 6);
        $role = $this->customRole($slug, $permissions);

        $user = User::factory()->create();
        $role->users()->attach($user->id);
        app('cms.permission')->flushResolutionCache();

        return $user->fresh();
    }

    protected function plainUser(?string $roleSlug = 'subscriber'): User
    {
        return $roleSlug === null ? User::factory()->create() : $this->userWithRole($roleSlug);
    }

    protected function identities(): PrivilegedIdentityService
    {
        return app(PrivilegedIdentityService::class);
    }

    /**
     * @return list<string>
     */
    protected function roleSlugsOf(User $user): array
    {
        return DB::table('cms_role_user')->join('cms_roles', 'cms_roles.id', '=', 'cms_role_user.role_id')
            ->where('cms_role_user.user_id', $user->id)->orderBy('cms_roles.slug')->pluck('cms_roles.slug')->all();
    }

    protected function assertRefused(string $reason, \Closure $operation): void
    {
        try {
            $operation();
            $this->fail("expected a refusal ({$reason})");
        } catch (SecurityInvariantViolation $e) {
            $this->assertSame($reason, $e->reasonCode(), $e->getMessage());
        }
    }

    protected function revisionOf(User $user): int
    {
        return (int) DB::table('users')->where('id', $user->id)->value('security_revision');
    }

    protected function events(string $action, string $outcome = 'succeeded'): int
    {
        return DB::table('cms_security_events')->where('action', $action)->where('outcome', $outcome)->count();
    }

    protected function failAuditInserts(bool &$fail): void
    {
        DB::connection()->beforeExecuting(static function (string $query) use (&$fail): void {
            if ($fail && str_starts_with(ltrim($query), 'insert') && str_contains($query, 'cms_security_events')) {
                throw new \RuntimeException('simulated audit storage failure');
            }
        });
    }
}
