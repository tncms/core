<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * Classifies one signed tncms.tum.package-attestation/v1 against a verified
 * {@see TrustState} (ADR-TRUST-1 08 order of checks; first failure wins):
 *
 *   attestation shape (exact v1 fields) → document type → algorithm → signer
 *   known in root metadata → role may sign attestations → no TEST root in a
 *   production context → signer/delegation not revoked → key activated at
 *   certified_at → Ed25519 over TNCJ-1(attestation) → role/delegation scope
 *   (delegation valid at trusted_now) → digest + size → identity → not yanked.
 *
 * The signed payload bytes are the unchanged R6/v1 wire format. Retired keys
 * keep verifying historical attestations; revoked keys never verify anything.
 * Only keys listed by the verified root exist: no keyring, TOFU or legacy path.
 */
final class AttestationVerifier
{
    /**
     * Parse a sidecar file. Accepts {attestation, signature} or the R6 signer
     * file {format: tncms.trust.signed-attestation/v1, request_sha256, attestation, signature}.
     * Duplicate keys, floats, BOMs and unknown fields are malformed, never "unsigned".
     *
     * @return array{attestation: array<string, mixed>, signature: string}
     */
    public static function parseSidecar(string $json): array
    {
        try {
            $doc = Tncj1::decodeStrict($json);
        } catch (TrustException) {
            throw new TrustException('malformed_attestation', 'The attestation sidecar is not strict canonical-compatible JSON.');
        }
        $plain = Envelope::keysAre($doc, ['attestation', 'signature']);
        $wrapped = Envelope::keysAre($doc, ['attestation', 'format', 'request_sha256', 'signature'])
            && $doc['format'] === TrustVocabulary::SIGNED_ATTESTATION
            && is_string($doc['request_sha256']) && preg_match('/^[0-9a-f]{64}$/', $doc['request_sha256']) === 1;
        if ((! $plain && ! $wrapped) || ! is_array($doc['attestation']) || ! is_string($doc['signature']) || $doc['signature'] === '') {
            throw new TrustException('malformed_attestation', 'The sidecar must hold exactly one attestation and one signature.');
        }

        return ['attestation' => $doc['attestation'], 'signature' => $doc['signature']];
    }

    /**
     * @param  mixed  $signed  {attestation, signature} (see parseSidecar)
     * @param  int  $trustedNow  max(system clock, last verified time)
     * @param  array{sha256: string, size: int}|null  $actual  digest of the real bytes
     * @param  list<PackageIdentity|null>  $identities  identities the attestation must equal (expected, manifest); null = unreadable
     */
    public function classify(TrustState $state, mixed $signed, bool $production, int $trustedNow, ?array $actual = null, array $identities = [], ?string $channel = null): AttestationVerdict
    {
        if (! TrustVocabulary::cryptoAvailable()) {
            return new AttestationVerdict('crypto_unavailable');
        }
        $a = is_array($signed) ? ($signed['attestation'] ?? null) : null;
        $sig = is_array($signed) ? ($signed['signature'] ?? null) : null;
        if (! is_array($a) || ! is_string($sig) || $sig === '' || ! is_string($a['schema'] ?? null)) {
            return new AttestationVerdict('malformed_attestation');
        }
        if ($a['schema'] !== TrustVocabulary::ATTESTATION) {
            return new AttestationVerdict('wrong_document_type');
        }
        if (! self::wellFormed($a)) {
            return new AttestationVerdict('malformed_attestation');
        }
        if (preg_match('/^([a-z0-9]+):/', $a['key_id'], $m) === 1 && $m[1] !== TrustVocabulary::ALG) {
            return new AttestationVerdict('unsupported_algorithm');
        }
        if ($state->isKidRevoked($a['key_id'])) {
            // revoked by a verified revocations document, even if the root no longer lists the key:
            // never downgrade a revoked signer to an overridable unknown_signer
            return new AttestationVerdict('revoked_signer', $a['key_id'], null, null, $a);
        }
        $found = $state->findKey($a['key_id']);
        if ($found === null) {
            return new AttestationVerdict('unknown_signer');
        }
        $verdict = fn (string $reason): AttestationVerdict => new AttestationVerdict($reason, $found['key']['kid'], $found['role'], $found['delegation']['vendor'] ?? null, $a);
        if (! in_array($a['schema'], TrustVocabulary::MAY_SIGN[$found['role']], true)) {
            return $verdict('wrong_role');
        }
        if ($production && $state->environment() !== 'production') {
            return $verdict('test_key_rejected');
        }
        if ($state->isRevoked($found)) {
            return $verdict('revoked_signer');
        }
        if (TrustVocabulary::time($a['certified_at']) < TrustVocabulary::time($found['key']['activates_at'])) {
            return $verdict('key_not_active');
        }
        if (! Kid::verify($sig, Tncj1::encode($a), Kid::rawPublicKey($found['key']['public_key']))) {
            return $verdict('signature_invalid');
        }
        if (! $this->inScope($state, $found, $a, $trustedNow, $channel)) {
            return $verdict('scope_violation');
        }
        if ($actual !== null && (! hash_equals($a['sha256'], $actual['sha256']) || $a['size'] !== $actual['size'])) {
            return $verdict('digest_mismatch');
        }
        foreach ($identities as $identity) {
            if ($identity === null || ! $identity->matches($a)) {
                return $verdict('identity_mismatch');
            }
        }
        if ($state->isYanked($a['type'], $a['slug'], $a['version'], $a['sha256'])) {
            return $verdict('revoked_package');
        }

        return $verdict($state->environment() === 'production' ? 'trusted' : 'trusted_test');
    }

