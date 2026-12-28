<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation\Recovery;

use Illuminate\Routing\Router;

/**
 * The complete recovery allowlist (AR-2 §3): exactly seven Core routes RA-1…RA-7, registered
 * ONLY in a recovery-context process (L1), with no `web` group: no StartSession, no
 * AuthenticateSession, no guard middleware, no CSRF middleware of the normal session.
 */
final class RecoveryRoutes
{
    public const SLUG_PATTERN = '[a-z0-9][a-z0-9_-]{0,99}';

    /** name => [method, path (under the prefix), controller method] */
    public const ROUTES = [
        'tncms.recovery.login.form' => ['GET', 'login', 'loginForm'],        // RA-1
        'tncms.recovery.login' => ['POST', 'login', 'login'],                // RA-2
        'tncms.recovery.home' => ['GET', '', 'home'],                        // RA-3
        'tncms.recovery.deactivate' => ['POST', 'plugins/{slug}/deactivate', 'deactivate'], // RA-4
        'tncms.recovery.theme_fallback' => ['POST', 'theme/fallback', 'themeFallback'],     // RA-5
        'tncms.recovery.caches' => ['POST', 'caches/reconcile', 'reconcileCaches'],         // RA-6
        'tncms.recovery.end' => ['POST', 'end', 'end'],                      // RA-7
    ];

    public static function register(Router $router): void
    {
        foreach (self::ROUTES as $name => [$method, $path, $action]) {
            $uri = RecoveryContext::ROUTE_PREFIX.($path === '' ? '' : '/'.$path);
            $route = $method === 'GET'
                ? $router->get($uri, [RecoveryController::class, $action])
                : $router->post($uri, [RecoveryController::class, $action]);
            $route->name($name);

            if (str_contains($path, '{slug}')) {
                $route->where('slug', self::SLUG_PATTERN);
            }
        }
    }

    /**
     * L2: exact match of (method, normalized path) against the allowlist, before any route
     * matching. Returns the route name or null (deny). HEAD only where GET is listed.
     */
    public static function match(string $method, string $rawPath): ?string
    {
        // Decode once; refuse anything that could normalise differently downstream.
        if (preg_match('#%(2f|5c|2e|00)#i', $rawPath) === 1 || str_contains($rawPath, '\\')
            || preg_match('#(^|/)\.{1,2}(/|$)#', $rawPath) === 1 || str_contains($rawPath, '//')) {
            return null;
        }

        $path = rawurldecode($rawPath);
        $method = $method === 'HEAD' ? 'GET' : $method;

        foreach (self::ROUTES as $name => [$routeMethod, $routePath]) {
            if ($routeMethod !== $method) {
                continue;
            }

            $pattern = '#^/'.preg_quote(RecoveryContext::ROUTE_PREFIX, '#')
                .($routePath === '' ? '' : '/'.str_replace(preg_quote('{slug}', '#'), self::SLUG_PATTERN, preg_quote($routePath, '#')))
                .'$#';

            if (preg_match($pattern, $path) === 1) {
                return $name;
            }
        }

        return null;
    }
}
