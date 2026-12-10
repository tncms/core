<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Upgrade;

use ZipArchive;

/**
 * Security baseline of a Core source tree.
 *
 * A monotonic epoch that a release raises when it fixes a security defect. A Core upgrade never
 * moves an installation to a tree with a lower epoch, whatever its version number says: the
 * frozen 1.0.0-beta.7.1.42 is newer than 1.0.0-beta.7.1.41.1 but lacks its security fixes.
 *
 * The epoch is read from the source of THIS FILE, never from a manifest field. In a package it
 * is the archive entry whose SHA-256 is recorded in the ownership record (tncms-core.manifest.json,
 * itself bound by tncms-upgrade.json "core_manifest_sha256"), so the baseline cannot be changed
 * without changing the package's integrity chain. On the site it is the installed file: installed
 * code, not an editable setting. A package or a site without the file predates the mechanism
 * (epoch 0). The epoch only orders packages; it does not authenticate their origin.
 */
final class SecurityBaseline
{
    /** Raise in a release that fixes a security defect; never lower it. */
    public const EPOCH = 1;

    public const FILE = 'packages/thenguyen/cms-core/src/Upgrade/SecurityBaseline.php';

    /** The epoch declared by a copy of this file, or null when it is not exactly one declaration. */
    public static function parse(string $source): ?int
    {
        return preg_match_all('/^    public const EPOCH = (\d{1,6});\r?$/m', $source, $m) === 1 ? (int) $m[1][0] : null;
    }

    /** The installed tree's epoch: 0 without the file, null when the file is present but unreadable. */
    public static function installed(string $root): ?int
    {
        $file = rtrim($root, '/').'/'.self::FILE;
        if (! is_file($file)) {
            return 0;
        }
        $source = @file_get_contents($file);

        return \is_string($source) ? self::parse($source) : null;
    }

    /**
     * The epoch the package would install, bound to its ownership record.
     *
     * @param  array<string,mixed>  $ownedFiles  the package's verified tncms-core.manifest.json "files"
     * @return array{epoch:?int, reason:string}
     */
    public static function ofPackage(string $zipPath, array $ownedFiles): array
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            return ['epoch' => null, 'reason' => 'the package could not be read'];
        }
        $source = $zip->getFromName(self::FILE);
        $zip->close();
        $listed = $ownedFiles[self::FILE] ?? null;

        if ($listed === null && $source === false) {
            return ['epoch' => 0, 'reason' => 'the package predates security baselines'];
        }
        if (! \is_string($listed) || ! \is_string($source) || ! hash_equals($listed, hash('sha256', $source))) {
            return ['epoch' => null, 'reason' => 'the package security baseline does not match its ownership record'];
        }
        $epoch = self::parse($source);

        return ['epoch' => $epoch, 'reason' => $epoch === null ? 'the package security baseline is unreadable' : 'ok'];
    }

    /** Null when moving from $installed to the package is allowed, otherwise the refusal. */
    public static function refusal(?int $installed, array $package): ?string
    {
        if ($installed === null) {
            return 'The installed Core security baseline cannot be read; the upgrade is refused.';
        }
        if ($package['epoch'] === null) {
            return 'This package is refused: '.$package['reason'].'.';
        }
        if ($package['epoch'] < $installed) {
            return "This package would remove security fixes already installed (security baseline {$package['epoch']} is lower than the installed {$installed}). Use a release that keeps them.";
        }

        return null;
    }
}
