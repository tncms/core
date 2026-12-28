<?php

declare(strict_types=1);

namespace Tests\Feature\Security\G3;

use App\Filament\Admin\Pages\InstalledPluginsPage;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Feature\Extensions\Concerns\PluginDependencyFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsRolePermissionSeeder;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Services\PluginLifecycleManager;

/**
 * P09 G3 WP-A4, TD-CORE-034: an unexpected failure during a plugin lifecycle operation must not show its raw
 * exception text (SQL statements, file paths, internal detail) to the operator. The class name is shown and the
 * detail goes to the application log.
 */
final class AdminFailureDisclosureTest extends TestCase
{
    use PluginDependencyFixtures;
    use RefreshDatabase;

    private const SECRET = "SQLSTATE[42S02]: select * from secret_internal_table where token = 'tok-123' (C:\\private\\site\\plugins\\x)";

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPluginRoot();
        $this->seed(CmsRolePermissionSeeder::class);
        $user = User::factory()->create();
        Role::query()->where('slug', 'super-admin')->firstOrFail()->users()->syncWithoutDetaching([$user->id]);
        $this->actingAs($user);
        \TheNguyen\CMS\Security\RecentAuthentication::confirm($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        $this->tearDownPluginRoot();
        parent::tearDown();
    }

    /** @return list<string> notification bodies and titles flashed by the last Livewire call */
    private function notificationText(): array
    {
        // The same source Filament's assertNotified() reads.
        $component = new \Filament\Notifications\Livewire\Notifications;
        $component->mount();

        return collect($component->notifications)
            ->flatMap(static fn ($n): array => [(string) $n->getTitle(), (string) $n->getBody()])->all();
    }

    public function test_an_unexpected_activation_failure_does_not_show_its_raw_message_to_the_operator(): void
    {
        $this->writePlugin('leaky');
        $lifecycle = \Mockery::mock(PluginLifecycleManager::class);
        $lifecycle->shouldReceive('activate')->andThrow(new \RuntimeException(self::SECRET));
        $this->app->instance('cms.plugin_lifecycle', $lifecycle);

        Livewire::test(InstalledPluginsPage::class)->call('activate', 'leaky');

        $text = implode("\n", $this->notificationText());
        $this->assertStringContainsString('RuntimeException', $text, 'the failure class is named');
        foreach (['secret_internal_table', 'tok-123', 'SQLSTATE', 'C:\\private'] as $leak) {
            $this->assertStringNotContainsString($leak, $text);
        }
    }

    public function test_a_failed_directory_deletion_does_not_return_its_raw_message(): void
    {
        $dir = $this->writePlugin('stuck');
        $real = new Filesystem;
        File::partialMock()->shouldReceive('deleteDirectory')->andReturnUsing(static function (string $path, bool $preserve = false) use ($dir, $real): bool {
            if (realpath($path) === realpath($dir)) {
                throw new \RuntimeException(self::SECRET);
            }

            return $real->deleteDirectory($path, $preserve);
        });

        $result = app('cms.extension_installer')->deletePluginDirectory('stuck', \Tests\Support\TrustedLifecycle::actor());

        $this->assertFalse($result->success);
        $this->assertStringContainsString('RuntimeException', $result->message);
        foreach (['secret_internal_table', 'tok-123', 'SQLSTATE', 'C:\\private'] as $leak) {
            $this->assertStringNotContainsString($leak, $result->message.' '.implode(' ', $result->errors));
        }
    }
}
