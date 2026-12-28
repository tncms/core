<?php

declare(strict_types=1);

namespace Tests\Feature\Security\G3;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use TheNguyen\CMS\Services\ExtensionInstallTransaction;

/**
 * P09 G3 WP-A4, TD-CORE-035 ("install() busy path not journaled"): a "Run installation" refused because another
 * process holds the plugin's operation lock leaves the same single terminal BUSY journal row as activate, deactivate
 * and delete do, so the refusal is auditable. The lock is held by an INDEPENDENT process behind a ready barrier.
 */
final class InstallBusyJournalTest extends TestCase
{
    use RefreshDatabase;

    private function root(): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-g3-ibusy-'.getmypid();
    }

    protected function setUp(): void
    {
        parent::setUp();
        File::deleteDirectory($this->root());
        File::ensureDirectoryExists($this->root().DIRECTORY_SEPARATOR.'ibusy');
        File::put($this->root().'/ibusy/plugin.json', (string) json_encode(['name' => 'Busy', 'slug' => 'ibusy', 'version' => '1.0.0', 'author' => 'G3']));
        config(['cms.paths.plugins' => $this->root()]);
        app('cms.extension')->flushRegistry();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root());
        parent::tearDown();
    }

    private function busyRows(string $action, string $slug): int
    {
        return DB::table('cms_security_events')->where('action', $action)->get()
            ->filter(static function ($r) use ($slug): bool {
                $state = (array) json_decode((string) $r->after_state, true);

                return ($state['target'] ?? null) === $slug && ($state['stage'] ?? null) === 'busy';
            })->count();
    }

    public function test_an_install_refused_as_busy_is_journaled_like_the_other_lifecycle_operations(): void
    {
        $ready = $this->root().DIRECTORY_SEPARATOR.'ready';
        $holder = new Process([PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); touch($argv[2]); sleep(30);', ExtensionInstallTransaction::lockPathFor($this->root(), 'ibusy'), $ready]);
        $holder->start();

        try {
            for ($i = 0; $i < 150 && ! is_file($ready); $i++) {
                usleep(100_000);
            }
            $this->assertFileExists($ready, 'the independent process holds the plugin lock');

            $result = app('cms.plugin_lifecycle')->install('ibusy', \Tests\Support\TrustedLifecycle::actor());
            $this->assertFalse($result->success, 'refused while another process holds the plugin');

            // Control: activate refused the same way is journaled (existing behaviour).
            $this->assertFalse(app('cms.plugin_lifecycle')->activate('ibusy', \Tests\Support\TrustedLifecycle::actor())->success);
        } finally {
            $holder->stop(0);
        }

        $this->assertSame(1, $this->busyRows('plugin.activate', 'ibusy'), 'control: activate busy row');
        $this->assertSame(1, $this->busyRows('plugin.install', 'ibusy'), 'install busy row');
    }
}
