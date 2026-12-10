<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * The verified, immutable C-3 trust store (ADR-TRUST-1 D11, D12; ADR 08 input 4).
 *
 * It always starts from a LOCALLY PINNED bootstrap and only moves forward:
 *   - root chain: every step verified by {@see RootMetadata::advance()};
 *   - revocations: release-signed, CUMULATIVE (the union of every document
 *     seen; a later document with fewer entries never un-revokes anything),
 *     with a sequence floor;
 *   - feed: release-signed raw bytes with a sequence floor and expiry;
 *   - lastVerifiedAt: the newest issued time of any verified document, so that
 *     trusted_now = max(system clock, lastVerifiedAt) resists clock rollback.
 *
 * Every accepted document is appended to an ordered log (root step,
 * revocations, feed). Replaying the log in order re-verifies each document
 * against the root that was current when it was accepted, so a later release
 * key rotation never invalidates history that was valid at acceptance time.
 *
 * Every with*() returns a NEW state or throws {@see TrustException}; nothing is
 * fetched here (no network), nothing is mutated in place.
 */
final class TrustState
{
    /** @var list<array{kind: string, document: mixed}> */
    private array $log = [];

    /** @var array<string, true> */
    private array $revokedKids = [];

    /** @var array<string, true> */
    private array $revokedVendors = [];

    /** @var array<string, true> */
    private array $yanked = [];

    private int $revocationsSequence = 0;

    private ?string $revocationsSha256 = null;

    private ?int $revocationsIssuedAt = null;

    /** @var array{body: string, header: string, sequence: int, sha256: string, expires_at: ?int, generated_at: int}|null */
    private ?array $feed = null;

    private int $lastVerifiedAt;

    /** @var array<string, mixed>|null documents of a superseded bootstrap (see withCarriedFrom) */
    private ?array $archive = null;

    /** @param array<string, mixed> $root a payload accepted by RootMetadata */
    private function __construct(private readonly array $bootstrap, private array $root)
    {
        $this->lastVerifiedAt = TrustVocabulary::time($root['issued_at']);
    }

    public static function fromBootstrap(mixed $bootstrap): self
    {
        $root = RootMetadata::fromBootstrap($bootstrap);

        return new self($bootstrap, $root);
    }

    public function withRoot(mixed $envelope): self
    {
        $next = RootMetadata::advance($this->root, $envelope);
        if ($next === $this->root) {
            return $this;
        }
        $copy = clone $this;
        $copy->root = $next;
        $copy->log[] = ['kind' => 'root', 'document' => $envelope];
        $copy->lastVerifiedAt = max($copy->lastVerifiedAt, TrustVocabulary::time($next['issued_at']));

        return $copy;
    }

    /** Apply a release-signed revocations document (cumulative, floor-checked, idempotent). */
    public function withRevocations(mixed $envelope): self
    {
        $signed = $this->verifyFreshEnvelope($envelope, TrustVocabulary::REVOCATIONS);
        if (! Envelope::keysAre($signed, ['entries', 'environment', 'expires_at', 'issued_at', 'issuer', 'schema', 'sequence'])
            || ! is_int($signed['sequence']) || $signed['sequence'] < 1 || ! is_array($signed['entries']) || ! array_is_list($signed['entries'])
            || ! TrustVocabulary::isTime($signed['expires_at'])) {
            throw new TrustException('malformed_document', 'Malformed revocations document.');
        }
        $sha = hash('sha256', Tncj1::encode($signed));
        if (self::sequenceVerdict($this->revocationsSequence, $this->revocationsSha256, $signed['sequence'], $sha) === 'rollback_detected') {
            throw new TrustException('rollback_detected', 'Revocations sequence is below the stored floor.');
        }
        if ($signed['sequence'] === $this->revocationsSequence) {
            return $this; // the identical document was already applied
        }
        $copy = $this->withEntries($signed['entries']);
        $copy->revocationsSequence = $signed['sequence'];
        $copy->revocationsSha256 = $sha;
        $copy->revocationsIssuedAt = TrustVocabulary::time($signed['issued_at']);
        $copy->log[] = ['kind' => 'revocations', 'document' => $envelope];
        $copy->lastVerifiedAt = max($copy->lastVerifiedAt, TrustVocabulary::time($signed['issued_at']));

        return $copy;
    }

