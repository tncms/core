<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * The stable, public C-3 classification (ADR-TRUST-1 05 / 08). Callers branch on
 * this; the finer reason code explains it. Never collapse it to a boolean.
 *
 * UNSIGNED means genuinely unsigned (no attestation at all). Malformed or
 * cryptographically wrong material is INVALID, never UNSIGNED.
 */
enum TrustClassification: string
{
    case TrustedSigned = 'TRUSTED_SIGNED';
    case TrustedTest = 'TRUSTED_TEST';
    case UnknownSigner = 'UNKNOWN_SIGNER';
    case Unsigned = 'UNSIGNED';
    case Invalid = 'INVALID';
    case Revoked = 'REVOKED';
    case Rollback = 'ROLLBACK';

    private const BY_REASON = [
        'trusted' => self::TrustedSigned,
        'trusted_test' => self::TrustedTest,
        'unknown_signer' => self::UnknownSigner,
        'unsigned' => self::Unsigned,
        'revoked_signer' => self::Revoked,
        'revoked_package' => self::Revoked,
        'rollback_detected' => self::Rollback,
    ];

    /** Every other reason code (malformed, signature, digest, identity, scope, role, crypto/store unavailable…) is INVALID. */
    public static function fromReason(string $reason): self
    {
        return self::BY_REASON[$reason] ?? self::Invalid;
    }

    public function isTrusted(): bool
    {
        return $this === self::TrustedSigned || $this === self::TrustedTest;
    }

    /**
     * Whether a FUTURE Super Admin manual-untrusted override may ever be
     * offered. INVALID, REVOKED and ROLLBACK are never overridable. Core does
     * not implement any override; this only states the accepted policy.
     */
    public function overridable(): bool
    {
        return $this === self::Unsigned || $this === self::UnknownSigner;
    }
}
