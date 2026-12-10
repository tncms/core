<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

use ZipArchive;

/**
 * Reads the identity a package declares INSIDE its own bytes, without
 * extracting anything (ADR 08 check 13: manifest identity must equal the
 * attestation). Same manifest authorities Core already uses:
 *   - plugin: the single plugin.json of the archive (ExtensionInstaller rule);
 *   - theme:  the single theme.json of the archive;
 *   - core:   the root tncms-upgrade.json (product TNCMS, target_version), slug "tncms".
 *
 * Fail closed (null → identity_mismatch) on anything a later extractor could
 * read differently: more than one candidate manifest (case-insensitive), a
 * path with "..", an absolute path, a drive/stream colon, a NUL byte, or more
 * entries than Core's upgrade archive ceiling.
 */
final class PackageManifestReader
{
    private const MANIFESTS = ['plugin' => 'plugin.json', 'theme' => 'theme.json', 'core' => 'tncms-upgrade.json'];

    private const MAX_MANIFEST_BYTES = 262_144;

    private const MAX_ENTRIES = 80_000;

    public function read(string $zipPath, string $type): ?PackageIdentity
    {
        $manifest = self::MANIFESTS[$type] ?? null;
        if ($manifest === null || ! class_exists(ZipArchive::class)) {
            return null;
        }
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            return null;
        }
        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                return null;
            }
            $index = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = is_array($stat) ? str_replace('\\', '/', (string) $stat['name']) : '';
                if ($name === '' || str_contains($name, "\0") || str_contains($name, ':') || str_starts_with($name, '/')
                    || in_array('..', explode('/', $name), true)) {
                    return null;
                }
                if (str_ends_with($name, '/') || strtolower(basename($name)) !== $manifest) {
                    continue;
                }
                if ($index !== null || basename($name) !== $manifest || ($type === 'core' && $name !== $manifest)) {
                    return null; // ambiguous, case variant, or a core manifest outside the archive root
                }
                $index = $i;
                $size = (int) $stat['size'];
            }
            if ($index === null || $size > self::MAX_MANIFEST_BYTES) {
                return null;
            }
            $raw = $zip->getFromIndex($index);
        } finally {
            $zip->close();
        }
        $data = is_string($raw) ? json_decode($raw, true, 32) : null;
        if (! is_array($data)) {
            return null;
        }
        if ($type === 'core') {
            return ($data['product'] ?? null) === 'TNCMS' && is_string($data['target_version'] ?? null)
                ? new PackageIdentity('core', TrustVocabulary::CORE_SLUG, $data['target_version']) : null;
        }

        return is_string($data['slug'] ?? null) && is_string($data['version'] ?? null) ? new PackageIdentity($type, $data['slug'], $data['version']) : null;
    }
}
