<?php

declare(strict_types=1);

namespace Tests\Feature\Security\A\Concerns;

use App\Models\User;
use TheNguyen\CMS\Database\Seeders\CmsRolePermissionSeeder;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\RecentAuthentication;

trait SecurityIdentityFixtures
{
    protected function seedRbac(): void
    {
        $this->seed(CmsRolePermissionSeeder::class);
        app('cms.permission')->flushResolutionCache();
    }

    protected function userWithRole(string $slug, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        Role::query()->where('slug', $slug)->firstOrFail()->users()->attach($user->id);
        app('cms.permission')->flushResolutionCache();

        return $user->fresh();
    }

    protected function roleId(string $slug): int
    {
        return (int) Role::query()->where('slug', $slug)->value('id');
    }

    /**
     * Sign in and record a recent, session-bound password confirmation.
     */
    protected function reauth(User $user): void
    {
        $this->actingAs($user);
        $this->app['session.store']->start();
        RecentAuthentication::confirm($user);
    }

    protected function isSuper(User $user): bool
    {
        app('cms.permission')->flushResolutionCache();

        return app('cms.permission')->isSuperAdmin($user->fresh());
    }
}
