<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use App\Filament\Admin\Pages\ConfirmPasswordPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Models\Permission;
use TheNguyen\CMS\Security\Identity\IdentityLookup;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityPreflight;
use TheNguyen\CMS\Security\RecentAuthentication;
use TheNguyen\CMS\Services\PermissionManager;

/**
 * Evidence for the conditional acceptances (rows 1a, 3, 8,
 * 9, 20a). Each test states the condition it demonstrates. Sequential tests; they make no claim
 * about concurrent behaviour.
 */
final class D16ConditionEvidenceTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    private function confirm(string $password): void
    {
        Livewire::test(ConfirmPasswordPage::class)->fillForm(['password' => $password])->call('confirm');
    }

    /** Row 1a (A-rev2 a): per-user key, 5 failures per minute, a correct password is refused once limited. */
    public function test_confirm_page_rate_limit_contract(): void
    {
        $user = $this->userWithRole('super-admin');
        $user->forceFill(['password' => bcrypt('Right-passw0rd!')])->save();
        $other = $this->userWithRole('super-admin');
        $other->forceFill(['password' => bcrypt('Right-passw0rd!')])->save();

        $this->actingAs($user);
        for ($i = 0; $i < 5; $i++) {
            $this->confirm('wrong');
        }
        $this->confirm('Right-passw0rd!');
        $this->assertFalse(RecentAuthentication::isValidFor($user->fresh()), 'limited: the correct password is not accepted');
        $this->assertGreaterThanOrEqual(1, DB::table('cms_security_events')->where('action', 'identity.reauth')->where('outcome', 'denied')->count(), 'failures are audited (deduplicated per window)');

        $this->actingAs($other);
        $this->confirm('Right-passw0rd!');
        $this->assertTrue(RecentAuthentication::isValidFor($other->fresh()), 'the limit is per user, not global');
    }

    /** Row 1a: the limit expires after the window, a success clears it, and a held reservation refuses without checking. */
    public function test_confirm_page_rate_limit_expiry_success_and_reservation(): void
    {
        $user = $this->userWithRole('super-admin');
        $user->forceFill(['password' => bcrypt('Right-passw0rd!')])->save();
        $this->actingAs($user);

        for ($i = 0; $i < 4; $i++) {
            $this->confirm('wrong');
        }
        $this->confirm('Right-passw0rd!');
        $this->assertTrue(RecentAuthentication::isValidFor($user->fresh()), 'the fifth attempt is still allowed');
        $this->assertSame(0, \Illuminate\Support\Facades\RateLimiter::attempts('tncms-reauth:'.$user->id), 'a success clears the counter');

        for ($i = 0; $i < 5; $i++) {
            $this->confirm('wrong');
        }
        $this->travel(61)->seconds();
        RecentAuthentication::forget();
        $this->confirm('Right-passw0rd!');
        $this->assertTrue(RecentAuthentication::isValidFor($user->fresh()), 'the limit expires after 60 seconds');

        RecentAuthentication::forget();
        $this->travelBack(); // the lock wait measures elapsed time with now(), which travel() freezes
        $lock = \Illuminate\Support\Facades\Cache::lock('tncms-reauth:'.$user->id.':reserve', 30);
        $this->assertTrue($lock->get());
        $started = microtime(true);
        $this->confirm('Right-passw0rd!');
        $lock->release();
        $this->assertFalse(RecentAuthentication::isValidFor($user->fresh()), 'a reservation that cannot be taken fails closed');
        $this->assertLessThan(8, microtime(true) - $started, 'bounded wait');
    }

    /** Row 3 (F7): cutover detection is correct before and after, and `false` is not cached. */
    public function test_cutover_detection_follows_the_unique_index(): void
    {
        IdentityLookup::flushSchemaCache();
        $this->assertTrue(IdentityLookup::cutoverApplied(), 'migrated schema: applied');

        Schema::table('users', fn ($t) => $t->dropUnique(IdentityLookup::UNIQUE_INDEX));
        IdentityLookup::flushSchemaCache();
        $this->assertFalse(IdentityLookup::cutoverApplied(), 'index gone: not applied');

        Schema::table('users', fn ($t) => $t->unique('email_canonical', IdentityLookup::UNIQUE_INDEX));
        $this->assertTrue(IdentityLookup::cutoverApplied(), 'seen without a flush: false was not cached');
    }

    /** Row 8 (R1-L5): with the delegation column unreadable nothing outside set N is delegable and nothing is written. */
    public function test_unreadable_delegation_column_fails_closed(): void
    {
        $role = $this->customRole('p04-l5', ['media.view_own']);
        Schema::table('cms_permissions', fn ($t) => $t->dropColumn('delegation'));
        $this->app->forgetInstance('cms.permission');
        $pm = new PermissionManager;

        $this->assertSame(PermissionManager::UNKNOWN, $pm->delegationClassOf('media.view_own'));
        $this->assertTrue($pm->isNonDelegable('media.view_own'));
        $this->assertFalse(Schema::hasColumn('cms_permissions', 'delegation'), 'nothing recreated or written');
        $this->assertNotNull($role->fresh());
    }

    /** Row 9 (R1-L6): a row created without persistDelegation (e.g. Permission::create) is not delegable. */
    public function test_a_row_created_outside_the_registry_is_not_delegable(): void
    {
        Permission::query()->create(['slug' => 'p04.raw.permission', 'name' => 'Raw', 'group' => 'p04']);
        $pm = new PermissionManager;

        $this->assertNull(DB::table('cms_permissions')->where('slug', 'p04.raw.permission')->value('delegation'));
        $this->assertSame(PermissionManager::UNKNOWN, $pm->delegationClassOf('p04.raw.permission'));
        $this->assertTrue($pm->isNonDelegable('p04.raw.permission'));
    }

    /** Row 20e (A-R1-FR-L4): before the cutover a proof carries no revision; once the column exists such a proof no longer counts. */
    public function test_a_pre_cutover_proof_fails_closed_after_the_cutover(): void
    {
        $user = $this->userWithRole('super-admin');
        $this->actingAs($user);

        Schema::table('users', fn ($t) => $t->dropColumn('security_revision'));
        \TheNguyen\CMS\Security\SecurityRevision::flushSchemaCache();
        RecentAuthentication::confirm($user);
        $this->assertTrue(RecentAuthentication::isValidFor($user->fresh()), 'pre-cutover: no revision to compare');

        Schema::table('users', fn ($t) => $t->unsignedBigInteger('security_revision')->default(0));
        \TheNguyen\CMS\Security\SecurityRevision::flushSchemaCache();
        $this->assertFalse(RecentAuthentication::isValidFor($user->fresh()), 'post-cutover: a proof without a revision is refused');
    }

    /** Row 20a (A-R1-FR-L1): the approval fingerprint is bound to the installation id, an HMAC of the application key. */
    public function test_the_approval_fingerprint_is_bound_to_the_installation(): void
    {
        $this->userWithRole('super-admin');
        $first = (new PrivilegedIdentityPreflight)->run();

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $second = (new PrivilegedIdentityPreflight)->run();

        $this->assertNotSame($first['installation'], $second['installation']);
        $this->assertNotSame($first['fingerprint'], $second['fingerprint'], 'another installation key gives another fingerprint');
        $this->assertSame(substr(hash_hmac('sha256', 'tncms-installation-id', (string) config('app.key')), 0, 16), $second['installation']);
    }
}
