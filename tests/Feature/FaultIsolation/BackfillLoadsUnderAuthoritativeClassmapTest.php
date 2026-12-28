<?php

declare(strict_types=1);

namespace Tests\Feature\FaultIsolation;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Support\ChildPhp;
use Tests\TestCase;

/**
 * WP-B-FINALIZATION-R1 (RF-1, P09-NEW-005). The backfill migration also runs in the previous release's
 * updater process. Where that site's Composer autoloader is an authoritative classmap (composer
 * dump-autoload --classmap-authoritative), a class the old classmap does not list cannot be loaded at
 * all: the real upgrade then failed with 'Class "…ActivationRecordBackfill" not found' (reproduced,
 * WP-B-FINALIZATION-R1/RF1/evidence). The migration must make its two new classes available itself,
 * from their canonical files, without ever declaring a class twice, and fail loudly otherwise.
 */
final class BackfillLoadsUnderAuthoritativeClassmapTest extends TestCase
{
    private const SRC = 'packages/thenguyen/cms-core/src/FaultIsolation/';

    private const MIGRATION = 'packages/thenguyen/cms-core/database/migrations/2026_12_20_000001_backfill_extension_activation_records.php';

    private ?string $tmp = null;

    protected function tearDown(): void
    {
        if ($this->tmp !== null) {
            File::deleteDirectory($this->tmp);
        }
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function child(string $mode, int $times, string $via = 'require', ?string $migration = null): array
    {
        $args = [...ChildPhp::command(), base_path('tests/Fixtures/FaultIsolation/backfill_loader_child.php'), base_path(), $mode, (string) $times, $via];
        if ($migration !== null) {
            $args[] = $migration;
        }
        $process = new Process($args, base_path(), null, null, 120);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());

        $lines = [];
        foreach (preg_split('/\R/', trim($process->getOutput())) as $line) {
            [$key, $value] = explode(' ', $line, 2) + [1 => ''];
            $lines[$key.(in_array($key, ['declared', 'precondition'], true) ? ' '.strstr($value, '=', true) : '')] = $value;
        }

        return $lines;
    }

    private function assertDeclaredFromSource(array $out, string $name): void
    {
        $class = 'TheNguyen\CMS\FaultIsolation\\'.$name;
        $this->assertStringStartsWith('=true ', substr($out['declared '.$class] ?? '', strlen($class)), $name.' declared');
        $this->assertStringEndsWith(self::SRC.$name.'.php', $out['declared '.$class], $name.' comes from its canonical file');
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? ''));
    }

    public function test_under_an_authoritative_classmap_the_migration_still_provides_its_classes(): void
    {
        foreach (['require', 'filesystem'] as $via) {
            $out = $this->child('authoritative', 1, $via);

            $this->assertStringEndsWith('loadable=false', $out['precondition TheNguyen\CMS\FaultIsolation\ActivationRecordBackfill loadable'] ?? '', 'emulation: the previous loader cannot find the new class');
            $this->assertSame('Illuminate\Database\Migrations\Migration', $out['migration'] ?? null, $via);
            $this->assertDeclaredFromSource($out, 'ActivationRecord');
            $this->assertDeclaredFromSource($out, 'ActivationRecordBackfill');
        }
    }

    public function test_requiring_the_migration_repeatedly_never_declares_a_class_twice(): void
    {
        foreach (['authoritative', 'normal', 'preloaded'] as $mode) {
            $out = $this->child($mode, 3);
            $this->assertSame('Illuminate\Database\Migrations\Migration', $out['migration'] ?? null, $mode);
            $this->assertDeclaredFromSource($out, 'ActivationRecord');
            $this->assertDeclaredFromSource($out, 'ActivationRecordBackfill');
        }
    }

    public function test_a_new_process_loads_the_classes_through_its_own_autoloader(): void
    {
        $out = $this->child('normal', 1, 'filesystem');

        $this->assertDeclaredFromSource($out, 'ActivationRecordBackfill');
        $this->assertDeclaredFromSource($out, 'ActivationRecord');
    }

    /** A copy of the migration in a package tree whose class file is missing, or does not declare the class. */
    private function brokenPackage(string $backfillSource): string
    {
        $this->tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-rf1-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->tmp.'/database/migrations');
        File::ensureDirectoryExists($this->tmp.'/src/FaultIsolation');
        File::copy(base_path(self::SRC.'ActivationRecord.php'), $this->tmp.'/src/FaultIsolation/ActivationRecord.php');
        if ($backfillSource !== '') {
            File::put($this->tmp.'/src/FaultIsolation/ActivationRecordBackfill.php', $backfillSource);
        }
        File::copy(base_path(self::MIGRATION), $migration = $this->tmp.'/database/migrations/'.basename(self::MIGRATION));

        return $migration;
    }

    public function test_a_missing_class_file_fails_loudly_and_names_the_class(): void
    {
        $out = $this->child('authoritative', 1, 'require', $this->brokenPackage(''));

        $this->assertStringContainsString('RuntimeException', $out['error'] ?? '');
        $this->assertStringContainsString('TheNguyen\CMS\FaultIsolation\ActivationRecordBackfill', $out['error']);
        $this->assertStringContainsString('missing', $out['error']);
    }

    public function test_a_class_file_that_does_not_declare_the_class_fails_loudly(): void
    {
        $out = $this->child('authoritative', 1, 'require', $this->brokenPackage("<?php\n// not the class\n"));

        $this->assertStringContainsString('RuntimeException', $out['error'] ?? '');
        $this->assertStringContainsString('does not declare', $out['error']);
        $this->assertStringContainsString('ActivationRecordBackfill', $out['error']);
    }
}
