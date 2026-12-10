<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use TheNguyen\CMS\Upgrade\UpgradeManager;

/**
 * An older package's CLI bridge defines ITS upgrade engine before it
 * boots the site. A security-patched site must refuse to construct an engine that does not keep the
 * installed security baseline, before anything changes.
 */
final class UpgradeEngineBaselineGuardTest extends TestCase
{
    #[Test]
    public function the_installed_engine_is_resolved(): void
    {
        $this->assertInstanceOf(UpgradeManager::class, app('cms.upgrade'));
        $this->assertTrue(\defined(UpgradeManager::class.'::ENFORCES_SECURITY_BASELINE'));
    }

    #[Test]
    public function an_engine_without_baseline_enforcement_is_refused_like_an_old_bridge_would_load_it(): void
    {
        // Same order as upgrade-bridge.php: the package engine class is defined first, then the site boots.
        $script = <<<'PHP'
            namespace TheNguyen\CMS\Upgrade { final class UpgradeManager { public function __construct() { echo "CONSTRUCTED\n"; } } }
            namespace {
                chdir($argv[1]);
                require $argv[1].'/vendor/autoload.php';
                $app = require $argv[1].'/bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                try { app('cms.upgrade'); echo "RESOLVED\n"; } catch (RuntimeException $e) { echo 'REFUSED: '.$e->getMessage()."\n"; }
            }
            PHP;
        $file = tempnam(sys_get_temp_dir(), 'tncms-guard').'.php';
        file_put_contents($file, "<?php\n".$script);
        try {
            $php = (new PhpExecutableFinder)->find(false) ?: PHP_BINARY;
            $ini = php_ini_loaded_file();
            $cmd = array_merge([$php], $ini ? ['-c', $ini] : [], [$file, base_path()]);
            $process = new Process($cmd, base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:']);
            $process->setTimeout(120)->run();
        } finally {
            @unlink($file);
        }

        $out = $process->getOutput().$process->getErrorOutput();
        $this->assertStringContainsString('REFUSED: This upgrade engine predates security baselines', $out, $out);
        $this->assertStringNotContainsString('CONSTRUCTED', $out);
        $this->assertStringNotContainsString('RESOLVED', $out);
        $this->assertSame(1, $process->getExitCode(), 'an operator script must see the refusal as a failure');
    }
}
