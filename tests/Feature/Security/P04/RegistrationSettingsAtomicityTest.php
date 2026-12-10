<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use App\Filament\Admin\Pages\RegistrationSettingsPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Models\Role;

/**
 * Saving Registration Settings writes the
 * registration role and the registration toggle as one atomic change. A failure at the second
 * stage (the toggle write or its audit row) leaves neither saved, publishes no cached value and
 * keeps the authorization, validation and audit contract.
 */
final class RegistrationSettingsAtomicityTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private int $roleId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        config(['cms.auth.registration_enabled' => true]);
        $role = $this->customRole('p04-reader', ['media.view_own']);
        $role->forceFill([Role::REGISTRATION_ELIGIBLE => true])->save();
        $this->roleId = (int) $role->getKey();
    }

    private function stored(string $key): ?string
    {
        return DB::table('cms_settings')->where('group', 'auth')->where('key', $key)->value('value');
    }

    /** Fail the first write whose SQL and bindings match, once armed. */
    private function failWhen(\Closure $match, bool &$armed): void
    {
        DB::connection()->beforeExecuting(static function (string $query, array $bindings) use ($match, &$armed): void {
            if ($armed && $match(strtolower(ltrim($query)), $bindings)) {
                $armed = false;
                throw new \RuntimeException('simulated failure between the registration stages');
            }
        });
    }

    private function saveAs(bool $enabled): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);

        Livewire::test(RegistrationSettingsPage::class)
            ->fillForm(['registration_enabled' => $enabled, 'default_role_id' => $this->roleId])
            ->call('save');
    }

    public static function secondStageFailures(): array
    {
        return [
            'role audit row (first stage)' => ['role-audit'],
            'toggle setting write' => ['setting'],
            'toggle audit row' => ['audit'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('secondStageFailures')]
    public function test_a_failure_at_the_toggle_stage_saves_neither_value(string $stage): void
    {
        $roleBefore = $this->stored('default_role_id');
        $toggleBefore = $this->stored('registration_enabled');
        $armed = true;
        $this->failWhen(static fn (string $sql, array $b): bool => match ($stage) {
            'setting' => str_contains($sql, 'cms_settings') && (str_starts_with($sql, 'insert') || str_starts_with($sql, 'update')) && in_array('registration_enabled', $b, true),
            'role-audit' => str_starts_with($sql, 'insert') && str_contains($sql, 'cms_security_events') && in_array('settings.registration_role.update', $b, true),
            default => str_starts_with($sql, 'insert') && str_contains($sql, 'cms_security_events') && in_array('settings.privileged.update', $b, true),
        }, $armed);

        try {
            $this->saveAs(false);
        } catch (\Throwable) {
            // The page may surface the failure; the stored state is what is asserted.
        }

        $this->assertFalse($armed, 'the failure was injected');
        $this->assertSame($roleBefore, $this->stored('default_role_id'), 'role not saved without the toggle');
        $this->assertSame($toggleBefore, $this->stored('registration_enabled'));
        $this->assertSame(0, $this->events('settings.registration_role.update'), 'no audit for a change that did not commit');
        settings()->clearCache();
        $this->assertNotSame($this->roleId, (int) settings('auth.default_role_id'), 'no value published');
    }

    public function test_a_successful_save_writes_both_values_with_their_audit_rows(): void
    {
        $this->saveAs(false);

        $this->assertSame((string) $this->roleId, $this->stored('default_role_id'));
        $this->assertSame('0', (string) (int) filter_var($this->stored('registration_enabled'), FILTER_VALIDATE_BOOLEAN));
        $this->assertSame(1, $this->events('settings.registration_role.update'));
        $this->assertSame(1, $this->events('settings.privileged.update'));
    }

    public function test_an_unauthorized_save_writes_nothing(): void
    {
        $admin = $this->userWithRole('admin');
        $this->reauth($admin);

        try {
            app(\TheNguyen\CMS\Security\Registration\RegistrationRoleService::class)->configureRegistration($admin, $this->roleId, false);
            $this->fail('refused');
        } catch (\TheNguyen\CMS\Security\SecurityInvariantViolation $e) {
            $this->assertSame('not_super_admin', $e->reasonCode());
        }

        $this->assertNull($this->stored('default_role_id'));
        $this->assertSame(1, DB::table('cms_security_events')->where('outcome', 'denied')->count(), 'the denial survives the rollback');
    }
}
