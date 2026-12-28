<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Media\Concerns\InteractsWithFrontendMedia;
use Tests\TestCase;

/**
 * Security: /cms-health is a minimal, throttled liveness probe; the diagnostic
 * payload requires the existing system.health permission.
 */
final class CmsHealthExposureTest extends TestCase
{
    use InteractsWithFrontendMedia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFrontendMedia(); // seeds Core roles/permissions
    }

    protected function tearDown(): void
    {
        $this->tearDownFrontendMedia();
        parent::tearDown();
    }

    public function test_public_health_exposes_only_status_and_frontend_readiness(): void
    {
        $response = $this->getJson('/cms-health')->assertOk();

        $this->assertSame(['status', 'frontend_ready'], array_keys($response->json()));
        $this->assertSame('ok', $response->json('status'));
        $this->assertIsBool($response->json('frontend_ready'));
        $body = $response->getContent();
        foreach (['cms_version', 'laravel', 'php', 'active_plugins', 'super_admins_count', 'site_name', 'installer_locked', PHP_VERSION] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    public function test_public_health_is_throttled(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/cms-health')->assertOk();
        }
        $this->getJson('/cms-health')->assertStatus(429);
    }

    public function test_details_require_system_health_permission(): void
    {
        $this->get('/cms-health/details')->assertRedirect(); // guest → login

        $author = $this->userWithRole('author');
        $this->actingAs($author)->get('/cms-health/details')->assertForbidden();
    }

    public function test_details_available_to_system_health_holders(): void
    {
        $admin = $this->userWithRole('admin');
        $this->assertTrue(cms_can('system.health', $admin));

        $json = $this->actingAs($admin)->getJson('/cms-health/details')->assertOk()->json();

        $this->assertSame('ok', $json['status']);
        $this->assertArrayHasKey('cms_version', $json);
        $this->assertArrayHasKey('frontend_ready', $json);
    }
}
