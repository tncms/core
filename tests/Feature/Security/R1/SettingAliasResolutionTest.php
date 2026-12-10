<?php

declare(strict_types=1);

namespace Tests\Feature\Security\R1;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use TheNguyen\CMS\Security\Settings\ProtectedSettingException;

/**
 * A legacy alias row (empty/NULL group whose key carries the
 * dotted name) must not shadow the canonical row. Resolution is deterministic: the canonical
 * row wins; an alias alone is still read (backward compatible) and the same rule applies to
 * the cached read and the committed read. No row is deleted.
 */
final class SettingAliasResolutionTest extends TestCase
{
    use RefreshDatabase;

    private function row(?string $group, string $key, array $value): void
    {
        DB::table('cms_settings')->insert(['group' => $group, 'key' => $key, 'value' => json_encode($value), 'type' => 'json', 'autoload' => true, 'is_public' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_canonical_row_wins_over_a_later_alias_row(): void
    {
        $this->row('extensions', 'active_plugins', ['pb']);
        $this->row('', 'extensions.active_plugins', ['evil']);
        $this->row(null, 'extensions.active_plugins', ['evil2']);
        settings()->clearCache();

        $this->assertSame(['pb'], settings()->get('extensions.active_plugins'));
        $this->assertSame(['pb'], settings()->readCommitted('extensions.active_plugins'));
        $this->assertSame(3, DB::table('cms_settings')->where('key', 'like', '%active_plugins')->count(), 'no row deleted');
    }

    public function test_the_canonical_row_wins_over_an_earlier_alias_row(): void
    {
        $this->row('', 'extensions.active_plugins', ['evil']);
        $this->row('extensions', 'active_plugins', ['pb']);
        settings()->clearCache();

        $this->assertSame(['pb'], settings()->get('extensions.active_plugins'));
    }

    public function test_an_alias_alone_is_read_consistently_by_both_paths(): void
    {
        $this->row('', 'extensions.active_plugins', ['legacy']);
        settings()->clearCache();

        $this->assertSame(['legacy'], settings()->get('extensions.active_plugins'));
        $this->assertSame(['legacy'], settings()->readCommitted('extensions.active_plugins'));
    }

    public function test_a_protected_key_cannot_be_written_through_an_alias_spelling(): void
    {
        $this->expectException(ProtectedSettingException::class);
        settings()->set('.extensions.active_plugins', ['evil']);
    }
}
