<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation\Recovery;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use TheNguyen\CMS\Security\RecentAuthentication;
use TheNguyen\CMS\Security\SecurityInvariantViolation;

/**
 * Normal-context recovery kit issuance for the signed-in Super Administrator (AR-1 §3.1, NF-7d).
 * A plain Core controller (no Livewire / Filament component state): the plaintext codes exist
 * only in the one POST response, rendered once with `no-store`, never in a snapshot, session,
 * log, cache or file. Requires an effective Super Administrator with recent authentication
 * (otherwise the admin password confirmation runs first) and the `web` CSRF token. Never
 * registered in a recovery context.
 */
final class RecoveryKitController
{
    public function __construct(private readonly RecoveryCredentials $credentials) {}

    public function show(Request $request): Response
    {
        if (($deny = $this->gate($request)) !== null) {
            return $deny;
        }

        return $this->noStore(response()->view('cms::recovery.kit', [
            'codes' => null,
            'hasKit' => $this->credentials->hasUsableKit($request->user()),
            'days' => RecoveryPolicy::KIT_LIFETIME_DAYS,
        ]));
    }

    public function issue(Request $request): Response
    {
        if (($deny = $this->gate($request)) !== null) {
            return $deny;
        }

        try {
            $codes = $this->credentials->issue($request->user());
        } catch (SecurityInvariantViolation) {
            abort(403);
        }

        return $this->noStore(response()->view('cms::recovery.kit', ['codes' => $codes, 'hasKit' => true, 'days' => RecoveryPolicy::KIT_LIFETIME_DAYS]));
    }

    public function revoke(Request $request): Response
    {
        if (($deny = $this->gate($request)) !== null) {
            return $deny;
        }

        try {
            $this->credentials->revoke($request->user());
        } catch (SecurityInvariantViolation) {
            abort(403);
        }

        return redirect()->route('tncms.recovery_kit.show');
    }

    private function gate(Request $request): ?Response
    {
        $user = $request->user();

        if ($user === null) {
            return redirect('/'.trim((string) config('cms.admin_path', 'admin'), '/').'/login');
        }

        $permissions = app('cms.permission');
        $permissions->flushResolutionCache();

        if (! $permissions->isSuperAdmin($user)) {
            abort(403);
        }

        if (! RecentAuthentication::isValidFor($user)) {
            return redirect(\App\Filament\Admin\Pages\ConfirmPasswordPage::urlReturningTo(route('tncms.recovery_kit.show')));
        }

        return null;
    }

    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");

        return $response;
    }
}
