<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * tncms.trust.root/v1 structure rules, the pinned bootstrap and chain walking
 * (ADR-TRUST-1 D2, D12, D13; R6 03-ROOT-METADATA "chain rules").
 *
 * Payload (all fields required, no others): schema, issuer "tncms",
 * environment production|staging|test, sequence >= 1, issued_at < expires_at,
 * root {threshold, keys}, roles {core-package, package, release, grant},
 * delegations [ {vendor, threshold, keys, scope {types, slugs, channels},
 * valid_from, valid_until} ], reserved_slugs [ ].
 * Key: {kid, alg "ed25519", public_key, status active|retired|revoked, activates_at, legacy_id?, test?}.
 */
final class RootMetadata
{
    private const TOP = ['delegations', 'environment', 'expires_at', 'issued_at', 'issuer', 'reserved_slugs', 'roles', 'root', 'schema', 'sequence'];

    private const SLUG = '/^[a-z0-9][a-z0-9-]{0,63}(-\*)?$/';

    /** @param array<string, mixed> $p */
    public static function validate(array $p): void
    {
        if (! Envelope::keysAre($p, self::TOP)) {
            throw new TrustException('malformed_document', 'Root metadata has exactly the v1 fields.');
        }
        if ($p['schema'] !== TrustVocabulary::ROOT) {
            throw new TrustException('wrong_document_type', 'Not tncms.trust.root/v1.');
        }
        if ($p['issuer'] !== TrustVocabulary::ISSUER || ! in_array($p['environment'], TrustVocabulary::ENVIRONMENTS, true)) {
            throw new TrustException('malformed_document', 'issuer must be tncms; environment production|staging|test.');
        }
        if (! is_int($p['sequence']) || $p['sequence'] < 1) {
            throw new TrustException('malformed_document', 'sequence is an integer >= 1.');
        }
        if (! TrustVocabulary::isTime($p['issued_at']) || ! TrustVocabulary::isTime($p['expires_at'])
            || TrustVocabulary::time($p['expires_at']) <= TrustVocabulary::time($p['issued_at'])) {
            throw new TrustException('malformed_document', 'issued_at < expires_at, both UTC.');
        }
        $env = $p['environment'];
        $seen = ['kid' => [], 'legacy' => []];
        self::keySet($p['root'], $env, 'root', $seen);
        if (! is_array($p['roles']) || ! Envelope::keysAre($p['roles'], TrustVocabulary::ROLES)) {
            throw new TrustException('malformed_document', 'roles are exactly core-package, grant, package, release.');
        }
        foreach (TrustVocabulary::ROLES as $role) {
            self::keySet($p['roles'][$role], $env, $role, $seen);
        }
        $reserved = self::slugList($p['reserved_slugs'], 'reserved_slugs', allowEmpty: true);
        if (! is_array($p['delegations']) || ! array_is_list($p['delegations'])) {
            throw new TrustException('malformed_document', 'delegations is a list.');
        }
        $claimed = [];
        $vendors = [];
        foreach ($p['delegations'] as $d) {
            self::delegation($d, $env, $seen);
            if (isset($vendors[$d['vendor']])) {
                throw new TrustException('malformed_document', 'A vendor may hold only one delegation.');
            }
            $vendors[$d['vendor']] = true;
            foreach ($d['scope']['slugs'] as $slug) {
                foreach (array_merge($reserved, $claimed) as $other) {
                    if (self::overlaps($slug, $other)) {
                        throw new TrustException('scope_overlap', 'A delegation scope overlaps a reserved or delegated slug.');
                    }
                }
            }
            $claimed = array_merge($claimed, $d['scope']['slugs']);
        }
    }

    /**
     * Verify a locally pinned bootstrap: its root equals the snapshot's root and
     * the snapshot meets that root's threshold. A root is never trusted because a
     * server supplied it; the bootstrap is the only starting point.
     *
     * @return array<string, mixed> the trusted root payload
     */
    public static function fromBootstrap(mixed $bootstrap): array
    {
        if (! is_array($bootstrap) || ! Envelope::keysAre($bootstrap, ['environment', 'root', 'schema', 'snapshot'])
            || $bootstrap['schema'] !== TrustVocabulary::BOOTSTRAP) {
            throw new TrustException('malformed_document', 'Not a tncms.trust.bootstrap/v1 document.');
        }
        Envelope::assertShape($bootstrap['snapshot']);
        $p = $bootstrap['snapshot']['signed'];
        self::validate($p);
        if ($p['environment'] !== $bootstrap['environment'] || Tncj1::encode($p['root']) !== Tncj1::encode($bootstrap['root'])) {
            throw new TrustException('bootstrap_mismatch', 'The bootstrap root differs from its snapshot.');
        }
        if (Envelope::validSigners($bootstrap['snapshot'], self::activeKeys($p['root'])) < $p['root']['threshold']) {
            throw new TrustException('root_threshold_not_met', 'The snapshot does not meet its root threshold.');
        }

        return $p;
    }