    /**
     * Apply a release-signed feed (exact body bytes + X-TNCMS-Feed-Signature value).
     * C-3 consumes only sequenced feeds with generated_at (D12 floor + activation).
     */
    public function withFeed(string $body, string $header): self
    {
        $code = $this->classifyFeed($body, $header);
        if ($code !== 'trusted') {
            throw new TrustException($code, 'The update feed is not signed by the release role.');
        }
        $doc = json_decode($body, true, 64);
        if (! is_int($doc['sequence'] ?? null) || $doc['sequence'] < 1) {
            throw new TrustException('malformed_document', 'C-3 requires a sequenced feed.');
        }
        $sha = hash('sha256', $body);
        if ($this->feed !== null && self::sequenceVerdict($this->feed['sequence'], $this->feed['sha256'], $doc['sequence'], $sha) === 'rollback_detected') {
            throw new TrustException('rollback_detected', 'Feed sequence is below the stored floor.');
        }
        if ($this->feed !== null && $this->feed['sha256'] === $sha) {
            return $this;
        }
        $copy = clone $this;
        $copy->feed = [
            'body' => $body, 'header' => $header, 'sequence' => $doc['sequence'], 'sha256' => $sha,
            'expires_at' => TrustVocabulary::isTime($doc['expires_at'] ?? null) ? TrustVocabulary::time($doc['expires_at']) : null,
            'generated_at' => TrustVocabulary::time($doc['generated_at']),
        ];
        $copy->log[] = ['kind' => 'feed', 'document' => ['body' => $body, 'header' => $header]];
        $copy->lastVerifiedAt = max($copy->lastVerifiedAt, $copy->feed['generated_at']);

        return $copy;
    }

    /**
     * Release-signed offline recovery bundle: the chain is walked from THIS
     * state, the bundle must meet the release threshold of the resulting root,
     * then its revocations are applied. A bundle can never add a trust anchor.
     *
     * @return array{0: self, 1: list<array>} new state and the bundled signed attestations
     */
    public function withRecoveryBundle(mixed $envelope): array
    {
        Envelope::assertShape($envelope);
        $b = $envelope['signed'];
        if (! Envelope::keysAre($b, ['attestations', 'chain', 'environment', 'from_sequence', 'issued_at', 'issuer', 'revocations', 'schema', 'to_sequence'])
            || $b['schema'] !== TrustVocabulary::RECOVERY || ! is_array($b['chain']) || ! array_is_list($b['chain'])
            || ! is_array($b['revocations']) || ! array_is_list($b['revocations']) || ! is_array($b['attestations']) || ! array_is_list($b['attestations'])) {
            throw new TrustException('malformed_document', 'Not a tncms.trust.recovery-bundle/v1 document.');
        }
        $state = $this;
        foreach ($b['chain'] as $step) {
            $state = $state->withRoot($step);
        }
        $state->verifyFreshEnvelope($envelope, TrustVocabulary::RECOVERY);
        if ($b['to_sequence'] !== $state->root['sequence']) {
            throw new TrustException('malformed_document', 'The bundle chain does not reach its to_sequence.');
        }
        foreach ($b['revocations'] as $r) {
            $state = $state->withRevocations($r);
        }

        return [$state, $b['attestations']];
    }

    /**
     * Release-role verification of a NEW document: issuer/environment must match
     * the root, and only ACTIVE keys already activated at issued_at and not
     * revoked count (a retired release key signs nothing new).
     *
     * @return array<string, mixed> the signed payload
     */
    public function verifyFreshEnvelope(mixed $envelope, string $schema): array
    {
        Envelope::assertShape($envelope);
        $signed = $envelope['signed'];
        if (($signed['schema'] ?? null) !== $schema) {
            throw new TrustException('wrong_document_type', 'Unexpected trust document type.');
        }
        if (($signed['environment'] ?? null) !== $this->root['environment'] || ($signed['issuer'] ?? null) !== TrustVocabulary::ISSUER
            || ! TrustVocabulary::isTime($signed['issued_at'] ?? null)) {
            throw new TrustException('wrong_document_type', 'issuer/environment/issued_at must match the trusted root.');
        }
        $set = $this->root['roles']['release'];
        $issued = TrustVocabulary::time($signed['issued_at']);
        $allowed = [];
        foreach (RootMetadata::activeKeys($set) as $kid => $raw) {
            if (! isset($this->revokedKids[$kid]) && self::activatedBy($set, $kid, $issued)) {
                $allowed[$kid] = $raw;
            }
        }
        if (Envelope::validSigners($envelope, $allowed) < $set['threshold']) {
            throw new TrustException('wrong_role', 'Not signed by the release role threshold.');
        }

        return $signed;
    }

