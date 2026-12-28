<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Stand-in for the private Tests\Feature\Upgrade\BuildsUpgradeFixtures on the public line (aliased in
 * tests/bootstrap.php only when the private suite is absent). A real upgrade package needs the private
 * tools/distribution manifest, so every test that asks for one skips with the reason; cleanup still works.
 */
trait PrivateUpgradeFixturesAbsent
{
    public const PRIVATE_FIXTURES_ABSENT = 'Needs the private upgrade fixtures (tests/Feature/Upgrade + tools/distribution), which ship only on the private line; see tests/README.md.';

    protected function buildPackage(string $destZip, string $version, string $minSource, string $product = 'TNCMS', bool $tamperCore = false): void
    {
        $this->markTestSkipped(self::PRIVATE_FIXTURES_ABSENT);
    }

    protected function rrmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $p = "$dir/$e";
            (is_dir($p) && ! is_link($p)) ? $this->rrmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