    /** Exact v1 field set and value shapes; v2 fields (issuer, channel…) are not accepted here (M-4 deferred). */
    private static function wellFormed(array $a): bool
    {
        if (! Envelope::keysAre($a, TrustVocabulary::ATTESTATION_FIELDS)) {
            return false;
        }

        return is_string($a['type']) && (TrustVocabulary::PACKAGE_TYPES[$a['type']] ?? null) === $a['package_type']
            && is_string($a['slug']) && preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $a['slug']) === 1
            && is_string($a['version']) && $a['version'] !== '' && strlen($a['version']) <= 64
            && is_string($a['sha256']) && preg_match('/^[0-9a-f]{64}$/', $a['sha256']) === 1
            && is_int($a['size']) && $a['size'] >= 1
            && is_string($a['key_id']) && $a['key_id'] !== ''
            && TrustVocabulary::isTime($a['certified_at']);
    }

    /**
     * core-package covers only core/tncms; the first-party package key never
     * signs a delegated vendor slug; a vendor key covers exactly its own
     * delegation (single owner, not reserved, its types, its channels when the
     * channel is known) while the delegation is valid both at certified_at and at
     * trusted_now (ADR 06: an expired delegation trusts no new install).
     *
     * @param  array{role: string, key: array<string, mixed>, delegation: ?array<string, mixed>}  $found
     */
    private function inScope(TrustState $state, array $found, array $a, int $trustedNow, ?string $channel): bool
    {
        $type = $a['type'];
        $slug = $a['slug'];
        if (! in_array($type, TrustVocabulary::ROLE_TYPES[$found['role']] ?? [], true)) {
            return false;
        }
        if ($found['role'] === 'core-package') {
            return $slug === TrustVocabulary::CORE_SLUG;
        }
        $root = $state->root();
        $delegated = array_values(array_filter($root['delegations'],
            fn (array $d): bool => array_filter($d['scope']['slugs'], fn (string $p): bool => RootMetadata::covers($p, $slug)) !== []));
        if ($found['role'] === 'package') {
            return $delegated === [];
        }
        $d = $found['delegation'];
        $from = TrustVocabulary::time($d['valid_from']);
        $until = TrustVocabulary::time($d['valid_until']);
        $certified = TrustVocabulary::time($a['certified_at']);

        return count($delegated) === 1 && $delegated[0]['vendor'] === $d['vendor'] && in_array($type, $d['scope']['types'], true)
            && array_filter($root['reserved_slugs'], fn (string $p): bool => RootMetadata::covers($p, $slug)) === []
            && ($channel === null || in_array($channel, $d['scope']['channels'], true))
            && $certified >= $from && $certified < $until && $trustedNow >= $from && $trustedNow < $until;
    }
}
