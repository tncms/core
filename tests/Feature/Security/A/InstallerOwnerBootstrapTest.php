<?php

declare(strict_types=1);

namespace Tests\Feature\Security\A;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\SystemContextUnavailableException;

/**
 * The installer bootstraps the first owner through the
 * protected-role authority, only while the site is provably not installed.
 */
final class InstallerOwnerBootstrapTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    public function test_fresh_installation_creates_the_owner_as_super_admin_with_audit(): void
    {
        $owner = app('cms.installer')->createSuperAdmin(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'long-password-1']);

        $this->assertTrue($this->isSuper(User::query()->findOrFail($owner->getKey())));
        $row = DB::table('cms_security_events')->where('action', 'identity.super_admin.grant')->first();
        $this->assertNotNull($row);
        $this->assertSame('system', $row->actor_kind);
        $this->assertSame('installer_bootstrap', $row->reason_code);
    }

    public function test_installer_context_is_unavailable_once_an_account_exists(): void
    {
        User::factory()->create();

        $this->expectException(SystemContextUnavailableException::class);
        app('cms.installer')->createSuperAdmin(['name' => 'Second', 'email' => 'second@example.test', 'password' => 'long-password-1']);
    }

    public function test_installer_refuses_a_non_ascii_owner_address(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app('cms.installer')->createSuperAdmin(['name' => 'Owner', 'email' => 'öwner@example.test', 'password' => 'long-password-1']);
    }
}
