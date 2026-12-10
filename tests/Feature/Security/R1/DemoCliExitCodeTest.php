<?php

declare(strict_types=1);

namespace Tests\Feature\Security\R1;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Console\Commands\AbstractDemoCommand;

/**
 * tncms:demo:import exits 0 only on full success, PARTIAL (3)
 * when settings were blocked (partial result, warning output kept), 1 on failure.
 */
final class DemoCliExitCodeTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private const THEME = 'sec-r1-demo-cli';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path('themes/'.self::THEME));
        File::deleteDirectory(public_path('themes/'.self::THEME));
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $settings */
    private function makeDemo(array $settings): void
    {
        $dir = base_path('themes/'.self::THEME);
        File::ensureDirectoryExists($dir.'/demo/d');
        File::put($dir.'/theme.json', (string) json_encode(['name' => self::THEME, 'slug' => self::THEME, 'version' => '1.0.0', 'author' => 't']));
        File::put($dir.'/demo/d/manifest.json', (string) json_encode(['type' => 'theme', 'owner' => self::THEME, 'slug' => 'd', 'name' => 'D', 'version' => '1.0.0', 'files' => ['theme_options' => 'theme-settings.json']]));
        File::put($dir.'/demo/d/theme-settings.json', (string) json_encode(['options' => [], 'settings' => $settings]));
    }

    public function test_a_full_import_exits_zero(): void
    {
        $this->makeDemo(['general.site_tagline' => 'R1']);

        $this->artisan('tncms:demo:import', ['owner' => self::THEME, 'slug' => 'd'])->assertExitCode(0);
    }

    public function test_a_partial_import_exits_with_the_partial_code(): void
    {
        $this->makeDemo(['general.site_tagline' => 'R1', 'theme.active' => 'evil-theme']);

        $this->artisan('tncms:demo:import', ['owner' => self::THEME, 'slug' => 'd'])
            ->expectsOutputToContain('blocked')
            ->assertExitCode(AbstractDemoCommand::PARTIAL);
        $this->assertSame(3, AbstractDemoCommand::PARTIAL);
        $this->assertNotSame('evil-theme', settings('theme.active'));
    }

    public function test_an_unknown_package_exits_with_failure(): void
    {
        $this->artisan('tncms:demo:import', ['owner' => self::THEME, 'slug' => 'missing'])->assertExitCode(1);
    }
}