    /**
     * One chain step. Lower sequence, or equal sequence with different bytes →
     * rollback_detected; skipped sequence → sequence_gap. Signed by the CURRENT
     * root threshold and, when the root set changes, also by the NEW one.
     *
     * @return array<string, mixed> the new trusted payload
     */
    public static function advance(array $current, mixed $envelope): array
    {
        Envelope::assertShape($envelope);
        $next = $envelope['signed'];
        self::validate($next);
        if ($next['environment'] !== $current['environment']) {
            throw new TrustException('environment_mismatch', 'Root metadata cannot change environment.');
        }
        if ($next['sequence'] <= $current['sequence']) {
            if ($next['sequence'] === $current['sequence'] && Tncj1::encode($next) === Tncj1::encode($current)) {
                return $current;
            }
            throw new TrustException('rollback_detected', 'Root metadata sequence is not above the trusted sequence.');
        }
        if ($next['sequence'] !== $current['sequence'] + 1) {
            throw new TrustException('sequence_gap', 'Root metadata must advance one sequence at a time.');
        }
        if (Envelope::validSigners($envelope, self::activeKeys($current['root'])) < $current['root']['threshold']) {
            throw new TrustException('root_threshold_not_met', 'Not signed by the trusted root threshold.');
        }
        if (Envelope::validSigners($envelope, self::activeKeys($next['root'])) < $next['root']['threshold']) {
            throw new TrustException('new_root_threshold_not_met', 'A root change must also be signed by the new root threshold.');
        }

        return $next;
    }

    /** @return array<string, string> kid => raw public key of the ACTIVE keys of a key set */
    public static function activeKeys(array $set): array
    {
        $out = [];
        foreach ($set['keys'] as $k) {
            if ($k['status'] === 'active') {
                $out[$k['kid']] = Kid::rawPublicKey($k['public_key']);
            }
        }

        return $out;
    }

    /** "acme-*" covers every slug that starts with "acme-"; exact slugs cover themselves. */
    public static function covers(string $pattern, string $slug): bool
    {
        return str_ends_with($pattern, '*') ? str_starts_with($slug, substr($pattern, 0, -1)) : $pattern === $slug;
    }

    public static function overlaps(string $a, string $b): bool
    {
        $pa = str_ends_with($a, '*') ? substr($a, 0, -1) : null;
        $pb = str_ends_with($b, '*') ? substr($b, 0, -1) : null;

        return match (true) {
            $pa === null && $pb === null => $a === $b,
            $pa !== null && $pb === null => str_starts_with($b, $pa),
            $pa === null && $pb !== null => str_starts_with($a, $pb),
            default => str_starts_with($pa, $pb) || str_starts_with($pb, $pa),
        };
    }

    private static function keySet(mixed $set, string $env, string $where, array &$seen): void
    {
        if (! is_array($set) || ! Envelope::keysAre($set, ['keys', 'threshold']) || ! is_array($set['keys'])
            || ! array_is_list($set['keys']) || $set['keys'] === []) {
            throw new TrustException('malformed_document', $where.' is {threshold, keys:[...]} with at least one key.');
        }
        $active = 0;
        foreach ($set['keys'] as $k) {
            self::key($k, $env, $seen);
            $active += $k['status'] === 'active' ? 1 : 0;
        }
        if (! is_int($set['threshold']) || $set['threshold'] < 1 || $set['threshold'] > $active) {
            throw new TrustException('threshold_invalid', $where.' threshold must be 1..number of active keys.');
        }
    }

