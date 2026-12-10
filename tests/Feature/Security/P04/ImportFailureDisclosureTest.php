<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use TheNguyen\CMS\Contracts\DemoImportHandler;
use TheNguyen\CMS\Support\DemoImportContext;
use TheNguyen\CMS\Support\DemoPackage;

/**
 * A failing demo import step never shows the raw exception
 * text (SQL, connection details, paths, secrets) to the admin or the CLI operator. The
 * warning names a reference; the server log keeps the diagnostic with secrets masked.
 */
final class ImportFailureDisclosureTest extends TestCase
{
    use RefreshDatabase;

    public const THEME = 'sec-p04r1-import-fail';

    public const SECRET_MESSAGE = "SQLSTATE[HY000] [1045] Access denied for user 'tn'@'db.internal' (password=hunter2) at C:\\secret\\site\\storage https://cdn.test/f.zip?signature=abc123";

    protected function setUp(): void
    {
        parent::setUp();
        $dir = base_path('themes/'.self::THEME);
        File::ensureDirectoryExists($dir.'/demo/d');
        File::put($dir.'/theme.json', (string) json_encode(['name' => self::THEME, 'slug' => self::THEME, 'version' => '1.0.0', 'author' => 't']));
        File::put($dir.'/demo/d/manifest.json', (string) json_encode([
            'type' => 'theme', 'owner' => self::THEME, 'slug' => 'd', 'name' => 'D', 'version' => '1.0.0',
            'files' => ['custom' => 'custom.json'],
            'handlers' => ['custom' => ThrowingDemoHandler::class],
        ]));
        File::put($dir.'/demo/d/custom.json', '{"a":1}');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path('themes/'.self::THEME));
        parent::tearDown();
    }

    public function test_a_failing_handler_shows_a_reference_and_logs_the_masked_detail(): void
    {
        Log::spy();

        $exit = Artisan::call('tncms:demo:import', ['owner' => self::THEME, 'slug' => 'd']);
        $output = Artisan::output();

        $this->assertStringContainsString("Handler for 'custom' failed (reference DI-", $output);
        foreach (['hunter2', 'SQLSTATE', 'db.internal', 'secret\\site', 'signature=abc123'] as $leak) {
            $this->assertStringNotContainsString($leak, $output, "CLI output must not contain {$leak}");
        }
        $this->assertContains($exit, [0, 3], 'the import itself is not turned into a failure');

        preg_match('/reference (DI-[0-9a-f]{8})/', $output, $m);
        $this->assertNotEmpty($m, 'a reference is shown');
        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($m): bool {
            return str_starts_with($message, 'TN CMS demo import:')
                && $context['reference'] === $m[1]
                && $context['exception'] === \RuntimeException::class
                && str_contains($context['message'], 'password=***')
                && ! str_contains($context['message'], 'hunter2')
                && ! str_contains($context['message'], 'abc123');
        })->once();
    }
}

final class ThrowingDemoHandler implements DemoImportHandler
{
    public function import(DemoPackage $package, array $data, DemoImportContext $context): void
    {
        throw new \RuntimeException(ImportFailureDisclosureTest::SECRET_MESSAGE);
    }
}
