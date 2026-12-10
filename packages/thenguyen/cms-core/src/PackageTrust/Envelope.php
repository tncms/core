<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * Verify-only view of the signed envelope used by root metadata, revocations
 * and recovery bundles: { "signed": <payload>, "signatures": [ {kid, sig} ] },
 * sig = base64 Ed25519 over TNCJ-1(signed). Core never signs.
 */
final class Envelope
{
    /**
     * Number of DISTINCT allowed keys with a valid signature. Unknown kids and
     * bad signatures add no weight; duplicates count once.
     *
     * @param  array<string, string>  $allowed  kid => raw 32-byte public key
     */
    public static function validSigners(array $envelope, array $allowed): int
    {
        self::assertShape($envelope);
        $message = Tncj1::encode($envelope['signed']);
        $seen = [];
        foreach ($envelope['signatures'] as $s) {
            $kid = $s['kid'];
            if (isset($seen[$kid]) || ! isset($allowed[$kid])) {
                continue;
            }
            if (Kid::verify($s['sig'], $message, $allowed[$kid])) {
                $seen[$kid] = true;
            }
        }

        return count($seen);
    }

    public static function assertShape(mixed $envelope): void
    {
        if (! is_array($envelope) || ! self::keysAre($envelope, ['signatures', 'signed'])) {
            throw new TrustException('malformed_document', 'An envelope has exactly "signed" and "signatures".');
        }
        if (! is_array($envelope['signed']) || array_is_list($envelope['signed']) || ! is_array($envelope['signatures'])
            || ! array_is_list($envelope['signatures']) || $envelope['signatures'] === []) {
            throw new TrustException('malformed_document', 'Envelope payload or signature list is malformed.');
        }
        foreach ($envelope['signatures'] as $s) {
            if (! is_array($s) || ! self::keysAre($s, ['kid', 'sig']) || ! Kid::valid($s['kid']) || ! is_string($s['sig'])) {
                throw new TrustException('malformed_document', 'A signature entry is {kid, sig}.');
            }
        }
    }

    /** True when $a has exactly the keys $names (any order). @param list<string> $names */
    public static function keysAre(array $a, array $names): bool
    {
        $keys = array_map('strval', array_keys($a));
        sort($keys, SORT_STRING);
        sort($names, SORT_STRING);

        return $keys === $names;
    }
}