    /** Feed: exact body bytes; header keyid="<kid>", alg="ed25519", sig="<b64>". Release role only. */
    public function classifyFeed(string $body, string $header): string
    {
        if (preg_match('/^keyid="([^"]+)", alg="([^"]+)", sig="([A-Za-z0-9+\/=]+)"$/', $header, $m) !== 1) {
            return 'unsigned';
        }
        if ($m[2] !== TrustVocabulary::ALG) {
            return 'unsupported_algorithm';
        }
        $doc = json_decode($body, true, 64);
        if (! is_array($doc) || ($doc['schema'] ?? null) !== TrustVocabulary::FEED) {
            return 'wrong_document_type';
        }
        if (Kid::valid($m[1]) && isset($this->revokedKids[$m[1]])) {
            return 'revoked_signer';
        }
        $found = $this->findKey($m[1]);
        if ($found === null) {
            return 'unknown_signer';
        }
        if (! in_array(TrustVocabulary::FEED, TrustVocabulary::MAY_SIGN[$found['role']], true)) {
            return 'wrong_role';
        }
        if ($this->isRevoked($found)) {
            return 'revoked_signer';
        }
        if (! TrustVocabulary::isTime($doc['generated_at'] ?? null)) {
            return 'malformed_document';
        }
        if ($found['key']['status'] !== 'active' || TrustVocabulary::time($doc['generated_at']) < TrustVocabulary::time($found['key']['activates_at'])) {
            return 'key_not_active';
        }

        return Kid::verify($m[3], $body, Kid::rawPublicKey($found['key']['public_key'])) ? 'trusted' : 'signature_invalid';
    }

    /**
     * Find a key by fingerprint kid or by its signed legacy_id alias. Only keys
     * listed by the verified root exist: there is no keyring, TOFU or fallback.
     *
     * @return array{role: string, key: array<string, mixed>, delegation: ?array<string, mixed>}|null
     */
    public function findKey(string $id): ?array
    {
        $match = fn (array $k): bool => $k['kid'] === $id || ($k['legacy_id'] ?? null) === $id;
        foreach ($this->root['root']['keys'] as $k) {
            if ($match($k)) {
                return ['role' => 'root', 'key' => $k, 'delegation' => null];
            }
        }
        foreach (TrustVocabulary::ROLES as $role) {
            foreach ($this->root['roles'][$role]['keys'] as $k) {
                if ($match($k)) {
                    return ['role' => $role, 'key' => $k, 'delegation' => null];
                }
            }
        }
        foreach ($this->root['delegations'] as $d) {
            foreach ($d['keys'] as $k) {
                if ($match($k)) {
                    return ['role' => 'vendor', 'key' => $k, 'delegation' => $d];
                }
            }
        }

        return null;
    }

    /** @param array{role: string, key: array<string, mixed>, delegation: ?array<string, mixed>} $found */
    public function isRevoked(array $found): bool
    {
        return $found['key']['status'] === 'revoked' || isset($this->revokedKids[$found['key']['kid']])
            || ($found['delegation'] !== null && isset($this->revokedVendors[$found['delegation']['vendor']]));
    }

    /** A kid revoked by a verified revocations document, whether or not the current root still lists it. */
    public function isKidRevoked(string $kid): bool
    {
        return isset($this->revokedKids[$kid]);
    }

    public function isYanked(string $type, string $slug, string $version, string $sha256): bool
    {
        return isset($this->yanked[$type."\0".$slug."\0".$version."\0".$sha256]);
    }

    /** D12: lower sequence → rollback_detected; equal sequence with different bytes → rollback_detected. */
    public static function sequenceVerdict(int $floor, ?string $floorSha256, int $sequence, string $sha256): string
    {
        return $sequence < $floor || ($sequence === $floor && $floorSha256 !== null && $floorSha256 !== $sha256) ? 'rollback_detected' : 'accepted';
    }

