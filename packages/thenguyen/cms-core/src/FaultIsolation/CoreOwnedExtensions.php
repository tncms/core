<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation;

use TheNguyen\CMS\Upgrade\CoreOwnership;

/**
 * Core-owned extension identity (Fault Isolation contract §5.4, NF-3; NOD-4
 * option a, provisional). The installed release manifest
 * (`tncms-core.manifest.json`) names Core-owned extension trees in
 * `ownership.replace_dirs` (`themes/default`, `plugins/hello-world`) and lists
 * their files with SHA-256 digests.
 *
 *  - Core-owned slugs are reserved against ZIP install/overwrite (plus the
 *    `default` theme slug always, also without a manifest).
 *  - A Core-owned tree is exempt from the activation-record gate ONLY while its
 *    file set equals the manifest's path => sha256 entries exactly (no extra,
 *    missing or changed file). Mismatch, or no manifest: the extension is
 *    non-Core and needs a record.
 *
 * R2-1: the manifest is unsigned and lives at a PHP-writable path. This check
 * stops ZIP install, overwrite and accidental drift; it is not protection
 * against a filesystem writer (who already has code execution, ACK-2).
 */
final class CoreOwnedExtensions
{
    public const MANIFEST = 'tncms-core.manifest.json';

    /** Always reserved for themes, with or without a release manifest. */
    public const RESERVED_THEME_SLUGS = ['default'];

    private ?array $manifest = null;

    private bool $loaded = false;

    /** @var array<string, bool> per-process memo of tree comparisons */
    private array $matches = [];

    public function __construct(private readonly string $basePath) {}

    /** @return list<string> Core-owned slugs of a type named by the release manifest */
    public function slugs(string $type): array
    {
        $root = $type === 'theme' ? 'themes' : 'plugins';
        $out = [];

        foreach ((array) ($this->manifest()['ownership']['replace_dirs'] ?? []) as $dir) {
            $dir = trim(CoreOwnership::normalize((string) $dir), '/');

            if (preg_match('#^'.$root.'/([^/]+)$#', $dir, $m) === 1) {
                $out[] = $m[1];
            }
        }

        return $out;
    }

    public function isReserved(string $type, string $slug): bool
    {
        return ($type === 'theme' && in_array($slug, self::RESERVED_THEME_SLUGS, true))
            || in_array($slug, $this->slugs($type), true);
    }

    /**
     * Exempt from the record gate: named Core-owned by the manifest AND the tree
     * at $path equals the manifest's file set. $fresh bypasses the per-process memo
     * (the RA-5 fallback switch re-checks uncached).
     */
    public function isVerifiedCoreTree(string $type, string $slug, string $path, bool $fresh = false): bool
    {
        if (! in_array($slug, $this->slugs($type), true)) {
            return false;
        }

        $key = $type.'|'.$slug.'|'.$path;

        if (! $fresh && isset($this->matches[$key])) {
            return $this->matches[$key];
        }

        return $this->matches[$key] = $this->treeEquals(($type === 'theme' ? 'themes/' : 'plugins/').$slug.'/', $path);
    }

    private function treeEquals(string $prefix, string $path): bool
    {
        $expected = [];

        foreach ((array) ($this->manifest()['files'] ?? []) as $rel => $hash) {
            $rel = CoreOwnership::normalize((string) $rel);

            if (str_starts_with($rel, $prefix)) {
                $expected[substr($rel, strlen($prefix))] = (string) $hash;
            }
        }

        if ($expected === [] || ! is_dir($path)) {
            return false;
        }

        $actual = 0;
        $root = rtrim(str_replace('\\', '/', $path), '/');
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $file) {
            if (! $file->isFile() && ! $file->isLink()) {
                continue;
            }

            $rel = CoreOwnership::normalize(substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1));
            $hash = $expected[$rel] ?? null;

            if ($hash === null || $file->isLink() || ! hash_equals($hash, (string) hash_file('sha256', $file->getPathname()))) {
                return false;
            }

            $actual++;
        }

        return $actual === count($expected);
    }

    /** @return array<string, mixed> */
    private function manifest(): array
    {
        if (! $this->loaded) {
            $this->loaded = true;
            $file = rtrim($this->basePath, '\\/').DIRECTORY_SEPARATOR.self::MANIFEST;
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            $this->manifest = is_array($data) ? $data : [];
        }

        return $this->manifest;
    }
}
