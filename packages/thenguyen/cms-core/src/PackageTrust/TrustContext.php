<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * How a verification is being asked for (ADR 08 input 5):
 *   - production: a non-production (TEST/staging) root is refused with
 *     test_key_rejected, never reported as TRUSTED_TEST;
 *   - remote: the package came through an update feed, so feed freshness,
 *     rollback and downgrade decide automatic-update eligibility.
 * The default is production. A non-production context is honoured only for
 * the local/testing application environments (ADR 05 development root).
 */
final class TrustContext
{
    private function __construct(public readonly bool $production, public readonly bool $remote) {}

    public static function production(bool $remote = false): self
    {
        return new self(true, $remote);
    }

    public static function nonProduction(bool $remote = false): self
    {
        return new self(false, $remote);
    }

    public static function forApplicationEnvironment(string $environment, bool $remote = false): self
    {
        return in_array($environment, ['local', 'testing'], true) ? self::nonProduction($remote) : self::production($remote);
    }
}
