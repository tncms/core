<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use TheNguyen\CMS\Upgrade\UpgradeJournal;

/**
 * The journal refusal names the real cause on every platform.
 * A link or a second name of a regular file is UNSAFE; an entry that is not a regular file
 * (a directory: link count >= 2 on POSIX) is UNREADABLE. Both stay refusals; nothing is removed.
 */
final class UpgradeJournalClassificationTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-p04-j1-'.getmypid().'-'.bin2hex(random_bytes(3));
        mkdir($this->dir.'/attempt/txn', 0775, true);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->dir);
    }

    private function journal(): UpgradeJournal
    {
        return new UpgradeJournal($this->dir.'/attempt/txn/journal.jsonl');
    }

    private function path(): string
    {
        return $this->dir.'/attempt/txn/journal.jsonl';
    }

    private function assertRefusedWith(string $why, UpgradeJournal $journal): void
    {
        $this->assertFalse($journal->isSafe());
        $this->assertSame($why, $journal->unsafeReason());
        try {
            $journal->events();
            $this->fail('events() must refuse');
        } catch (RuntimeException $e) {
            $this->assertSame($why, $e->getMessage());
        }
    }

    public function test_a_missing_journal_is_safe_and_has_no_events(): void
    {
        $this->assertNull($this->journal()->unsafeReason());
        $this->assertSame([], $this->journal()->events());
    }

    public function test_a_regular_single_named_journal_is_read_and_written(): void
    {
        $journal = $this->journal();
        $journal->append('intent', ['step' => 1]);
        $this->assertNull($journal->unsafeReason());
        $this->assertCount(1, $journal->events());
    }

    public function test_a_directory_at_the_journal_path_is_unreadable_not_a_link(): void
    {
        mkdir($this->path());
        $this->assertRefusedWith(UpgradeJournal::UNREADABLE, $this->journal());
        $this->assertDirectoryExists($this->path(), 'never removed');
    }

    public function test_a_hard_linked_journal_stays_unsafe(): void
    {
        file_put_contents($this->path(), '');
        if (! @link($this->path(), $this->dir.'/other-name')) {
            $this->markTestSkipped('hard links are not available here');
        }
        $this->assertRefusedWith(UpgradeJournal::UNSAFE, $this->journal());
    }

    public function test_a_symlinked_journal_stays_unsafe(): void
    {
        file_put_contents($this->dir.'/target', '');
        if (! @symlink($this->dir.'/target', $this->path())) {
            $this->markTestSkipped('symbolic links need a privilege this runner lacks');
        }
        $this->assertRefusedWith(UpgradeJournal::UNSAFE, $this->journal());
    }

    public function test_an_unreadable_regular_journal_reports_unreadable_on_open(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('file modes do not deny an owner here (Windows or root)');
        }
        file_put_contents($this->path(), "{}\n");
        chmod($this->path(), 0);
        try {
            $this->assertNull($this->journal()->unsafeReason(), 'a plain file is not a link');
            $this->journal()->events();
            $this->fail('an unreadable journal must not be read as empty');
        } catch (RuntimeException $e) {
            $this->assertSame(UpgradeJournal::UNREADABLE, $e->getMessage());
        } finally {
            chmod($this->path(), 0644);
        }
    }

    private function rrmdir(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);

            return;
        }
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->rrmdir($dir.'/'.$entry);
            }
        }
        @rmdir($dir);
    }
}
