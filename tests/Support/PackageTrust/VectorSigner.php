<?php

declare(strict_types=1);

namespace Tests\Support\PackageTrust;

use TheNguyen\CMS\PackageTrust\Tncj1;

/**
 * TEST-ONLY adversarial signer for package trust negative tests.
 *
 * Keys derive from the PUBLISHED Marketplace seed label
 * "TNCMS-TRUST-TEST-VECTOR-ONLY/<name>" (generate_trust_vectors.php), so they
 * are exactly the keys of the Marketplace vector roots; every one of them is in
 * TrustVocabulary::KNOWN_TEST_KIDS and can never be trusted by a production
 * root. Nothing here is reachable from Core runtime code (tests/ only), no
 * secret is stored on disk, and secrets are zeroed after each signature.
 */
final class VectorSigner
{
    public const LABEL = 'TNCMS-TRUST-TEST-VECTOR-ONLY/';

    public static function kid(string $name): string
    {
        $pair = self::pair($name);
        $kid = 'ed25519:'.hash('sha256', sodium_crypto_sign_publickey($pair));
        sodium_memzero($pair);

        return $kid;
    }

    /** Detached base64 Ed25519 signature over exact bytes. */
    public static function sign(string $name, string $message): string
    {
        $pair = self::pair($name);
        $secret = sodium_crypto_sign_secretkey($pair);
        $sig = base64_encode(sodium_crypto_sign_detached($message, $secret));
        sodium_memzero($secret);
        sodium_memzero($pair);

        return $sig;
    }

    /**
     * A v1 attestation sidecar signed by $name over TNCJ-1(attestation).
     *
     * @param  array<string, mixed>  $fields  type, slug, version, package_type, sha256, size (+ overrides)
     */
    public static function sidecar(string $name, array $fields, string $certifiedAt = '2026-11-16T00:00:00Z', ?string $keyId = null): string
    {
        $attestation = ['schema' => 'tncms.tum.package-attestation/v1'] + $fields + ['key_id' => $keyId ?? self::kid($name), 'certified_at' => $certifiedAt];

        return json_encode(['attestation' => $attestation, 'signature' => self::sign($name, Tncj1::encode($attestation))], JSON_UNESCAPED_SLASHES);
    }

    /** A signed envelope {signed, signatures} over TNCJ-1(payload). */
    public static function envelope(array $payload, string ...$names): array
    {
        $sigs = [];
        foreach ($names as $n) {
            $sigs[] = ['kid' => self::kid($n), 'sig' => self::sign($n, Tncj1::encode($payload))];
        }

        return ['signed' => $payload, 'signatures' => $sigs];
    }

    /** Feed header value for exact body bytes. */
    public static function feedHeader(string $name, string $body): string
    {
        return 'keyid="'.self::kid($name).'", alg="ed25519", sig="'.self::sign($name, $body).'"';
    }

    private static function pair(string $name): string
    {
        return sodium_crypto_sign_seed_keypair(hash('sha256', self::LABEL.$name, true));
    }
}
