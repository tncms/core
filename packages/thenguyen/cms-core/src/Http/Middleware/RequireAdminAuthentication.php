<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use TheNguyen\CMS\FaultIsolation\CoreFailurePage;
use TheNguyen\CMS\Security\AdminAuth\AdminAuthGate;

/**
 * Gate 004: every admin entry point (the Filament panel and its Livewire updates, Filament action downloads, /upgrade)
 * runs this after Core authentication. An authenticated user without the required plugin authentication steps is sent
 * to the step's challenge (GET) or refused (anything else); when a required step is unavailable the request gets the
 * Core 503 page with no detail. Only logout stays reachable. It never authenticates or grants anything.
 *
 * Every refusal is THROWN: Livewire replays persistent middleware on /livewire/update and ignores any returned
 * response except a redirect, so a returned 403/503 would let the update run.
 */
final class RequireAdminAuthentication
{
    /** Routes an authenticated user may always reach, so an unfinished step never traps them. */
    private const ALWAYS_REACHABLE = ['filament.admin.auth.logout'];

    public function __construct(private readonly AdminAuthGate $gate) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || in_array($request->route()?->getName(), self::ALWAYS_REACHABLE, true)) {
            return $next($request);
        }

        $decision = $this->gate->decide($user, $request->hasSession() ? $request->session() : null);

        if ($decision[0] === 'allow') {
            return $next($request);
        }

        if ($decision[0] === 'unavailable') {
            Log::warning('Admin access refused: a required admin authentication provider is unavailable.', ['reason' => $decision[1]]);

            throw new HttpResponseException(CoreFailurePage::response(503, $request));
        }

        // A full-page GET returns here after the challenge; nothing else is remembered or replayed.
        // Background requests (XHR, JSON, Livewire) are refused, never redirected, and never become the return target.
        if ($request->isMethod('GET') && ! $request->headers->has('X-Livewire') && ! $request->ajax() && ! $request->expectsJson() && $request->hasSession()) {
            $request->session()->put(AdminAuthGate::INTENDED_KEY, $request->getRequestUri());

            throw new HttpResponseException(redirect()->to($decision[1]));
        }

        throw new HttpResponseException(response('Admin authentication step required.', 403, ['Cache-Control' => 'no-store, private']));
    }
}
