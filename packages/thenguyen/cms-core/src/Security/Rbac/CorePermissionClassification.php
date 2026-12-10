<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Rbac;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The code classification of Core permissions (PermissionManager keeps its
 * CORE_* constants as aliases).
 *
 * Mixed-version upgrade: a pre-patch web updater runs the security migrations inside its own
 * request, where the previous PermissionManager is already loaded and lacks these lists and
 * classifyPersisted(). The migrations therefore read the lists from this class, which that process has
 * never loaded, and persist Core rows with the query builder only. Rows outside Core are left as they are
 * (unknown, fail closed) until their owner's trusted lifecycle persists them.
 */
final class CorePermissionClassification
{
    /**
     * Default permission membership of the built-in ordinary roles (single source: the role seeder,
     * which aliases it, and the delegable-flag migration, which flags an
     * existing role only when its membership is exactly this set).
     *
     * @var array<string, list<string>>
     */
    public const DEFAULT_ROLE_PERMISSIONS = [
        'editor' => [
            'admin.access',
            'content.view', 'content.create', 'content.edit', 'content.delete', 'content.publish',
            'pages.view', 'pages.create', 'pages.edit', 'pages.delete', 'pages.publish',
            'posts.view', 'posts.create', 'posts.edit', 'posts.delete', 'posts.publish',
            'taxonomy.manage',
            'media.view', 'media.upload', 'media.edit', 'media.delete',
            'media.view_own', 'media.upload_own', 'media.delete_own',
            'menus.manage',
        ],
        'author' => [
            'admin.access',
            'posts.view', 'posts.create', 'posts.edit',
            'media.view', 'media.upload',
            'media.view_own', 'media.upload_own', 'media.delete_own',
        ],
        'subscriber' => [],
    ];

    /** Set N: Core capabilities that no role edit or delegated assignment can confer. */
    public const NON_DELEGABLE = [
        'plugins.view', 'plugins.activate', 'plugins.install', 'plugins.delete',
        'themes.install', 'themes.activate', 'themes.delete',
        'system.upgrade.manage', 'roles.manage', 'settings.mail',
        'trusted_scripts.manage', 'content.authority.recover', 'content.ownership.adopt',
    ];

    /** FU-1: every other Core-owned permission. */
    public const DELEGABLE = [
        'admin.access',
        'posts.view', 'posts.create', 'posts.edit', 'posts.edit_others', 'posts.delete', 'posts.delete_others', 'posts.publish',
        'pages.view', 'pages.create', 'pages.edit', 'pages.edit_others', 'pages.delete', 'pages.delete_others', 'pages.publish',
        'content.view', 'content.create', 'content.edit', 'content.delete', 'content.publish',
        'taxonomy.manage', 'menus.manage', 'widgets.manage', 'languages.manage',
        'media.view', 'media.upload', 'media.edit', 'media.delete', 'media.view_own', 'media.upload_own', 'media.delete_own',
        'users.view', 'users.create', 'users.edit', 'users.delete',
        'settings.manage', 'theme_options.manage', 'themes.view', 'themes.import',
        'sitemap.view', 'sitemap.manage', 'sitemap.diagnostics', 'sitemap.cache_refresh',
        'system.health', 'system.maintenance.manage', 'system.maintenance.bypass',
        'profile_fields.manage', 'profile_fields.view_private', 'profile_fields.edit_others',
    ];

    /** The only Core permissions that may be part of a public-registration role. */
    public const REGISTRATION_SAFE = ['media.view_own', 'media.upload_own', 'media.delete_own'];

    /**
     * Persist the delegation and registration class of the Core rows that exist. Same rules as
     * PermissionManager::persistDelegation()/persistRegistration() for Core slugs: non_delegable and the
     * registration class are written as code says; delegable never relaxes a stored non_delegable.
     *
     * @return int Core rows present
     */
    public static function persistCoreRows(): int
    {
        if (! Schema::hasTable('cms_permissions')) {
            return 0;
        }

        $core = array_merge(self::NON_DELEGABLE, self::DELEGABLE);

        if (Schema::hasColumn('cms_permissions', 'delegation')) {
            DB::table('cms_permissions')->whereIn('slug', self::NON_DELEGABLE)->update(['delegation' => 'non_delegable']);
            DB::table('cms_permissions')->whereIn('slug', self::DELEGABLE)
                ->where(fn ($q) => $q->whereNull('delegation')->orWhere('delegation', '<>', 'non_delegable'))
                ->update(['delegation' => 'delegable']);
        }

        if (Schema::hasColumn('cms_permissions', 'registration')) {
            DB::table('cms_permissions')->whereIn('slug', self::REGISTRATION_SAFE)->update(['registration' => 'safe']);
            DB::table('cms_permissions')->whereIn('slug', array_diff($core, self::REGISTRATION_SAFE))->update(['registration' => 'unsafe']);
        }

        return DB::table('cms_permissions')->whereIn('slug', $core)->count();
    }
}
