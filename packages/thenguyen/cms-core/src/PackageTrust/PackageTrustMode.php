<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * Explicit package-trust enforcement state.
 *
 * Selected ONLY by `cms.package_trust.mode` (env CMS_PACKAGE_TRUST_MODE). It is
 * never inferred from the presence of trust files, a sidecar, a URL or anything
 * Marketplace sends, and nothing switches it automatically.
 *
 *  - LEGACY   (default): trust enforcement not activated — the pre-bootstrap .41
 *             manual-install behaviour. No cryptographic claim is made.
 *  - TEST:    explicit engineering/certification mode against a configured TEST
 *             bootstrap; TRUSTED_TEST may install only here.
 *  - ENFORCED: production policy. Requires the production bootstrap pinned by a
 *             Core release; when it is absent or unusable every install is
 *             INVALID (trust_store_unavailable) — fail closed.
 *
 * An unknown configured value is ENFORCED (fail closed), never LEGACY.
 */
enum PackageTrustMode: string
{
    case Legacy = 'legacy';
    case Test = 'test';
    case Enforced = 'enforced';

    public static function configured(): self
    {
        $value = \function_exists('config') ? config('cms.package_trust.mode', 'legacy') : 'legacy';

        return self::tryFrom(is_string($value) ? strtolower(trim($value)) : '') ?? self::Enforced;
    }

    public function isActive(): bool
    {
        return $this !== self::Legacy;
    }
}
