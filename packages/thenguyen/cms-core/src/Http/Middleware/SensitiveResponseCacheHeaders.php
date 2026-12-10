<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Http\Middleware;

use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one Core no-store contract for sensitive responses.
 *
 *
 * Prepended to the `web` group and placed first in the admin panel stack, so it is
 * the OUTERMOST layer of both: it sees the final response, including redirects and
 * rendered exceptions (403, 419, 422, 500) and the session state after the request.
 *
 * A response is sensitive when ANY of these holds:
 *  1. its route carries an authentication, guest-auth-flow, signed-URL or panel
 *     middleware ({@see SENSITIVE_MIDDLEWARE}), or is a Livewire endpoint — this
 *     follows the route, never the theme, path, locale prefix or query string;
 *  2. the default session guard holds an authenticated user (already resolved, or
 *     its login key is in the session — checked without a query)
 *     (an authenticated view of public content is personalised: Core's own
 *     cacheability authority, PublicContentCacheManager::isCacheableRequest(),
 *     already treats it as non-cacheable);
 *  3. the session id changed during the request (login, logout, registration,
 *     invalidation): the response establishes or rotates a session.
 *
 * Anonymous public responses match none of these and are left byte-for-byte as
 * they were, so public/page caching stays possible. A plain guest session cookie
 * is NOT treated as sensitive (every web response re-sends it).
 *
 * Effect: Cache-Control gains `no-store` and `private` (existing directives such as
 * `no-cache`, `must-revalidate` and `max-age=0` are kept; shared-cache permissions
 * `public`, `s-maxage` and a positive `max-age` are removed), `Expires` is dropped,
 * and the targeted CDN headers are set to the constant `no-store`. No value is ever
 * derived from the request. No DB, settings, filesystem or network access.
 *
 * Defense in depth only: a CDN configured to ignore every origin header can still
 * cache a response; Core cannot prevent that.
 */
class SensitiveResponseCacheHeaders
{
    /** RFC 9213 targeted field (any CDN), Cloudflare's own targeted field, and the Surrogate-Control field of reverse proxies (Varnish, Fastly, Akamai). */
    public const CDN_HEADERS = ['CDN-Cache-Control', 'Cloudflare-CDN-Cache-Control', 'Surrogate-Control'];

    /** Route middleware (resolved class names) that make a route intrinsically sensitive. */
    private const SENSITIVE_MIDDLEWARE = [
        FrontendAuthenticate::class,
        RedirectIfFrontendAuthenticated::class,
        EnforceFrontendSession::class,
        EnsureFrontendEmailVerified::class,
        \Illuminate\Auth\Middleware\Authenticate::class,
        \Illuminate\Auth\Middleware\RedirectIfAuthenticated::class,
        \Illuminate\Routing\Middleware\ValidateSignature::class,
        \Filament\Http\Middleware\SetUpPanel::class,
        \Filament\Http\Middleware\Authenticate::class,
    ];

    public function __construct(private readonly Router $router) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            if ($this->isSensitive($request)) {
                self::applyNoStore($response);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $response;
    }

    public static function applyNoStore(Response $response): void
    {
        $headers = $response->headers;

        // Pin the effective value first: Symfony's computed default (`no-cache, private`)
        // is not an explicit directive, and adding one would otherwise drop it.
        $headers->set('Cache-Control', (string) $headers->get('Cache-Control', ''));

        foreach (['public', 's-maxage', 'immutable', 'stale-while-revalidate', 'stale-if-error'] as $shared) {
            $headers->removeCacheControlDirective($shared);
        }

        if ((int) $headers->getCacheControlDirective('max-age') > 0) {
            $headers->removeCacheControlDirective('max-age');
        }

        $headers->addCacheControlDirective('no-store');
        $headers->addCacheControlDirective('private');
        $headers->remove('Expires');

        foreach (self::CDN_HEADERS as $name) {
            $headers->set($name, 'no-store');
        }
    }

    private function isSensitive(Request $request): bool
    {
        $route = $request->route();

        if ($route instanceof Route && $this->routeIsSensitive($route)) {
            return true;
        }

        if (! $request->hasSession()) {
            return false;
        }

        $session = $request->session();
        $guard = app('auth')->guard();

        if ($guard instanceof SessionGuard && ($guard->hasUser() || $session->has($guard->getName()))) {
            return true;
        }

        $incoming = $request->cookies->get($session->getName());

        return is_string($incoming) && $incoming !== '' && $incoming !== $session->getId();
    }

    private function routeIsSensitive(Route $route): bool
    {
        if (str_starts_with($route->getActionName(), 'Livewire\\')) {
            return true;
        }

        foreach ($this->router->gatherRouteMiddleware($route) as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            if (in_array(strstr($middleware, ':', true) ?: $middleware, self::SENSITIVE_MIDDLEWARE, true)) {
                return true;
            }
        }

        return false;
    }
}
