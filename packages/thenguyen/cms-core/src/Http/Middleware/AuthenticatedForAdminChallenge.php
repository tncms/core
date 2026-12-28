<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use TheNguyen\CMS\Security\AdminAuth\AdminAuthGate;

/**
 * `cms.admin.challenge`: for a plugin's admin-authentication challenge routes. Requires a user authenticated by Core
 * (the step itself is not yet complete); anyone else goes to the admin login. Grants nothing.
 *
 * Core also limits factor submissions per user, whatever the plugin does: every non-GET request to a challenge route
 * counts, across sessions (5 per minute, 30 per hour), so a 6-digit code cannot be guessed online.
 */
final class AuthenticatedForAdminChallenge
{
    /** @var list<array{0: int, 1: int}> [max attempts, decay seconds] */
    private const LIMITS = [[5, 60], [30, 3600]];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() === null) {
            return $request->expectsJson() ? response('Unauthenticated.', 401) : redirect()->guest(url(AdminAuthGate::adminPath().'/login'));
        }

        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            $id = hash('sha256', (string) $request->user()->getAuthIdentifier());

            // Count first (an atomic increment), then compare, so concurrent requests cannot slip past the check.
            foreach (self::LIMITS as [$max, $decay]) {
                $key = 'cms-admin-challenge:'.$decay.':'.$id;

                if (RateLimiter::hit($key, $decay) > $max) {
                    throw new HttpResponseException(response('Too many attempts. Try again later.', 429, [
                        'Retry-After' => (string) RateLimiter::availableIn($key),
                        'Cache-Control' => 'no-store, private',
                    ]));
                }
            }
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
