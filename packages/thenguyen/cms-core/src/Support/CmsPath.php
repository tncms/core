<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Support;

final class CmsPath
{
    public static function base(): string
    {
        return (string) config('cms.paths.base', base_path());
    }

    public static function public(): string
    {
        return (string) config('cms.paths.public', public_path());
    }

    public static function modules(): string
    {
        return (string) config('cms.paths.modules', base_path('modules'));
    }

    public static function themes(): string
    {
        return (string) config('cms.paths.themes', base_path('themes'));
    }

    public static function uploads(): string
    {
        return (string) config('cms.paths.uploads', public_path('uploads'));
    }

    /**
     * Absolute path of a stored public-uploads path ("uploads" or "uploads/..."), the form
     * Core media keeps in `cms_media.path` and serves at "/<path>". The physical root is
     * uploads(); the stored path and URL do not change.
     */
    public static function uploadsFile(string $storedPath): string
    {
        $relative = preg_replace('#^uploads(?:/|$)#', '', ltrim(str_replace('\\', '/', $storedPath), '/')) ?? '';

        return $relative === ''
            ? self::uploads()
            : self::uploads().DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    public static function themeAssets(): string
    {
        return (string) config('cms.paths.theme_assets', public_path('themes'));
    }

    public static function cmsAssets(): string
    {
        return (string) config('cms.paths.cms_assets', public_path('vendor/cms'));
    }
}
