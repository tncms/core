<?php

declare(strict_types=1);

namespace Plugins\TwofaFixture;

use Illuminate\Contracts\Auth\Authenticatable;
use TheNguyen\CMS\Security\AdminAuth\AdminAuthProvider;

/**
 * Mandatory TOTP for every admin user with an enrolled secret, or for all admin users when
 * `twofa-fixture.mandatory` is on (a user without a secret can then never pass). `twofa-fixture.fault`
 * injects provider failures for the Gate 004 tests: throw, timeout, badkey, badpath, type.
 */
final class TotpProvider implements AdminAuthProvider
{
    public function key(): string
    {
        return self::fault() === 'badkey' ? 'Not A Key!' : (string) (settings('twofa-fixture.key', 'totp'));
    }

    public function priority(): int
    {
        return (int) settings('twofa-fixture.priority', 10);
    }

    public function requiresChallenge(Authenticatable $user): bool
    {
        match (self::fault()) {
            'throw' => throw new \RuntimeException('secret store unavailable: /srv/secret/path password=hunter2'),
            'timeout' => throw new \RuntimeException('cURL error 28: Operation timed out after 5000 milliseconds'),
            default => null,
        };

        if (self::fault() === 'type') {
            /** @phpstan-ignore-next-line deliberate contract violation */
            return (fn () => 'yes')();
        }

        return (bool) settings('twofa-fixture.mandatory', false) || self::secretFor($user) !== null;
    }

    public function challengePath(): string
    {
        return self::fault() === 'badpath' ? '/admin/fake-challenge' : '/twofa-fixture/challenge';
    }

    public static function secretFor(Authenticatable $user): ?string
    {
        $secret = settings('twofa-fixture.secret.'.$user->getAuthIdentifier());

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    private static function fault(): string
    {
        return (string) settings('twofa-fixture.fault', '');
    }
}
