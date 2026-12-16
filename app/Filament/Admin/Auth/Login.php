<?php

namespace App\Filament\Admin\Auth;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as FilamentLogin;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use TheNguyen\CMS\Security\RememberedAuthentication;

/**
 * Admin sign-in page.
 *
 * - WCAG 1.3.5: Filament renders the e-mail field with autocomplete="on", which names no input purpose. In this
 *   form the e-mail address is the account identifier, so it is marked "username" (the HTML token for a sign-in
 *   identifier, which browsers and password managers pair with the password field's "current-password").
 * - "Remember me" states the policy's duration, is never pre-selected, and is not offered when the policy is
 *   off. The sign-in runs as an admin-panel sign-in, so its remember grant follows the admin policy
 *   ({@see RememberedAuthentication}); the guard enforces that policy whatever the form submits.
 */
class Login extends FilamentLogin
{
    public function authenticate(): ?LoginResponse
    {
        return RememberedAuthentication::asAdminSignIn(fn (): ?LoginResponse => parent::authenticate());
    }

    protected function getEmailFormComponent(): Component
    {
        $component = parent::getEmailFormComponent();

        return $component instanceof TextInput
            ? $component->autocomplete('username')
            : $component;
    }

    protected function getRememberFormComponent(): Component
    {
        $days = intdiv(RememberedAuthentication::adminMinutes(), 1440);
        $label = match (true) {
            $days === 1 => tn_trans('Remember me for 1 day'),
            $days > 1 => tn_trans('Remember me for :days days', ['days' => $days]),
            default => tn_trans('Remember me'),
        };

        return Checkbox::make('remember')
            ->label($label)
            ->default(false)
            ->visible(RememberedAuthentication::adminEnabled());
    }
}
