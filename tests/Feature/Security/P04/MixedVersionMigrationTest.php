<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use TheNguyen\CMS\Security\Rbac\CorePermissionClassification;
use TheNguyen\CMS\Services\PermissionManager;

/**
 * Mixed-version upgrade. The .41 web updater runs the security migrations
 * inside its own request, where the .41 PermissionManager is already loaded; a migration that reads
 * a constant or method added after .41 fails (real updater run: "Undefined constant
 * PermissionManager::CORE_NON_DELEGABLE", site restored to .41). The two-process proof is the
 * real updater run above; here: the static guard and the
 * equivalence of the query-builder classification.
 */
final class MixedVersionMigrationTest extends TestCase
{
    use RefreshDatabase;

    /** Classes absent from .41 (49d3d10f), so a .41 updater process cannot have loaded an older copy. */
    private const NEW_IN_SECURITY_RELEASE = [
        'TheNguyen\CMS\Security\Identity\IdentityCutoverGate',
        'TheNguyen\CMS\Security\Identity\IdentityLookup',
        'TheNguyen\CMS\Security\SystemContext',
        'TheNguyen\CMS\Security\Rbac\CorePermissionClassification',
        // New in 1.0.0-beta.7.1.44 (absent from .43 9e2f5f02 = public 40d1b688): the .43 updater cannot hold
        // an older copy, so its promoted file is loaded (P09-NEW-001).
        'TheNguyen\CMS\FaultIsolation\ActivationRecordBackfill',
        'TheNguyen\CMS\FaultIsolation\ActivationRecord',
    ];

    public function test_security_migrations_do_not_read_members_of_classes_a_pre_patch_updater_has_loaded(): void
    {
        $files = glob(base_path('packages/thenguyen/cms-core/database/migrations/2026_12_*.php')) ?: [];
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $code = '';
            foreach (token_get_all((string) file_get_contents($file)) as $t) {
                $code .= is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t;
            }
            $name = basename($file);
            $this->assertStringNotContainsString('PermissionManager', $code, "{$name} must not use the loaded PermissionManager class");
            preg_match_all("/app\('cms\.permission'\)->(\w+)/", $code, $m);
            $this->assertSame([], array_values(array_diff($m[1], ['flushResolutionCache'])), "{$name}: only methods present in .41 may be called on the service directly");
            // P09-NEW-001: the extension and theme managers are loaded in the previous updater's process as their
            // previous copies; a migration never calls them directly (use a class new in this release instead).
            $this->assertDoesNotMatchRegularExpression("/app\\(\\s*'cms\\.(extension|theme)'\\s*\\)\\s*->/", $code, "{$name} calls a manager the previous updater has loaded");
            // Any other Core class a migration names must be new in the security release: a .41 process
            // may already hold the .41 copy of an older class (e.g. the role seeder) without the member.
            preg_match_all('/\\\\?TheNguyen\\\\CMS(?:\\\\\w+)+/', $code, $c);
            $older = array_diff(array_unique(array_map(fn (string $n): string => ltrim($n, '\\'), $c[0])), self::NEW_IN_SECURITY_RELEASE);
            $this->assertSame([], array_values($older), "{$name} names a Core class that a pre-patch updater may have loaded");
            if (str_contains($code, '->classifyPersisted()')) {
                $this->assertStringContainsString("method_exists(\$permissions, 'classifyPersisted')", $code, "{$name} guards classifyPersisted");
            }
        }
    }

    public function test_the_aliases_are_the_classification_lists(): void
    {
        $this->assertSame(CorePermissionClassification::NON_DELEGABLE, PermissionManager::CORE_NON_DELEGABLE);
        $this->assertSame(CorePermissionClassification::DELEGABLE, PermissionManager::CORE_DELEGABLE);
        $this->assertSame(CorePermissionClassification::REGISTRATION_SAFE, PermissionManager::CORE_REGISTRATION_SAFE);
        $this->assertSame(CorePermissionClassification::DEFAULT_ROLE_PERMISSIONS, \TheNguyen\CMS\Database\Seeders\CmsRolePermissionSeeder::DEFAULT_ROLE_PERMISSIONS);
    }

    public function test_the_upgrade_engine_guard_finds_the_lifecycle_gate_on_this_release(): void
    {
        // UpgradeManager skips the check only on a pre-gate (.41) site; a rename here would skip it everywhere.
        $this->assertTrue(method_exists(\TheNguyen\CMS\Services\ExtensionInstallTransaction::class, 'lifecycleIsQuiet'));
    }

    public function test_query_builder_classification_matches_the_service_for_core_rows_and_keeps_the_ratchet(): void
    {
        $this->seed(\TheNguyen\CMS\Database\Seeders\CmsRolePermissionSeeder::class);
        $core = array_merge(CorePermissionClassification::NON_DELEGABLE, CorePermissionClassification::DELEGABLE);
        $expected = DB::table('cms_permissions')->whereIn('slug', $core)->orderBy('slug')->get(['slug', 'delegation', 'registration'])->map(fn ($r) => (array) $r)->all();
        $this->assertNotEmpty($expected);

        DB::table('cms_permissions')->update(['delegation' => null, 'registration' => null]);
        DB::table('cms_permissions')->insert(['slug' => 'p04r1.ext', 'name' => 'ext', 'group' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cms_permissions')->where('slug', 'posts.view')->update(['delegation' => 'non_delegable']); // tightened earlier

        $this->assertSame(count($expected), CorePermissionClassification::persistCoreRows());

        $actual = DB::table('cms_permissions')->whereIn('slug', $core)->orderBy('slug')->get(['slug', 'delegation', 'registration'])->map(fn ($r) => (array) $r)->all();
        foreach ($expected as $i => $row) {
            if ($row['slug'] === 'posts.view') {
                $this->assertSame('non_delegable', $actual[$i]['delegation'], 'a stored non_delegable is never relaxed');
                $this->assertSame($row['registration'], $actual[$i]['registration']);

                continue;
            }
            $this->assertSame($row, $actual[$i]);
        }
        $ext = DB::table('cms_permissions')->where('slug', 'p04r1.ext')->first();
        $this->assertNull($ext->delegation, 'an extension row stays unknown');
        $this->assertNull($ext->registration);
    }
}
