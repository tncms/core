<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use TheNguyen\CMS\Security\RememberedAuthentication;
use TheNguyen\CMS\Security\SecurityRevision;

/**
 * The plaintext value of a remember grant cookie, as RememberedAuthentication::issue() writes it. Tests send it
 * with withCookie(), which encrypts it like EncryptCookies does for a real browser.
 */
final class RememberGrant
{
    /** @param  array<string, mixed>  $override */
    public static function value(Authenticatable $user, string $token, string $surface = RememberedAuthentication::ADMIN, ?int $iat = null, int $minutes = 10080, array $override = []): string
    {
        $iat ??= time();

        return (string) json_encode(array_merge([
            'v' => 1,
            'u' => (string) $user->getAuthIdentifier(),
            'g' => 'web',
            's' => $surface,
            'f' => hash('sha256', $token),
            'r' => SecurityRevision::columnPresent() ? (int) DB::table('users')->where('id', $user->getAuthIdentifier())->value(SecurityRevision::COLUMN) : 0,
            'iat' => $iat,
            'exp' => $iat + $minutes * 60,
        ], $override));
    }
}
