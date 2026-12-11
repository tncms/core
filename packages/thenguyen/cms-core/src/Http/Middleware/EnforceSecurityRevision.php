<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use TheNguyen\CMS\Security\SecurityRevision;

/**
 * Invalidate an authenticated session whose user's
 * security revision changed after the session was established (password, e-mail or
 * privileged role change made elsewhere). Runs on the frontend `web` group and the
 * admin panel stack. It never grants anything.
 */
final class EnforceSecurityRevision
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! SecurityRevision::columnPresent()) {
            return $next($request);
        }

        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        $session = $request->session();
        $stamp = $session->get(SecurityRevision::SESSION_KEY);
        $id = (string) $user->getAuthIdentifier();
        $current = SecurityRevision::of($user);

        if (! is_array($stamp) || ($stamp['id'] ?? null) !== $id) {
            // Every login stamps its session, so an unstamped one predates the revision
            // (an older release) and cannot prove it postdates the user's last security
            // change. Adopt it only while no change was ever recorded; otherwise end it.
            if ($current === 0) {
                SecurityRevision::stamp($session, $user);

                return $next($request);
            }
        } elseif ((int) ($stamp['rev'] ?? -1) === $current) {
            return $next($request);
        }

        auth()->guard()->logout();
        $session->invalidate();
        $session->regenerateToken();

        if ($request->expectsJson()) {
            abort(401);
        }

        return redirect()->to($request->fullUrl());
    }
}
