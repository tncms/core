<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TheNguyen\CMS\Upgrade\SecurityBaseline;
use ZipArchive;

/**
 * The security baseline contract: a monotonic epoch read
 * from source bound into the package ownership record, never from a manifest field.
 */
final class SecurityBaselineContractTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/').'/tncms-sblc-'.bin2hex(random_bytes(4));
        mkdir($this->tmp, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmp);
    }

    #[Test]
    public function the_shipped_file_declares_one_epoch_and_this_release_establishes_baseline_two(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4).'/'.SecurityBaseline::FILE);
        // Raised to 2 by the admin-action authorization security fix; never lowered.
        $this->assertSame(2, SecurityBaseline::parse($source));
        $this->assertSame(SecurityBaseline::EPOCH, SecurityBaseline::parse($source));
    }

    #[Test]
    public function parse_accepts_exactly_one_declaration(): void
    {
        $decl = "    public const EPOCH = 3;\n";
        $this->assertSame(3, SecurityBaseline::parse("<?php\n".$decl));
        $this->assertNull(SecurityBaseline::parse("<?php\n".$decl.$decl), 'two declarations are ambiguous');
        $this->assertNull(SecurityBaseline::parse("<?php\n// public const EPOCH = 3;\n"));
        $this->assertNull(SecurityBaseline::parse("<?php\n    public const EPOCH = '3';\n"));
        $this->assertSame(3, SecurityBaseline::parse("<?php\r\n    public const EPOCH = 3;\r\n"), 'CRLF copies (FTP text mode, Windows checkouts) still parse');
    }

    #[Test]
    public function installed_epoch_is_zero_without_the_file_and_null_when_unreadable(): void
    {
        $this->assertSame(0, SecurityBaseline::installed($this->tmp));
        @mkdir($this->tmp.'/'.dirname(SecurityBaseline::FILE), 0775, true);
        file_put_contents($this->tmp.'/'.SecurityBaseline::FILE, "<?php // damaged\n");
        $this->assertNull(SecurityBaseline::installed($this->tmp));
        file_put_contents($this->tmp.'/'.SecurityBaseline::FILE, "<?php\n    public const EPOCH = 2;\n");
        $this->assertSame(2, SecurityBaseline::installed($this->tmp));
        $this->removeTree($this->tmp.'/packages');
    }

    #[Test]
    public function the_package_epoch_is_bound_to_the_ownership_record(): void
    {
        $src = "<?php\n    public const EPOCH = 1;\n";
        $sha = hash('sha256', $src);

        $this->assertSame(0, SecurityBaseline::ofPackage($this->zip(null), [])['epoch'], 'legacy package');
        $this->assertSame(1, SecurityBaseline::ofPackage($this->zip($src), [SecurityBaseline::FILE => $sha])['epoch']);
        $this->assertNull(SecurityBaseline::ofPackage($this->zip($src), [])['epoch'], 'present but not owned');
        $this->assertNull(SecurityBaseline::ofPackage($this->zip(null), [SecurityBaseline::FILE => $sha])['epoch'], 'owned but missing');
        $this->assertNull(SecurityBaseline::ofPackage($this->zip("<?php\n    public const EPOCH = 9;\n"), [SecurityBaseline::FILE => $sha])['epoch'], 'edited after the record');
    }

    #[Test]
    public function refusal_rules(): void
    {
        $ok = static fn (?int $e) => ['epoch' => $e, 'reason' => 'x'];
        $this->assertNull(SecurityBaseline::refusal(0, $ok(0)));
        $this->assertNull(SecurityBaseline::refusal(1, $ok(1)));
        $this->assertNull(SecurityBaseline::refusal(1, $ok(2)));
        $this->assertNotNull(SecurityBaseline::refusal(1, $ok(0)), 'a legacy package cannot replace a patched Core');
        $this->assertNotNull(SecurityBaseline::refusal(2, $ok(1)));
        $this->assertNotNull(SecurityBaseline::refusal(0, $ok(null)), 'an unbound baseline is refused everywhere');
        $this->assertNotNull(SecurityBaseline::refusal(null, $ok(5)), 'an unreadable installed baseline fails closed');
    }

    private function zip(?string $baseline): string
    {
        $path = $this->tmp.'/'.bin2hex(random_bytes(4)).'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('artisan', '<?php');
        if ($baseline !== null) {
            $zip->addFromString(SecurityBaseline::FILE, $baseline);
        }
        $zip->close();

        return $path;
    }

    private function removeTree(string $dir): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
