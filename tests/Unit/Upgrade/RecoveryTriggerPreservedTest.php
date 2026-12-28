<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use PHPUnit\Framework\TestCase;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext;
use TheNguyen\CMS\Upgrade\CoreOwnership;

/**
 * RB-1 / CORRECTED §7.6: no Core upgrade writer may create, overwrite, restore or remove the
 * recovery trigger file, whatever ownership model a package carries. Every apply, promote,
 * obsolete-removal and backup-restore step gates on CoreOwnership::isCoreOwned()/isPreserved().
 */
final class RecoveryTriggerPreservedTest extends TestCase
{
    /** A package model that (by mistake or malice) claims the trigger path as Core-owned. */
    private const HOSTILE = [
        'replace_files' => ['.tncms-recovery', 'artisan'],
        'replace_dirs' => ['', '.'],
        'preserve_prefixes' => ['.env', 'storage/'],
        'preserve_siblings' => [],
    ];

    public function test_the_trigger_path_is_always_preserved_and_never_core_owned(): void
    {
        foreach (['.tncms-recovery', './.tncms-recovery', '/.tncms-recovery', '.tncms-recovery/'] as $rel) {
            $this->assertTrue(CoreOwnership::isPreserved(rtrim($rel, '/'), self::HOSTILE), $rel);
            $this->assertFalse(CoreOwnership::isCoreOwned(rtrim($rel, '/'), self::HOSTILE), $rel);
        }
        $this->assertTrue(CoreOwnership::isCoreOwned('artisan', self::HOSTILE), 'control: other listed files stay owned');
        $this->assertSame(RecoveryContext::TRIGGER_FILE, CoreOwnership::ALWAYS_PRESERVED[0]);
    }

    public function test_an_upgrade_never_enumerates_overwrites_or_removes_the_trigger(): void
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p01c-rb1-'.bin2hex(random_bytes(4));
        mkdir($root);
        file_put_contents($root.'/.tncms-recovery', 'incident');
        file_put_contents($root.'/artisan', '<?php');

        try {
            $owned = CoreOwnership::ownedFiles($root, self::HOSTILE);
            $this->assertArrayNotHasKey('.tncms-recovery', $owned, 'a staged package cannot ship (overwrite) the trigger');
            $this->assertArrayHasKey('artisan', $owned);

            $obsolete = CoreOwnership::deriveObsolete(['.tncms-recovery' => str_repeat('a', 64), 'artisan' => 'x'], ['artisan' => 'x'], self::HOSTILE);
            $this->assertNotContains('.tncms-recovery', $obsolete, 'stale-file removal never deletes the trigger');
        } finally {
            @unlink($root.'/.tncms-recovery');
            @unlink($root.'/artisan');
            @rmdir($root);
        }
    }
}
