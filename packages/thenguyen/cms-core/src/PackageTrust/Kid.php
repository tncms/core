<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * ADR-TRUST-1 D5 key identity: kid = "ed25519:" + lowercase hex SHA-256 of the
 * RAW 32-byte Ed25519 public key. Documents carry the key as canonical base64.
 */
final class Kid
{
    public const PATTERN = '/^ed25519:[0-9a-f]{64}$/';

    public const PUBLIC_KEY_BYTES = 32;

    public const SIGNATURE_BYTES = 64;

    public static function of(string $rawPublicKey): string
    {
        if (strlen($rawPublicKey) !== self::PUBLIC_KEY_BYTES) {
            throw new TrustException('malformed_key', 'An Ed25519 public key is 32 bytes.');
        }

        return 'ed25519:'.hash('sha256', $rawPublicKey);
    }

    public static function ofBase64(string $publicKey): string
    {
        return self::of(self::rawPublicKey($publicKey));
    }

    /** Strict base64 → 32 raw bytes; the text must be the canonical encoding of those bytes. */
    public static function rawPublicKey(string $publicKey): string
    {
        $raw = base64_decode($publicKey, true);
        if ($raw === false || strlen($raw) !== self::PUBLIC_KEY_BYTES || base64_encode($raw) !== $publicKey) {
            throw new TrustException('malformed_key', 'public_key must be canonical base64 of 32 bytes.');
        }

        return $raw;
    }

    public static function valid(mixed $kid): bool
    {
        return is_string($kid) && preg_match(self::PATTERN, $kid) === 1;
    }

    /** Detached Ed25519 verification over exact bytes; a malformed signature is simply false. */
    public static function verify(string $signatureBase64, string $message, string $rawPublicKey): bool
    {
        if (! TrustVocabulary::cryptoAvailable()) {
            throw new TrustException('crypto_unavailable', 'Ed25519 verification is unavailable (ext-sodium is not loaded).');
        }
        $raw = base64_decode($signatureBase64, true);

        return $raw !== false && strlen($raw) === self::SIGNATURE_BYTES && strlen($rawPublicKey) === self::PUBLIC_KEY_BYTES
            && sodium_crypto_sign_verify_detached($raw, $message, $rawPublicKey);
    }
}
