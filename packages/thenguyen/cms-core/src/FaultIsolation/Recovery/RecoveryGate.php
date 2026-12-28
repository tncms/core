<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation\Recovery;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use TheNguyen\CMS\FaultIsolation\CoreFailurePage;

/**
 * L2 pre-routing gate + L7 response hardening (AR-2 §5), prepended to the HTTP kernel's
 * global middleware in recovery-context processes only. Every request that does not match
 * one allowlisted (method, path) row is answered with the Core self-contained 503 before
 * any route matching: Livewire, Filament, frontend, auth, upgrade, installer, /up included.
 * A method override (`_method`, X-HTTP-Method-Override) is refused outright.
 */
final class RecoveryGate
{
    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->getRealMethod() === $request->getMethod()
            ? RecoveryRoutes::match($request->getRealMethod(), $request->getPathInfo())
            : null;

        if ($name === null) {
            return CoreFailurePage::response(503, $request);
        }

        $request->attributes->set('tncms_recovery_route', $name);
        $response = $next($request);

        foreach (CoreFailurePage::HARDENING_HEADERS as $header => $value) {
            $response->headers->set($header, $value);
        }

        return $response;
    }
}
