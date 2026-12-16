<?php

declare(strict_types=1);

namespace Tests\Feature\Security\AdminEmail;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\Identity\IdentityCutoverGate;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityPreflight;
use TheNguyen\CMS\Security\Identity\SecurityUpgradeBlocked;
use TheNguyen\CMS\Upgrade\IdentityCutoverReadiness;
use TheNguyen\CMS\Upgrade\UpgradeManager;
use TheNguyen\CMS\Upgrade\UpgradeOutcome;
use ZipArchive;

/**
 * The updater takes the identity cutover decision BEFORE backup and maintenance, with the same
 * preflight code and fingerprint as the migration. E-mail verification is reported, never required.
 */
final class IdentityCutoverReadinessTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    private const ID_DIR = 'packages/thenguyen/cms-core/src/Security/Identity/';

    private const MIGRATION = 'packages/thenguyen/cms-core/database/migrations/2026_12_01_000004_security_identity_cutover.php';

    private string $zip;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        @unlink(storage_path(IdentityCutoverGate::APPROVAL_FILE));
        config(['cms.security.identity_approval' => null]);
        $this->zip = tempnam(sys_get_temp_dir(), 'tncms-pkg').'.zip';
    }

    protected function tearDown(): void
    {
        @unlink(storage_path(IdentityCutoverGate::APPROVAL_FILE));
        @unlink($this->zip);
        parent::tearDown();
    }

    /** @return array<string, string> ownership record "files" of a package built from this tree */
    private function package(bool $withCutover = true, ?string $tamper = null): array
    {
        $files = [];
        $zip = new ZipArchive;
        $zip->open($this->zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $rels = array_map(static fn (string $c): string => self::ID_DIR.$c.'.php', ['CanonicalEmail', 'SecurityUpgradeBlocked', 'IdentityCutoverGate', 'PrivilegedIdentityPreflight']);
        if ($withCutover) {
            $rels[] = self::MIGRATION;
        }
        foreach ($rels as $rel) {
            $bytes = (string) file_get_contents(base_path($rel));
            $files[$rel] = hash('sha256', $bytes);
            $zip->addFromString($rel, $rel === $tamper ? $bytes."\n// tampered\n" : $bytes);
        }
        $zip->close();

        return $files;
    }

    private function evaluate(array $files): array
    {
        return IdentityCutoverReadiness::evaluate($this->zip, $files, static fn (): bool => false);
    }

    public function test_a_package_without_the_cutover_needs_nothing(): void
    {
        $r = IdentityCutoverReadiness::evaluate($this->zip, $this->package(false));
        $this->assertSame(IdentityCutoverReadiness::NOT_REQUIRED, $r['state']);
        $this->assertTrue($r['ok']);
    }

    public function test_a_site_that_already_ran_the_cutover_is_never_asked_again(): void
    {
        $this->userWithRole('super-admin');
        // Default migrations table: the cutover is recorded, as on every 1.0.0-beta.7.1.42.1 site.
        $r = IdentityCutoverReadiness::evaluate($this->zip, $this->package());
        $this->assertSame(IdentityCutoverReadiness::NOT_REQUIRED, $r['state']);
        $this->assertTrue($r['ok']);
        $this->assertFileDoesNotExist(storage_path(IdentityCutoverGate::APPROVAL_FILE));
    }

    public function test_missing_approval_is_reported_early_with_the_migration_fingerprint(): void
    {
        $this->userWithRole('super-admin', ['email_verified_at' => null]);
        $r = $this->evaluate($this->package());

        $this->assertSame(IdentityCutoverReadiness::APPROVAL_REQUIRED, $r['state']);
        $this->assertFalse($r['ok']);
        $this->assertSame((new PrivilegedIdentityPreflight)->run()['fingerprint'], $r['fingerprint']);
        $this->assertStringContainsString('cms:security:approve-identities '.$r['fingerprint'], $r['detail']);
        $this->assertStringContainsString('information only, not required', $r['detail']);
        $this->assertSame(1, $r['unverified']);
    }

    public function test_an_unverified_super_admin_never_blocks_an_approved_upgrade(): void
    {
        $this->userWithRole('super-admin', ['email_verified_at' => null]);
        $this->userWithRole('super-admin', ['email_verified_at' => null]);
        IdentityCutoverGate::writeApprovalFile((new PrivilegedIdentityPreflight)->run()['fingerprint']);

        $r = $this->evaluate($this->package());
        $this->assertSame(IdentityCutoverReadiness::READY, $r['state']);
        $this->assertTrue($r['ok']);
        $this->assertSame(['holders' => 2, 'unverified' => 2], ['holders' => $r['holders'], 'unverified' => $r['unverified']]);
    }

    public function test_a_stale_approval_is_refused(): void
    {
        $owner = $this->userWithRole('super-admin', ['email_verified_at' => null]);
        IdentityCutoverGate::writeApprovalFile((new PrivilegedIdentityPreflight)->run()['fingerprint']);

        // Verifying an address after approval is an identity-state change (existing fingerprint semantics).
        DB::table('users')->where('id', $owner->id)->update(['email_verified_at' => now()]);

        $r = $this->evaluate($this->package());
        $this->assertSame(IdentityCutoverReadiness::APPROVAL_STALE, $r['state']);
        $this->assertFalse($r['ok']);
    }

    public function test_blockers_are_reported_before_approval(): void
    {
        $this->userWithRole('super-admin', ['password' => '']);
        DB::table('users')->update(['password' => '']);

        $r = $this->evaluate($this->package());
        $this->assertSame(IdentityCutoverReadiness::BLOCKED, $r['state']);
        $this->assertContains('no_recoverable_super_admin', $r['blocking']);
    }

    public function test_a_tampered_identity_file_refuses_without_running_it(): void
    {
        $this->userWithRole('super-admin');
        $r = $this->evaluate($this->package(true, self::ID_DIR.'PrivilegedIdentityPreflight.php'));
        $this->assertSame(IdentityCutoverReadiness::UNKNOWN, $r['state']);
        $this->assertFalse($r['ok']);
    }

    public function test_installed_verification_is_counted_for_information(): void
    {
        $this->userWithRole('super-admin', ['email_verified_at' => now()]);
        $this->userWithRole('super-admin', ['email_verified_at' => null]);
        $this->assertSame(['holders' => 2, 'unverified' => 1], IdentityCutoverReadiness::installedVerification());
    }

    public function test_the_updater_reports_a_restore_only_when_it_verified_one(): void
    {
        $mgr = app('cms.upgrade');
        $this->assertInstanceOf(UpgradeManager::class, $mgr);
        $method = new \ReflectionMethod($mgr, 'securityOutcome');
        $blocked = SecurityUpgradeBlocked::because(['operator_approval_required'], 'TNSEC1-'.str_repeat('b', 40));
        $id = 'upg_20990101000000_abcdef12';

        $restored = $method->invoke($mgr, $id, new \RuntimeException('wrapped', 0, $blocked), ['ok' => false, 'recovered' => true, 'outcome' => UpgradeOutcome::ROLLED_BACK_VERIFIED]);
        $this->assertSame(IdentityCutoverGate::FAILED_RESTORED, $restored['security_outcome']);
        $this->assertSame('TNSEC1-'.str_repeat('b', 40), $restored['fingerprint']);

        $unverified = $method->invoke($mgr, $id, $blocked, ['ok' => false, 'recovered' => false, 'outcome' => UpgradeOutcome::RECOVERY_REQUIRED]);
        $this->assertSame(IdentityCutoverGate::FAILED_RECOVERY_REQUIRED, $unverified['security_outcome']);

        $other = $method->invoke($mgr, $id, new \RuntimeException('disk full'), ['ok' => false, 'recovered' => true, 'outcome' => UpgradeOutcome::ROLLED_BACK_VERIFIED]);
        $this->assertArrayNotHasKey('security_outcome', $other);
    }

    public function test_on_an_old_site_the_identity_classes_come_from_the_verified_package_bytes(): void
    {
        // A fresh process where the identity classes are not declared, and the package's copy differs from the
        // site's (as for a .41 site that has none): the classes must be loaded from the package, in the private dir.
        $files = [];
        $zip = new ZipArchive;
        $zip->open($this->zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach (['CanonicalEmail', 'SecurityUpgradeBlocked', 'IdentityCutoverGate', 'PrivilegedIdentityPreflight'] as $c) {
            $bytes = file_get_contents(base_path(self::ID_DIR.$c.'.php'))."\n// package copy\n";
            $files[self::ID_DIR.$c.'.php'] = hash('sha256', $bytes);
            $zip->addFromString(self::ID_DIR.$c.'.php', $bytes);
        }
        $files[self::MIGRATION] = hash('sha256', 'm');
        $zip->close();
        $map = tempnam(sys_get_temp_dir(), 'tncms-map');
        file_put_contents($map, json_encode($files));

        $script = <<<'PHP'
            chdir($argv[1]);
            require $argv[1].'/vendor/autoload.php';
            $app = require $argv[1].'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $before = class_exists('TheNguyen\CMS\Security\Identity\PrivilegedIdentityPreflight', false);
            $r = TheNguyen\CMS\Upgrade\IdentityCutoverReadiness::evaluate($argv[2], json_decode(file_get_contents($argv[3]), true), static fn (): bool => false);
            $file = (new ReflectionClass('TheNguyen\CMS\Security\Identity\PrivilegedIdentityPreflight'))->getFileName();
            $again = TheNguyen\CMS\Upgrade\IdentityCutoverReadiness::evaluate($argv[2], json_decode(file_get_contents($argv[3]), true), static fn (): bool => false);
            echo json_encode(['declared_before' => $before, 'state' => $r['state'], 'again' => $again['state'], 'file' => str_replace('\\', '/', (string) $file), 'left' => is_file((string) $file)]), "\n";
            PHP;
        $php = tempnam(sys_get_temp_dir(), 'tncms-sub').'.php';
        file_put_contents($php, "<?php\n".$script);
        try {
            $bin = (new \Symfony\Component\Process\PhpExecutableFinder)->find(false) ?: PHP_BINARY;
            $ini = php_ini_loaded_file();
            $process = new \Symfony\Component\Process\Process(array_merge([$bin], $ini ? ['-c', $ini] : [], [$php, base_path(), $this->zip, $map]),
                base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:']);
            $process->setTimeout(120)->run();
        } finally {
            @unlink($php);
            @unlink($map);
        }

        $out = json_decode(trim((string) strrchr("\n".trim($process->getOutput()), "\n")), true);
        $this->assertIsArray($out, $process->getOutput().$process->getErrorOutput());
        $this->assertFalse($out['declared_before']);
        $this->assertSame(IdentityCutoverReadiness::READY, $out['state'], 'fresh database: no approval needed');
        $this->assertSame(IdentityCutoverReadiness::READY, $out['again'], 'a second evaluation in the same process accepts its own loaded classes');
        $this->assertStringContainsString('storage/framework/tncms-identity/', $out['file']);
        $this->assertFalse($out['left'], 'no package code is left on disk');
    }

    public function test_the_security_outcome_is_persisted_and_shown_on_the_finish_page(): void
    {
        $mgr = app('cms.upgrade');
        $id = 'upg_20990101000002_abcdef56';
        $mgr->store()->rebuild($id, ['upgrade_id' => $id, 'status' => 'failed', 'outcome' => UpgradeOutcome::ROLLED_BACK_VERIFIED, 'recovered' => true, 'failure_stage' => 'migrating']);
        $fp = 'TNSEC1-'.str_repeat('c', 40);

        try {
            (new \ReflectionMethod($mgr, 'securityOutcome'))->invoke($mgr, $id, SecurityUpgradeBlocked::because(['operator_approval_required'], $fp), ['ok' => false, 'recovered' => true, 'outcome' => UpgradeOutcome::ROLLED_BACK_VERIFIED]);
            $state = $mgr->store()->load($id);
            $this->assertSame(IdentityCutoverGate::FAILED_RESTORED, $state['security_outcome']);
            $this->assertSame($fp, $state['security_fingerprint']);

            // The upgrade routes are registered only on an installed site; the view links to them.
            \Illuminate\Support\Facades\Route::group([], base_path('packages/thenguyen/cms-core/routes/upgrade.php'));
            app('router')->getRoutes()->refreshNameLookups();
            $html = view('upgrade.finish', ['step' => 5, 'state' => $state, 'running' => null, 'recovery' => null, 'current' => '1.0.0-beta.7.1.41'])->render();
            $this->assertStringContainsString(IdentityCutoverGate::FAILED_RESTORED, $html);
            $this->assertStringContainsString($fp, $html);
            $this->assertStringContainsString('previous release was restored and verified', $html);
        } finally {
            $dir = $mgr->store()->dir($id);
            array_map('unlink', glob($dir.'/*') ?: []);
            @rmdir($dir);
        }
    }

    public function test_the_system_check_carries_the_identity_decision_and_informational_verification(): void
    {
        $this->userWithRole('super-admin', ['email_verified_at' => null]);
        $mgr = app('cms.upgrade');
        $id = 'upg_20990101000001_abcdef34';
        $files = $this->package();
        $dir = \dirname($mgr->packagePath($id));
        @mkdir($dir, 0777, true);
        // Ownership record inside the package, as a real package carries it.
        $zip = new ZipArchive;
        $zip->open($this->zip);
        $zip->addFromString('tncms-core.manifest.json', json_encode(['files' => $files]));
        $zip->close();
        copy($this->zip, $mgr->packagePath($id));

        try {
            $state = ['upgrade_id' => $id, 'status' => 'verified', 'target_version' => '9.9.9', 'package_sha256' => hash_file('sha256', $this->zip)];
            $checks = collect($mgr->preflightChecks($state))->keyBy('name');

            // Cutover already recorded in this test database: nothing to approve.
            $this->assertTrue($checks['security-identity-approval']['ok']);
            $this->assertTrue($checks['security-identity-approval']['required']);
            $this->assertFalse($checks['admin-email-verification']['ok']);
            $this->assertFalse($checks['admin-email-verification']['required'], 'verification is never an upgrade prerequisite');

            // A package that changed after verification is refused.
            $changed = $state + [];
            $changed['package_sha256'] = str_repeat('0', 64);
            $this->assertFalse($mgr->identityReadiness($changed)['ok']);
        } finally {
            @unlink($mgr->packagePath($id));
            @rmdir($dir);
        }
    }
}