    /** @return array<string, mixed> */
    public function root(): array
    {
        return $this->root;
    }

    public function environment(): string
    {
        return $this->root['environment'];
    }

    public function rootSequence(): int
    {
        return $this->root['sequence'];
    }

    public function rootExpiresAt(): int
    {
        return TrustVocabulary::time($this->root['expires_at']);
    }

    public function revocationsSequence(): int
    {
        return $this->revocationsSequence;
    }

    public function revocationsIssuedAt(): ?int
    {
        return $this->revocationsIssuedAt;
    }

    public function feedSequence(): ?int
    {
        return $this->feed['sequence'] ?? null;
    }

    public function feedExpiresAt(): ?int
    {
        return $this->feed['expires_at'] ?? null;
    }

    public function lastVerifiedAt(): int
    {
        return $this->lastVerifiedAt;
    }

    /** In-memory only: raise the verified-time floor (never lowers it). Not persisted. */
    public function withLastVerifiedAt(int $time): self
    {
        $copy = clone $this;
        $copy->lastVerifiedAt = max($this->lastVerifiedAt, $time);

        return $copy;
    }

    /**
     * Start of a NEWER pinned bootstrap that supersedes $old (a Core release moved
     * the anchor forward). Only narrow-only data crosses: revoked kids, revoked
     * delegations, yanked packages, the revocations / feed floors and the
     * verified-time floor. No key, role or delegation is carried, so carrying can
     * never add trust. $archive (the old documents) is kept so the carried data
     * stays re-verifiable from its own bootstrap on every load.
     */
    public function withCarriedFrom(self $old, array $archive): self
    {
        $copy = clone $this;
        $copy->revokedKids += $old->revokedKids;
        $copy->revokedVendors += $old->revokedVendors;
        $copy->yanked += $old->yanked;
        if ($old->revocationsSequence > $copy->revocationsSequence) {
            $copy->revocationsSequence = $old->revocationsSequence;
            $copy->revocationsSha256 = $old->revocationsSha256;
            $copy->revocationsIssuedAt = $old->revocationsIssuedAt;
        }
        if ($copy->feed === null || ($old->feed !== null && $old->feed['sequence'] > $copy->feed['sequence'])) {
            $copy->feed = $old->feed;
        }
        $copy->lastVerifiedAt = max($copy->lastVerifiedAt, $old->lastVerifiedAt);
        $copy->archive = $archive;

        return $copy;
    }

    /** @return array{bootstrap: array, log: list<array{kind: string, document: mixed}>, archive?: array} public signed documents only */
    public function documents(): array
    {
        $docs = ['bootstrap' => $this->bootstrap, 'log' => $this->log];
        if ($this->archive !== null) {
            $docs['archive'] = $this->archive;
        }

        return $docs;
    }

    /** @param list<array<string, mixed>> $entries */
    private function withEntries(array $entries): self
    {
        $copy = clone $this;
        foreach ($entries as $e) {
            if (! is_array($e)) {
                throw new TrustException('malformed_document', 'A revocation entry is an object.');
            }
            match ($e['kind'] ?? null) {
                'key' => Kid::valid($e['kid'] ?? null) ? $copy->revokedKids[$e['kid']] = true
                    : throw new TrustException('malformed_document', 'A key revocation needs a kid.'),
                'delegation' => is_string($e['vendor'] ?? null) ? $copy->revokedVendors[$e['vendor']] = true
                    : throw new TrustException('malformed_document', 'A delegation revocation needs a vendor.'),
                'package' => $copy->yanked[self::packageId($e)] = true,
                default => throw new TrustException('malformed_document', 'Unknown revocation kind.'),
            };
        }

        return $copy;
    }

    private static function activatedBy(array $set, string $kid, int $time): bool
    {
        foreach ($set['keys'] as $k) {
            if ($k['kid'] === $kid) {
                return TrustVocabulary::time($k['activates_at']) <= $time;
            }
        }

        return false;
    }

    private static function packageId(array $e): string
    {
        foreach (['type', 'slug', 'version', 'sha256'] as $f) {
            if (! is_string($e[$f] ?? null)) {
                throw new TrustException('malformed_document', 'A package revocation needs type, slug, version, sha256.');
            }
        }

        return $e['type']."\0".$e['slug']."\0".$e['version']."\0".$e['sha256'];
    }
}
