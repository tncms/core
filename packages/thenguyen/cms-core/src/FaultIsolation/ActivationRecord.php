<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation;

/**
 * The activation record of a plugin or theme (Fault Isolation contract §5.1):
 * `{version, manifest_sha256, activated_at, operation_id}` written only by the
 * activation lifecycle, in the same EXTENSION_STATE transaction as the active
 * set. An extension whose discovered version or manifest bytes differ from its
 * record is "Upgrade incomplete" and runs no code until it is activated again.
 *
 * Records cover the manifest, not code drift under an unchanged manifest (C7 /
 * AR-15 residual: a byte-identical filesystem copy resumes).
 */
final class ActivationRecord
{
    public static function manifestHash(string $manifestFile): ?string
    {
        return is_file($manifestFile) ? (hash_file('sha256', $manifestFile) ?: null) : null;
    }

    /** @return array{version: string, manifest_sha256: string, activated_at: string, operation_id: string} */
    public static function make(string $version, string $manifestFile, string $operationId): array
    {
        return [
            'version' => $version,
            'manifest_sha256' => (string) self::manifestHash($manifestFile),
            'activated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'operation_id' => $operationId,
        ];
    }

    /** True only for a well-formed record naming exactly this version and these manifest bytes. */
    public static function matches(mixed $record, string $version, string $manifestFile): bool
    {
        if (! is_array($record) || ! is_string($record['version'] ?? null) || ! is_string($record['manifest_sha256'] ?? null)) {
            return false;
        }

        $hash = self::manifestHash($manifestFile);

        return $hash !== null
            && hash_equals($record['version'], $version)
            && hash_equals($record['manifest_sha256'], $hash);
    }
}
