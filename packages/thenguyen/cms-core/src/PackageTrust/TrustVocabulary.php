<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * Closed vocabulary of the ADR-TRUST-1 wire contract as consumed by Core.
 *
 * Mirrors the accepted Marketplace contract (tncms.trust.root/v1 and the
 * unchanged tncms.tum.package-attestation/v1 bytes). Role semantics are fixed
 * here by schema version: root metadata can never widen what a role may sign.
 * Contains public data only.
 */
final class TrustVocabulary
{
    public const ROOT = 'tncms.trust.root/v1';

    public const REVOCATIONS = 'tncms.trust.revocations/v1';

    public const BOOTSTRAP = 'tncms.trust.bootstrap/v1';

    public const RECOVERY = 'tncms.trust.recovery-bundle/v1';

    public const ATTESTATION = 'tncms.tum.package-attestation/v1';

    public const APP_ATTESTATION = 'tncms.tum.app-artifact-attestation/v1';

    public const SIGNED_ATTESTATION = 'tncms.trust.signed-attestation/v1';

    public const FEED = 'tncms.update/v1';

    public const GRANT = 'tncms.license-grant/v1';

    public const ISSUER = 'tncms';

    public const ALG = 'ed25519';

    public const ENVIRONMENTS = ['production', 'staging', 'test'];

    /** Operational roles delegated by the root; "root" signs only root metadata. */
    public const ROLES = ['core-package', 'package', 'release', 'grant'];

    public const KEY_STATUSES = ['active', 'retired', 'revoked'];

    /** What each role may sign (domain separation). */
    public const MAY_SIGN = [
        'root' => [self::ROOT],
        'core-package' => [self::ATTESTATION],
        'package' => [self::ATTESTATION, self::APP_ATTESTATION],
        'vendor' => [self::ATTESTATION],
        'release' => [self::FEED, self::REVOCATIONS, self::RECOVERY],
        'grant' => [self::GRANT],
    ];

    /** Package types each attestation role may cover. Only core-package covers Core. */
    public const ROLE_TYPES = [
        'core-package' => ['core'],
        'package' => ['plugin', 'theme', 'app'],
        'vendor' => ['plugin', 'theme', 'app'],
    ];

    /** Attestation `type` => required `package_type` (v1 binding). */
    public const PACKAGE_TYPES = ['core' => 'core-upgrade', 'plugin' => 'plugin', 'theme' => 'theme'];

    /** Exact field set of a v1 package attestation (M-4 / v2 deferred). */
    public const ATTESTATION_FIELDS = ['certified_at', 'key_id', 'package_type', 'schema', 'sha256', 'size', 'slug', 'type', 'version'];

    public const CORE_SLUG = 'tncms';

    public const CHANNELS = ['stable', 'beta', 'alpha'];

    /** Freshness windows (seconds). Freshness never decides signature validity. */
    public const REVOCATIONS_WARN = 30 * 86400;

    /**
     * Public keys that are TEST material by publication (Marketplace fixtures and
     * the R6 deterministic vectors). A production root may never list them.
     */
    public const KNOWN_TEST_KIDS = [
        'ed25519:54cdb19238308ac874d02e46513d55c534ee7bf01807e7232e8708e26e596767',
        'ed25519:aa9097d2cfa44e689a19d62b64b3bf7e0a6425bf42bdb62866d17647e8b79e6f',
        'ed25519:9dc42c267131d07b99991dd2af616cec0305563cb6cc8b2d76e30f6f69374d73',
        'ed25519:e0772fd054c737c8f9ce6365291201c39db5d60c584f6eea4dce531af0e3fbc1',
        'ed25519:69e0435158f43775361c257cf30960cd767cefdd728ef5b636ad811874496122',
        'ed25519:1cb3fe0816422874a9846ac5358f3917959c2c6924ed14ec92151a8e90c6bfe8',
        'ed25519:5c694511e5105506a01abb645547c689114bc421a49dae05c788908ae6a5221a',
        'ed25519:428c40bba837ad6f2cd0a90ee23b9b21671c560758c5650c2b99092eb65c0e6a',
        'ed25519:754145f25791e4f6934af02a04cb017b9c35ca85226d423c265a151b99c90e08',
        'ed25519:08e99fb1e8f12b67f5602f7922c75ca0f18f05a6c38e59d3a81574adaff8c114',
        'ed25519:d0c52aa84729d23845371e92373f9e18d86166a105d7ac2e4548265d76f8254b',
        'ed25519:f920f060a7c70c14c02bf3c6fc949519a2ef75b9e3985e6733d2b56f5894f759',
        'ed25519:fc0516495af6134c9b56491e3fbfa632564ad1e895a0c9b60d4a1a3c5eee96f6',
        'ed25519:996962108e0c1d59fbdd88e26adbd8872fb2a0af90f488603e07408f92bcb453',
        'ed25519:49a48ce18e9cf21d7b68a021ae0bfe6a5b7211bdfe3a0424599ba4e72bfea83f',
        'ed25519:a775cb3c243cbd672c40f90c0a391b97bb63700b89c530e7bc19c8a1e407adc6',
    ];

    public static function isTime(mixed $v): bool
    {
        // strict calendar round-trip: 2026-02-30T… would otherwise roll over silently
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $v) === 1
            && ($t = strtotime($v)) !== false && gmdate('Y-m-d\TH:i:s\Z', $t) === $v;
    }

    public static function time(string $v): int
    {
        return (int) strtotime($v);
    }

    public static function isTestId(mixed $id): bool
    {
        return is_string($id) && str_starts_with($id, 'tum-test-');
    }

    /** Ed25519 is provided by ext-sodium only; no polyfill, no fallback. */
    public static function cryptoAvailable(): bool
    {
        return \extension_loaded('sodium') && \function_exists('sodium_crypto_sign_verify_detached');
    }
}
