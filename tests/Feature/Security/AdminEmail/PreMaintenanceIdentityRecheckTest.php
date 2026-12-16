<?php

declare(strict_types=1);

namespace Tests\Feature\Security\AdminEmail;

use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;
use TheNguyen\CMS\Upgrade\CoreOwnership;
use TheNguyen\CMS\Upgrade\IdentityCutoverReadiness;
use TheNguyen\CMS\Upgrade\UpgradeManager;
use TheNguyen\CMS\Upgrade\UpgradeOutcome;
use TheNguyen\CMS\Upgrade\UpgradePackage;
use TheNguyen\CMS\Upgrade\UpgradeState;
use ZipArchive;

/**
 * Early Security Preflight: an operator approval that goes stale between the system
 * check and the apply is refused right before maintenance: REJECTED, lock released, no file changed,
 * maintenance never entered. Self-contained (inline ownership model), so it needs no private tooling.
 */
final class PreMaintenanceIdentityRecheckTest extends TestCase
{
    private const MODEL = [
        'replace_dirs' => ['app', 'packages/thenguyen/cms-core'],
        'replace_files' => ['artisan'],
        'preserve_prefixes' => ['.env', 'storage/'],
        'preserve_siblings' => [],
        'regenerate_commands' => [],
    ];

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/').'/tncms-pmr-'.bin2hex(random_bytes(5));
        @mkdir($this->tmp, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->tmp);
        parent::tearDown();
    }

    #[Test]
    public function a_stale_approval_after_the_system_check_is_refused_before_maintenance(): void
    {
        $root = $this->tmp.'/site';
        $this->payload($root, '1.0.0-beta.7.1.15', 'v1');
        $this->write($root.'/tools/distribution/manifest.php', '<?php return '.var_export(['core_ownership' => self::MODEL], true).';');
        $this->write($root.'/.env', "APP_KEY=base64:AAAA\n");
        $files = CoreOwnership::ownedFiles($root, self::MODEL);
        $this->write($root.'/tncms-core.manifest.json', (string) json_encode(['product' => 'TNCMS', 'version' => '1.0.0-beta.7.1.15',
            'ownership' => self::MODEL, 'files' => $files, 'file_count' => count($files)]));
        $pkgZip = $this->tmp.'/pkg.zip';
        $this->package($pkgZip, '1.0.0-beta.7.2.0', '1.0.0-beta.7.0.0');
        $before = file_get_contents($root.'/packages/thenguyen/cms-core/src/Support/CmsInfo.php');

        $mgr = new class($root) extends UpgradeManager {
            public int $maintenanceEntered = 0;

            public bool $stale = false;

            public function __construct(string $root)
            {
                parent::__construct($root, null, null, static function () {
                    throw new RuntimeException('no db in engine test');
                });
            }

            public function identityReadiness(array $state): array
            {
                return $this->stale
                    ? ['state' => IdentityCutoverReadiness::APPROVAL_STALE, 'ok' => false, 'detail' => 'the stored approval does not match (fingerprint now TNSEC1-'.str_repeat('d', 40).')',
                        'fingerprint' => 'TNSEC1-'.str_repeat('d', 40), 'blocking' => ['operator_approval_stale_or_mismatched'], 'holders' => 1, 'unverified' => 1]
                    : ['state' => IdentityCutoverReadiness::READY, 'ok' => true, 'detail' => 'approved', 'fingerprint' => null, 'blocking' => [], 'holders' => 1, 'unverified' => 0];
            }

            protected function enterMaintenance(): void
            {
                $this->maintenanceEntered++;
            }

            protected function exitMaintenance(): void {}

            protected function runMigrations(): void {}

            protected function refreshCaches(array $model): void {}

            // This engine has no database (its PDO resolver throws), whatever the test suite's default connection is.
            protected function databaseIsDumpable(): bool
            {
                return false;
            }
        };

        $id = $mgr->receivePackage($pkgZip, fn (string $dest) => copy($pkgZip, $dest))['id'];
        $this->assertTrue($mgr->verifyPackage($id)['ok']);
        $mgr->store()->transition($id, UpgradeState::PREFLIGHT_PASSED, 'preflight ok (test)');
        $this->assertTrue($mgr->runBackup($id)['ok']);

        // An identity changed after the operator approved: the approval is stale now.
        $mgr->stale = true;
        $apply = $mgr->apply($id);

        $this->assertFalse($apply['ok']);
        $this->assertSame(UpgradeOutcome::REJECTED, $apply['outcome']);
        $this->assertSame(IdentityCutoverReadiness::APPROVAL_STALE, $apply['security_identity']);
        $this->assertStringContainsString('Security identity cutover not ready', $apply['reason']);
        $this->assertSame(0, $mgr->maintenanceEntered, 'maintenance is never entered');
        $this->assertFalse($mgr->lock()->isLocked(), 'the upgrade lock is released');
        $this->assertSame($before, file_get_contents($root.'/packages/thenguyen/cms-core/src/Support/CmsInfo.php'), 'no Core file changed');
        $state = $mgr->store()->load($id);
        $this->assertSame(UpgradeState::FAILED, $state['status']);
        $this->assertSame(['no files or data were changed'], $state['recovery_notes']);
    }

    private function payload(string $root, string $version, string $marker): void
    {
        $this->write($root.'/packages/thenguyen/cms-core/src/Support/CmsInfo.php',
            "<?php\nnamespace TheNguyen\\CMS\\Support;\nfinal class CmsInfo { public const VERSION = '$version'; }\n");
        $this->write($root.'/app/Http/Kernel.php', "<?php // core $marker\n");
        $this->write($root.'/artisan', "#!/usr/bin/env php\n<?php // $marker\n");
    }

    private function package(string $destZip, string $version, string $minSource): void
    {
        $tree = $this->tmp.'/pkgtree';
        $this->payload($tree, $version, 'v2');
        $files = CoreOwnership::ownedFiles($tree, self::MODEL);
        $core = (string) json_encode(['product' => 'TNCMS', 'version' => $version, 'ownership' => self::MODEL,
            'files' => $files, 'file_count' => count($files)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $this->write($tree.'/'.UpgradePackage::CORE_MANIFEST, $core);
        $this->write($tree.'/'.UpgradePackage::UPGRADE_MANIFEST, (string) json_encode([
            'product' => 'TNCMS', 'package_type' => 'core-upgrade', 'target_version' => $version,
            'minimum_supported_source_version' => $minSource, 'php_requirement' => '8.3.0', 'has_migrations' => false,
            'core_manifest_file' => UpgradePackage::CORE_MANIFEST, 'core_manifest_sha256' => hash('sha256', $core),
        ]));

        $zip = new ZipArchive();
        $zip->open($destZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $len = strlen($tree) + 1;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $zip->addFile($f->getPathname(), substr(str_replace('\\', '/', $f->getPathname()), $len));
        }
        $zip->close();
        $this->rrmdir($tree);
    }

    private function write(string $path, string $contents): void
    {
        @mkdir(\dirname($path), 0775, true);
        file_put_contents($path, $contents);
    }

    private function rrmdir(string $dir): void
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
