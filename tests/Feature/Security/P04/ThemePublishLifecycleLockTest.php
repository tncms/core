<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use TheNguyen\CMS\Services\ExtensionInstallTransaction;

/**
 * `theme:publish` (with or without --clean) takes the theme's
 * extension operation lock, so it never deletes or copies public/themes/{slug} while a theme
 * lifecycle operation (install, update, delete, deactivate) holds that slug.
 */
final class ThemePublishLifecycleLockTest extends TestCase
{
    use RefreshDatabase;

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-p04-d7-'.getmypid();
        File::deleteDirectory($this->root);
        File::copyDirectory(base_path('themes/default'), $this->root.'/themes/default');
        File::ensureDirectoryExists($this->root.'/themes/default/assets');
        File::put($this->root.'/themes/default/assets/new.css', 'new');
        File::ensureDirectoryExists($this->root.'/public/default');
        File::put($this->root.'/public/default/old.css', 'old');
        config(['cms.paths.themes' => $this->root.'/themes', 'cms.paths.theme_assets' => $this->root.'/public']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_publish_clean_is_refused_while_the_theme_lifecycle_holds_the_slug(): void
    {
        $handle = fopen(ExtensionInstallTransaction::lockPathFor($this->root.'/themes', 'default'), 'c');
        $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB), 'fixture: lifecycle lock held');

        try {
            $this->artisan('theme:publish', ['theme' => 'default', '--clean' => true])->assertExitCode(1);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $this->assertFileExists($this->root.'/public/default/old.css', 'nothing deleted');
        $this->assertFileDoesNotExist($this->root.'/public/default/new.css', 'nothing copied');
    }

    public function test_publish_clean_runs_when_the_slug_is_free(): void
    {
        $this->artisan('theme:publish', ['theme' => 'default', '--clean' => true])->assertExitCode(0);

        $this->assertFileDoesNotExist($this->root.'/public/default/old.css');
        $this->assertSame('new', File::get($this->root.'/public/default/new.css'));
    }
}
