<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Identity;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use TheNguyen\CMS\Security\TrustedOrigin;

/**
 * Laravel's e-mail verification notification, pointing at the administrator verification page.
 *
 * Same mechanism as the frontend link: a temporary signed URL (HMAC with APP_KEY, expiry
 * `auth.verification.expire`), carrying the account id and sha1 of the CURRENT e-mail. Nothing is
 * stored server-side. Being a {@see VerifyEmail}, it is also cancelled by the SecurityLinkNotificationGuard
 * when APP_URL is not a trusted origin. Deliberately not queued: it is always sent with notifyNow().
 */
final class AdminVerifyEmail extends VerifyEmail
{
    public const ROUTE = 'filament.admin.pages.verify-admin';

    protected function verificationUrl($notifiable): string
    {
        // Built on the trusted origin like every Core security link, never on the request's Host header.
        return app(TrustedOrigin::class)->urls()->temporarySignedRoute(
            self::ROUTE,
            Carbon::now()->addMinutes(self::expiryMinutes()),
            [
                'id' => $notifiable->getKey(),
                'hash' => sha1((string) $notifiable->getEmailForVerification()),
            ],
        );
    }

    public static function expiryMinutes(): int
    {
        return max(1, (int) Config::get('auth.verification.expire', 60));
    }
}
