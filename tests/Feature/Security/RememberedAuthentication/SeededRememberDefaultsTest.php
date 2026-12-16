<?php

declare(strict_types=1);

namespace Tests\Feature\Security\RememberedAuthentication;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProtectedSettingsFixture;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsSettingsSeeder;

/**
 * G-AS-1 (.43 integration): the Admin Session seeder change b4989367. The frontend remember default is
 * seeded as the value already in effect, and a re-seed never overwrites a stored value or the policy log.
 */
final class SeededRememberDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private function stored(string $key): ?string
    {
        $value = DB::table('cms_settings')->where('group', 'auth')->where('key', $key)->value('value');

        return $value === null ? null : (string) $value;
    }

    public function test_a_non_numeric_configured_default_seeds_the_built_in_duration(): void
    {
        foreach (['abc', null, true, ''] as $configured) {
            DB::table('cms_settings')->where('group', 'auth')->where('key', 'frontend_remember_lifetime_minutes')->delete();
            config(['cms.auth.frontend_remember_lifetime_minutes' => $configured]);
            $this->seed(CmsSettingsSeeder::class);
            $this->assertSame('10080', $this->stored('frontend_remember_lifetime_minutes'), 'configured '.var_export($configured, true));
        }
    }

    public function test_a_numeric_configured_default_is_seeded_as_configured(): void
    {
        config(['cms.auth.frontend_remember_lifetime_minutes' => '1440']);
        $this->seed(CmsSettingsSeeder::class);
        $this->assertSame('1440', $this->stored('frontend_remember_lifetime_minutes'));
    }

    public function test_a_re_seed_keeps_a_stored_duration_and_the_policy_log(): void
    {
        $this->seed(CmsSettingsSeeder::class);
        ProtectedSettingsFixture::set('auth.frontend_remember_lifetime_minutes', 60, 'integer');
        ProtectedSettingsFixture::set('auth.frontend_remember_policy_log', [[1700000000, 60]], 'json');
        $log = $this->stored('frontend_remember_policy_log');

        config(['cms.auth.frontend_remember_lifetime_minutes' => 43200]);
        $this->seed(CmsSettingsSeeder::class);

        $this->assertSame('60', $this->stored('frontend_remember_lifetime_minutes'), 'an operator value is never overwritten');
        $this->assertSame($log, $this->stored('frontend_remember_policy_log'), 'the policy log is never reset');
        $this->assertSame(1, DB::table('cms_settings')->where('group', 'auth')->where('key', 'frontend_remember_lifetime_minutes')->count());
    }
}
