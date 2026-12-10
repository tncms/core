<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Http\Controllers\Auth;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rules\Password;
use TheNguyen\CMS\Services\FrontendAuthManager;
use TheNguyen\CMS\Validation\Rules\SafeEmailAddress;
use TheNguyen\CMS\View\SystemViewResolver;

/**
 * Frontend registration (v1.0.0-beta.7.1.14). Honours the registration_enabled
 * setting, assigns the configured default role (never admin), and optionally
 * auto-logs-in unless email verification is required.
 */
class FrontendRegisterController
{
    public function __construct(
        private readonly FrontendAuthManager $auth,
        private readonly SystemViewResolver $systemView,
    ) {}

    public function show(): Response|RedirectResponse
    {
        if (! $this->auth->registrationEnabled()) {
            return redirect()->to(cms_localized_route('cms.auth.login'))
                ->withErrors(['email' => __('Registration is currently disabled.')]);
        }

        // Theme-first (theme::auth.register) → Core fallback (cms::auth.register),
        // noindex enforced at the HTTP layer.
        return $this->systemView->renderNoindexResponse('register');
    }

    public function register(Request $request): RedirectResponse
    {
        if (! $this->auth->registrationEnabled()) {
            abort(403, 'Registration is disabled.');
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', new SafeEmailAddress, 'max:255', new \TheNguyen\CMS\Validation\Rules\IdentityEmail],
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);

        $user = $this->auth->register($data, $request);

        // Auto-login only when verification is not gating access.
        if ($this->auth->autoLoginAfterRegistration() && ! $this->auth->emailVerificationRequired()) {
            $this->auth->login($user, false, $request);

            return redirect()->to(app(\TheNguyen\CMS\Http\Support\FrontendIntendedUrl::class)->pull($request, $this->defaultRedirect()));
        }

        if ($this->auth->emailVerificationRequired()) {
            return redirect()->to(cms_localized_route('cms.auth.login'))
                ->with('status', __('Please check your email to verify your account.'));
        }

        return redirect()->to(cms_localized_route('cms.auth.login'))
            ->with('status', __('Registration complete. You can now sign in.'));
    }

    private function defaultRedirect(): string
    {
        return \Illuminate\Support\Facades\Route::has('cms.account') ? cms_localized_route('cms.account') : '/';
    }
}
