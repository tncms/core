<?php

declare(strict_types=1);

namespace Tests\Support\PackageTrust;

use ZipArchive;

/** Temp-dir ZIP builder for package trust tests (removed in tearDown). */
trait BuildsTrustPackages
{
    private ?string $trustTmp = null;

    protected function tmpDir(): string
    {
        if ($this->trustTmp === null) {
            $this->trustTmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-c3-test-'.bin2hex(random_bytes(6));
            mkdir($this->trustTmp, 0700, true);
        }

        return $this->trustTmp;
    }

    /** @param array<string, string> $files */
    protected function makeZip(string $name, array $files): string
    {
        $path = $this->tmpDir().DIRECTORY_SEPARATOR.$name;
        $z = new ZipArchive;
        $z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $entry => $body) {
            $z->addFromString($entry, $body);
        }
        $z->close();

        return $path;
    }

    protected function pluginZip(string $slug, string $version, string $name = ''): string
    {
        return $this->makeZip($name !== '' ? $name : $slug.'-'.$version.'.zip', [
            $slug.'/plugin.json' => json_encode(['name' => $slug, 'slug' => $slug, 'version' => $version, 'author' => 'TEST']),
            $slug.'/src/Provider.php' => "<?php\n",
        ]);
    }

    /** @return array{type: string, slug: string, version: string, package_type: string, sha256: string, size: int} */
    protected function fieldsFor(string $path, string $type, string $slug, string $version): array
    {
        return ['type' => $type, 'slug' => $slug, 'version' => $version, 'package_type' => ['core' => 'core-upgrade', 'plugin' => 'plugin', 'theme' => 'theme'][$type],
            'sha256' => hash_file('sha256', $path), 'size' => filesize($path)];
    }

    protected function removeTrustTmp(): void
    {
        if ($this->trustTmp === null || ! is_dir($this->trustTmp)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->trustTmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->trustTmp);
        $this->trustTmp = null;
    }
}
