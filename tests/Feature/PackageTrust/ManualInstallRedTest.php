<?php

declare(strict_types=1);

namespace Tests\Feature\PackageTrust;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * With trust enforcement
 * explicitly selected (TEST), an unsigned plugin ZIP must not reach extraction
 * and install without a package trust policy decision.
 */
final class ManualInstallRedTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/tncms-c3mi-red-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->root.'/plugins');
        config(['cms.paths.plugins' => $this->root.'/plugins', 'cms.package_trust.mode' => 'test']);
        $this->app->forgetInstance('cms.extension_installer');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_an_unsigned_plugin_does_not_reach_extraction_without_a_trust_decision_when_enforcement_is_selected(): void
    {
        $zip = $this->root.'/red-plugin.zip';
        $z = new ZipArchive;
        $z->open($zip, ZipArchive::CREATE);
        $z->addFromString('red-plugin/plugin.json', json_encode(['name' => 'Red', 'slug' => 'red-plugin', 'version' => '1.0.0', 'author' => 'TEST']));
        $z->close();

        $result = app('cms.extension_installer')->installPluginFromZip($zip, false, \Tests\Support\TrustedLifecycle::actor());

        $this->assertFalse($result->success, 'an unsigned package was installed with no trust decision');
        $this->assertDirectoryDoesNotExist($this->root.'/plugins/red-plugin');
    }
}
