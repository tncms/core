<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * Decides whether a STAGED package file is cryptographically trusted.
 *
 *   package bytes → streamed SHA-256 + byte size → attestation sidecar →
 *   pinned trust state (root chain, cumulative revocations, floors) → signer
 *   role / delegation → Ed25519 → scope → digest → expected identity → manifest
 *   identity inside the bytes → yank → freshness / rollback / downgrade
 *
 * It returns a {@see PackageTrustResult} and never installs, extracts,
 * activates, downloads or overwrites anything. The download URL plays no part:
 * trust comes only from the bytes and the signed metadata. It does no network
 * I/O and is not on any request hot path; callers invoke it once per staged
 * package (manual install, a future update executor).
 *
 * Out of scope by design: entitlement, dependency compatibility,
 * update execution, installation identity.
 */
final class PackageTrustVerifier
{
    /** @var callable(): int */
    private $clock;

    public function __construct(
        private readonly AttestationVerifier $attestations = new AttestationVerifier,
        private readonly PackageManifestReader $manifests = new PackageManifestReader,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * @param  string  $packagePath  the staged file whose exact bytes will be used
     * @param  string|null  $sidecar  attestation sidecar JSON text; null = no attestation at all
     * @param  TrustState|null  $state  the verified trust store; null = unavailable
     * @param  PackageIdentity|null  $expected  identity the caller expects (feed entry / requested package)
     * @param  string|null  $installedVersion  remote context only: version currently installed
     */
    public function verify(string $packagePath, ?string $sidecar, ?TrustState $state, TrustContext $context,
        ?PackageIdentity $expected = null, ?string $installedVersion = null): PackageTrustResult
    {
        try {
            return $this->verifyOrThrow($packagePath, $sidecar, $state, $context, $expected, $installedVersion);
        } catch (TrustException $e) {
            return $this->fail($e->reason, $e->getMessage());
        } catch (\Throwable) {
            // never let hostile input escape as an uncaught error; never report it as trusted
            return $this->fail('verification_error', 'The package could not be verified.');
        }
    }

    private function verifyOrThrow(string $packagePath, ?string $sidecar, ?TrustState $state, TrustContext $context,
        ?PackageIdentity $expected, ?string $installedVersion): PackageTrustResult
    {
        if (! TrustVocabulary::cryptoAvailable()) {
            return $this->fail('crypto_unavailable', 'Ed25519 verification is unavailable (ext-sodium is not loaded).');
        }
        if (! is_file($packagePath) || ! is_readable($packagePath)) {
            return $this->fail('package_unreadable', 'The staged package could not be read.');
        }
        $sha = hash_file('sha256', $packagePath);
        $size = filesize($packagePath);
        if (! is_string($sha) || ! is_int($size)) {
            return $this->fail('package_unreadable', 'The staged package could not be hashed.');
        }
        if ($sidecar === null) {
            // stripping the sidecar must not turn a yanked package into an overridable UNSIGNED one
            return $state !== null && $this->yankedByBytes($state, $packagePath, $sha)
                ? $this->fail('revoked_package', self::message('revoked_package'), $sha, $size)
                : $this->fail('unsigned', 'The package has no attestation.', $sha, $size);
        }
        if ($state === null) {
            return $this->fail('trust_store_unavailable', 'No verified trust store is available.', $sha, $size);
        }
        try {
            $signed = AttestationVerifier::parseSidecar($sidecar);
        } catch (TrustException $e) {
            return $this->fail($e->reason, $e->getMessage(), $sha, $size);
        }
        $now = max(($this->clock)(), $state->lastVerifiedAt());
        $type = is_string($signed['attestation']['type'] ?? null) ? $signed['attestation']['type'] : '';
        $identities = [$this->manifests->read($packagePath, $type)];
        if ($expected !== null) {
            array_unshift($identities, $expected);
        }
        $verdict = $this->attestations->classify($state, $signed, $context->production, $now,
            ['sha256' => $sha, 'size' => $size], $identities, $expected?->channel);
        if ($verdict->reason === 'unknown_signer' && $this->yankedByBytes($state, $packagePath, $sha)) {
            $verdict = new AttestationVerdict('revoked_package', $verdict->kid, null, null, $verdict->attestation);
        }

        return $this->result($verdict, $state, $context, $now, $sha, $size, $installedVersion, $expected);
    }

    /** Is the exact byte string yanked under the identity its own manifest declares? */
    private function yankedByBytes(TrustState $state, string $path, string $sha): bool
    {
        foreach (['plugin', 'theme', 'core'] as $type) {
            $id = $this->manifests->read($path, $type);
            if ($id !== null && $state->isYanked($id->type, $id->slug, $id->version, $sha)) {
                return true;
            }
        }

        return false;
    }

    private function result(AttestationVerdict $v, TrustState $state, TrustContext $context, int $now, string $sha, int $size, ?string $installed, ?PackageIdentity $expected): PackageTrustResult
    {
        $classification = $v->classification();
        $warnings = [];
        $auto = false;
        if ($classification->isTrusted()) {
            if ($now >= $state->rootExpiresAt()) {
                $warnings[] = 'trust_metadata_expired';
            }
            $revokedAt = $state->revocationsIssuedAt();
            if ($revokedAt === null || $now - $revokedAt > TrustVocabulary::REVOCATIONS_WARN) {
                $warnings[] = 'revocations_stale';
            }
            if ($context->remote) {
                $expires = $state->feedExpiresAt();
                if ($state->feedSequence() === null || $expires === null || $now >= $expires) {
                    $warnings[] = 'stale_metadata';
                }
                if ($installed !== null && version_compare((string) $v->attestation['version'], $installed, '<=')) {
                    $warnings[] = 'downgrade_refused';
                }
                if ($expected === null || $installed === null) {
                    // an automatic update must be bound to the feed entry and the installed version
                    $warnings[] = 'remote_binding_missing';
                }
                $auto = $context->production && $classification === TrustClassification::TrustedSigned
                    && array_intersect($warnings, ['trust_metadata_expired', 'stale_metadata', 'downgrade_refused', 'remote_binding_missing']) === [];
            }
        }
        $a = $v->attestation;

        return new PackageTrustResult(
            classification: $classification,
            reason: $v->reason,
            message: self::message($v->reason),
            sha256: $sha,
            size: $size,
            warnings: $warnings,
            automaticUpdateAllowed: $auto,
            signerKid: $v->kid,
            signerRole: $v->role,
            vendor: $v->vendor,
            rootSequence: $state->rootSequence(),
            rootEnvironment: $state->environment(),
            identity: $a === null ? null : new PackageIdentity((string) $a['type'], (string) $a['slug'], (string) $a['version']),
        );
    }

    private function fail(string $reason, string $message, ?string $sha = null, ?int $size = null): PackageTrustResult
    {
        return new PackageTrustResult(TrustClassification::fromReason($reason), $reason, $message, $sha, $size);
    }

    private static function message(string $reason): string
    {
        return match ($reason) {
            'trusted' => 'The package is signed by a trusted TN CMS authority.',
            'trusted_test' => 'The package is signed under a TEST trust root (non-production only).',
            'unknown_signer' => 'The attestation is signed by a key the trusted root does not list.',
            'revoked_signer' => 'The signing key or delegation has been revoked.',
            'revoked_package' => 'This exact package has been revoked.',
            'rollback_detected' => 'Older trust metadata was presented.',
            'digest_mismatch' => 'The package bytes do not match the signed digest or size.',
            'identity_mismatch' => 'The package identity does not match the attestation.',
            'signature_invalid' => 'The attestation signature is invalid.',
            'scope_violation' => 'The signer is not authorised for this package.',
            'wrong_role' => 'The signing key belongs to a role that may not sign packages.',
            'test_key_rejected' => 'TEST trust material is not accepted in production.',
            'key_not_active' => 'The signing key was not active at the certification time.',
            default => 'The attestation is not valid.',
        };
    }
}
