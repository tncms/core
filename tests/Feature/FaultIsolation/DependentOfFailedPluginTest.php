<?php

declare(strict_types=1);

namespace Tests\Feature\FaultIsolation;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\FaultIsolation\Concerns\FaultIsolationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed;
use TheNguyen\CMS\FaultIsolation\ExtensionTaint;

/**
 * WP-A1 (P09 G3), TD-CORE-013: a dependency whose register() fails must not leave its dependents registering or
 * serving routes. Since Fault Isolation §3.2 the failure taints and propagates, so no later plugin in the boot plan
 * runs any code and no plugin route is registered.
 */
final class DependentOfFailedPluginTest extends TestCase
{
    use FaultIsolationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPluginRoot();
    }

    protected function tearDown(): void
    {
        $this->tearDownPluginRoot();
        parent::tearDown();
    }

    public function test_a_dependent_of_a_plugin_whose_register_fails_runs_no_code_and_serves_no_route(): void
    {
        $base = $this->uniqueSlug('base');
        $addon = $this->uniqueSlug('addon');
        $this->codePlugin($base, ['register_throws' => true, 'routes' => true]);
        $this->codePlugin($addon, ['requires' => ['plugins' => [$base => '*']], 'routes' => true]);
        \Tests\Support\ProtectedSettingsFixture::set('extensions.active_plugins', [$addon, $base], 'array', ['autoload' => true]);

        $extensions = $this->freshExtensions();
        $order = array_map(static fn ($p): string => $p->slug, $extensions->bootPlan()->plugins);
        $this->assertSame([$base, $addon], $order, 'the dependency is planned first');

        try {
            $extensions->bootActivePlugins();
            $this->fail('the dependency failure must propagate');
        } catch (ExtensionBootstrapFailed $e) {
            $this->assertSame('plugin:'.$base, $e->source);
            $this->assertSame('register', $e->stage);
        }

        $this->assertTrue(ExtensionTaint::isTainted());
        $this->assertSame([], $this->ran($addon), 'the dependent never registered or booted');
        $uris = array_map(static fn ($r): string => $r->uri(), app('router')->getRoutes()->getRoutes());
        $this->assertNotContains($addon, $uris, 'the dependent serves no route');
        $this->assertNotContains($base, $uris, 'the failed dependency serves no route');
    }
}
