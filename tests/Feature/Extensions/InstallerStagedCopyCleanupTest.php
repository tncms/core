<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\TrustedLifecycle;
use Tests\TestCase;
use ZipArchive;

/**
 * A refused archive leaves no private staged copy behind. A ZIP entry name the filesystem cannot
 * create (a newline, refused by Windows at extraction) is refused without leaking storage/app/tncms-installer.
 */
final class InstallerStagedCopyCleanupTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/odid7-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->root.'/plugins');
        config(['cms.paths.plugins' => $this->root.'/plugins']);
        app('cms.extension')->flushRegistry();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    /** @return list<string> */
    private function staged(): array
    {
        return glob(storage_path('app/tncms-installer').'/*') ?: [];
    }

    public function test_an_entry_name_the_filesystem_cannot_create_is_refused_without_leaking_the_staged_copy(): void
    {
        $before = $this->staged();
        $zipPath = $this->root.'/nl.zip';
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString("nl\n/plugin.json", (string) json_encode(['name' => 'NL', 'slug' => "nl\n", 'version' => '1.0.0', 'author' => 'Test']));
        $zip->close();

        $result = app('cms.extension_installer')->installPluginFromZip($zipPath, false, TrustedLifecycle::actor());

        $this->assertFalse($result->success);
        $this->assertSame($before, $this->staged(), 'no staged copy or temp directory is left behind');
        $this->assertDirectoryDoesNotExist($this->root."/plugins/nl\n");
    }
}