    private static function key(mixed $k, string $env, array &$seen): void
    {
        $required = ['alg', 'kid', 'public_key', 'status', 'activates_at'];
        if (! is_array($k) || array_diff($required, array_keys($k)) !== []
            || array_diff(array_keys($k), [...$required, 'legacy_id', 'test']) !== []) {
            throw new TrustException('malformed_document', 'A key is {kid, alg, public_key, status, activates_at, legacy_id?, test?}.');
        }
        if ($k['alg'] !== TrustVocabulary::ALG) {
            throw new TrustException('unsupported_algorithm', 'Only ed25519 keys are allowed.');
        }
        if (! is_string($k['public_key']) || ! Kid::valid($k['kid']) || Kid::ofBase64($k['public_key']) !== $k['kid']) {
            throw new TrustException('kid_mismatch', 'kid must equal ed25519:sha256(public key).');
        }
        if (! in_array($k['status'], TrustVocabulary::KEY_STATUSES, true) || ! TrustVocabulary::isTime($k['activates_at'])) {
            throw new TrustException('malformed_document', 'status active|retired|revoked and activates_at are required.');
        }
        if (array_key_exists('legacy_id', $k) && (! is_string($k['legacy_id']) || preg_match('/^[a-z0-9-]{1,64}$/', $k['legacy_id']) !== 1)) {
            throw new TrustException('malformed_document', 'legacy_id is a lowercase id.');
        }
        if (array_key_exists('test', $k) && $k['test'] !== true) {
            throw new TrustException('malformed_document', 'test is either absent or true.');
        }
        $isTest = ($k['test'] ?? false) === true || TrustVocabulary::isTestId($k['legacy_id'] ?? null)
            || in_array($k['kid'], TrustVocabulary::KNOWN_TEST_KIDS, true);
        if ($env === 'production' && $isTest) {
            throw new TrustException('test_key_rejected', 'A test key cannot appear in production root metadata.');
        }
        if ($env !== 'production' && ($k['test'] ?? false) !== true) {
            throw new TrustException('test_flag_required', 'Every key of a non-production root must carry "test": true.');
        }
        if (isset($seen['kid'][$k['kid']]) || (isset($k['legacy_id']) && isset($seen['legacy'][$k['legacy_id']]))) {
            throw new TrustException('duplicate_key', 'A key may appear only once in root metadata (one role per key).');
        }
        $seen['kid'][$k['kid']] = true;
        if (isset($k['legacy_id'])) {
            $seen['legacy'][$k['legacy_id']] = true;
        }
    }

    private static function delegation(mixed $d, string $env, array &$seen): void
    {
        if (! is_array($d) || ! Envelope::keysAre($d, ['keys', 'scope', 'threshold', 'valid_from', 'valid_until', 'vendor'])) {
            throw new TrustException('malformed_document', 'A delegation is {vendor, threshold, keys, scope, valid_from, valid_until}.');
        }
        if (! is_string($d['vendor']) || preg_match('/^[a-z0-9][a-z0-9-]{1,38}$/', $d['vendor']) !== 1 || $d['vendor'] === TrustVocabulary::ISSUER) {
            throw new TrustException('malformed_document', 'vendor is a lowercase id other than tncms.');
        }
        self::keySet(['threshold' => $d['threshold'], 'keys' => $d['keys']], $env, 'vendor', $seen);
        $scope = $d['scope'];
        if (! is_array($scope) || ! Envelope::keysAre($scope, ['channels', 'slugs', 'types'])) {
            throw new TrustException('malformed_document', 'scope is {types, slugs, channels}.');
        }
        if (! self::stringList($scope['types']) || array_diff($scope['types'], TrustVocabulary::ROLE_TYPES['vendor']) !== []) {
            throw new TrustException('scope_violation', 'A delegation covers plugin/theme/app only, never core.');
        }
        if (! self::stringList($scope['channels']) || array_diff($scope['channels'], TrustVocabulary::CHANNELS) !== []) {
            throw new TrustException('malformed_document', 'channels must be a subset of stable, beta, alpha.');
        }
        self::slugList($scope['slugs'], 'scope.slugs', allowEmpty: false);
        if (! TrustVocabulary::isTime($d['valid_from']) || ! TrustVocabulary::isTime($d['valid_until'])
            || TrustVocabulary::time($d['valid_until']) <= TrustVocabulary::time($d['valid_from'])) {
            throw new TrustException('malformed_document', 'valid_from < valid_until.');
        }
    }

    /** A non-empty list of strings (array_diff on nested arrays would raise a PHP warning, not a TrustException). */
    private static function stringList(mixed $list): bool
    {
        return is_array($list) && $list !== [] && array_is_list($list) && array_filter($list, 'is_string') === $list;
    }

    /** @return list<string> */
    private static function slugList(mixed $list, string $where, bool $allowEmpty): array
    {
        if (! is_array($list) || ! array_is_list($list) || (! $allowEmpty && $list === [])) {
            throw new TrustException('malformed_document', $where.' is a list of slugs.');
        }
        foreach ($list as $s) {
            if (! is_string($s) || preg_match(self::SLUG, $s) !== 1 || $s === TrustVocabulary::CORE_SLUG) {
                throw new TrustException('malformed_document', $where.' entries are slugs or "prefix-*".');
            }
        }
        if (count(array_unique($list)) !== count($list)) {
            throw new TrustException('malformed_document', $where.' has duplicates.');
        }

        return $list;
    }
}
