<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Http\Middleware\SensitiveResponseCacheHeaders;
use TheNguyen\CMS\Http\Middleware\TrustedScriptCacheHeaders;
use TheNguyen\CMS\Http\MiddlewareGroupRegistrar;

/**
 * Core-owned mandatory `web` middleware must survive a
 * plugin mutating the group through the supported Laravel API. `Kernel::appendMiddlewareToGroup()`
 * / `prependMiddlewareToGroup()` re-sync the Kernel's groups onto the Router, which used to drop
 * every entry Core had added on the Router only (GiftLoving + Page Builder evidence).
 */
final class MiddlewareGroupStabilityTest extends TestCase
{
    use RefreshDatabase;

    private const CORE_WEB = [SensitiveResponseCacheHeaders::class, TrustedScriptCacheHeaders::class];

    private const CDN_HEADERS = ['CDN-Cache-Control', 'Cloudflare-CDN-Cache-Control', 'Surrogate-Control'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        config(['cms.auth.registration_enabled' => true]);
        MiddlewareGroupStabilityPluginA::$runs = 0;
        MiddlewareGroupStabilityPluginB::$runs = 0;
    }

    private function kernel(): \Illuminate\Foundation\Http\Kernel
    {
        $kernel = $this->app->make(HttpKernel::class);
        $this->assertInstanceOf(\Illuminate\Foundation\Http\Kernel::class, $kernel);

        return $kernel;
    }

    /** @return list<string> */
    private function routerWeb(): array
    {
        return array_values($this->app['router']->getMiddlewareGroups()['web'] ?? []);
    }

    private function assertCoreWebIntact(string $label): void
    {
        $web = $this->routerWeb();
        foreach (self::CORE_WEB as $class) {
            $this->assertSame(1, count(array_keys($web, $class, true)), "$label: $class exactly once in router web group");
        }
        // Ordering contract: no-store wraps cookies/session (only the not-installed key bootstrap may
        // precede it); the trusted-script headers follow the framework entries.
        $this->assertLessThan(array_search(\Illuminate\Cookie\Middleware\EncryptCookies::class, $web, true), array_search(SensitiveResponseCacheHeaders::class, $web, true), "$label: no-store outside cookies/session");
        $this->assertGreaterThan(array_search(\Illuminate\Routing\Middleware\SubstituteBindings::class, $web, true), array_search(TrustedScriptCacheHeaders::class, $web, true), "$label: trusted-script after framework web entries");
        $this->assertSame(
            $this->kernel()->getMiddlewareGroups()['web'],
            $this->app['router']->getMiddlewareGroups()['web'],
            "$label: Kernel and Router agree on the web group",
        );
    }

    private function assertNoStore(TestResponse $response, string $label): void
    {
        $headers = $response->baseResponse->headers;
        $this->assertTrue($headers->hasCacheControlDirective('no-store'), "$label: Cache-Control no-store (got {$headers->get('Cache-Control')})");
        $this->assertTrue($headers->hasCacheControlDirective('private'), "$label: Cache-Control private");
        foreach (self::CDN_HEADERS as $name) {
            $this->assertSame('no-store', $headers->get($name), "$label: $name");
        }
    }

    // ---- group membership after supported plugin mutations (§6, §16) ---------------------------------

    public function test_core_web_middleware_survives_a_plugin_kernel_append(): void
    {
        $this->kernel()->appendMiddlewareToGroup('web', MiddlewareGroupStabilityPluginA::class);

        $this->assertCoreWebIntact('after Kernel append');
        $this->assertContains(MiddlewareGroupStabilityPluginA::class, $this->routerWeb());
    }

    public function test_core_web_middleware_survives_multiple_appends_and_a_prepend(): void
    {
        $kernel = $this->kernel();
        $kernel->appendMiddlewareToGroup('web', MiddlewareGroupStabilityPluginA::class);
        $kernel->appendMiddlewareToGroup('web', MiddlewareGroupStabilityPluginB::class);
        $this->assertCoreWebIntact('after two Kernel appends');

        $kernel->prependMiddlewareToGroup('web', MiddlewareGroupStabilityPluginB::class); // already present: Laravel keeps one
        $kernel->prependMiddlewareToGroup('web', MiddlewareGroupStabilityPluginC::class);
        $web = $this->routerWeb();
        $this->assertContains(MiddlewareGroupStabilityPluginA::class, $web);
        $this->assertSame(1, count(array_keys($web, MiddlewareGroupStabilityPluginB::class, true)));
        $this->assertSame(MiddlewareGroupStabilityPluginC::class, $web[0], 'a plugin prepend is honoured');
        foreach (self::CORE_WEB as $class) {
            $this->assertSame(1, count(array_keys($web, $class, true)), "after prepend: $class exactly once");
        }
        $this->assertLessThan(array_search(\Illuminate\Session\Middleware\StartSession::class, $web, true), array_search(SensitiveResponseCacheHeaders::class, $web, true));
    }

    // ---- boot-order robustness (§17) ------------------------------------------------------------------

    public function test_a_plugin_kernel_append_made_before_core_registration_is_kept(): void
    {
        $this->kernel()->appendMiddlewareToGroup('web', MiddlewareGroupStabilityPluginA::class);
        (new MiddlewareGroupRegistrar($this->app))->prepend('web', MiddlewareGroupStabilityPluginC::class);

        $web = $this->routerWeb();
        $this->assertContains(MiddlewareGroupStabilityPluginA::class, $web);
        $this->assertSame(MiddlewareGroupStabilityPluginC::class, $web[0]);
        $this->assertCoreWebIntact('Core registration after a plugin append');
    }

    public function test_a_router_only_entry_is_adopted_instead_of_dropped_by_core_registration(): void
    {
        $this->app['router']->pushMiddlewareToGroup('web', MiddlewareGroupStabilityPluginB::class);
        (new MiddlewareGroupRegistrar($this->app))->append('web', MiddlewareGroupStabilityPluginA::class);

        $web = $this->routerWeb();
        $this->assertContains(MiddlewareGroupStabilityPluginB::class, $web, 'router-only entry survives the Kernel sync');
        $this->assertSame(MiddlewareGroupStabilityPluginA::class, end($web));
        $this->assertCoreWebIntact('after adopting a router-only entry');

        // ...and it now also survives a later plugin Kernel mutation.
        $this->kernel()->appendMiddlewareToGroup('web', MiddlewareGroupStabilityPluginC::class);
        $this->assertContains(MiddlewareGroupStabilityPluginB::class, $this->routerWeb());
    }

    public function test_registration_before_the_kernel_is_resolved_keeps_kernel_defaults_and_router_entries(): void
    {
        $app = new \Illuminate\Foundation\Application(base_path());
        \Illuminate\Container\Container::setInstance($this->app); // the bare app must not replace the test app
        try {
            $app->singleton(HttpKernel::class, fn ($a) => new MiddlewareGroupStabilityKernel($a, $a['router']));
            $app['router']->pushMiddlewareToGroup('web', MiddlewareGroupStabilityPluginB::class);
            $this->assertFalse($app->resolved(HttpKernel::class));

            (new MiddlewareGroupRegistrar($app))->prepend('web', SensitiveResponseCacheHeaders::class);
            $web = array_values($app['router']->getMiddlewareGroups()['web']);
            $kernelWeb = $app->make(HttpKernel::class)->getMiddlewareGroups()['web'];
        } finally {
            \Illuminate\Container\Container::setInstance($this->app);
        }

        $this->assertSame(SensitiveResponseCacheHeaders::class, $web[0]);
        $this->assertContains(\Illuminate\Session\Middleware\StartSession::class, $web, 'Kernel default kept');
        $this->assertContains(MiddlewareGroupStabilityPluginB::class, $web, 'pre-Kernel router entry kept');
        $this->assertSame($kernelWeb, $web, 'Kernel and Router agree');
    }

    public function test_registration_is_idempotent(): void
    {
        $registrar = new MiddlewareGroupRegistrar($this->app);
        $registrar->prepend('web', SensitiveResponseCacheHeaders::class);
        $registrar->append('web', TrustedScriptCacheHeaders::class);

        $this->assertCoreWebIntact('after re-registration');
    }

    // ---- behaviour after a plugin append (§13, §14, §15, §10) ----------------------------------------

    public function test_frontend_auth_and_account_responses_stay_no_store_after_a_plugin_append(): void
    {
        $this->kernel()->appendMiddlewareToGroup('web', MiddlewareGroupStabilityPluginA::class);

        foreach (['/login', '/register', '/forgot-password'] as $uri) {
            MiddlewareGroupStabilityPluginA::$runs = 0;
            $this->assertNoStore($this->get($uri)->assertOk(), "GET $uri");
            $this->assertSame(1, MiddlewareGroupStabilityPluginA::$runs, "$uri: plugin middleware ran exactly once");
        }
        $this->assertNoStore($this->get('/account')->assertRedirect(), 'anonymous /account redirect');

        $this->actingAs(User::factory()->create());
        $this->assertNoStore($this->get('/account')->assertOk(), 'authenticated /account');
    }

    public function test_core_middleware_is_gathered_exactly_once_for_a_frontend_route(): void
    {
        $this->kernel()->appendMiddlewareToGroup('web', MiddlewareGroupStabilityPluginA::class);

        $route = $this->app['router']->getRoutes()->getByName('cms.auth.login');
        $this->assertNotNull($route);
        $gathered = $this->app['router']->gatherRouteMiddleware($route);
        foreach ([...self::CORE_WEB, MiddlewareGroupStabilityPluginA::class] as $class) {
            $this->assertSame(1, count(array_keys($gathered, $class, true)), "$class gathered exactly once");
        }
    }

    public function test_trusted_script_cache_headers_survive_a_plugin_append(): void
    {
        $this->kernel()->appendMiddlewareToGroup('web', MiddlewareGroupStabilityPluginA::class);
        // POST: the CMS frontend catch-all (registered earlier) owns every unmatched GET path.
        Route::middleware('web')->post('/__mw-stability/trusted', function () {
            app('cms.trusted_scripts')->markRendered('fixture');

            return response('<p>page with a trusted script</p>');
        });
        Route::middleware('web')->post('/__mw-stability/plain', fn () => response('<p>plain</p>'));

        $headers = $this->post('/__mw-stability/trusted')->assertOk()->baseResponse->headers;
        $this->assertTrue($headers->hasCacheControlDirective('no-store'), 'trusted-script page is no-store (got '.$headers->get('Cache-Control').')');

        $plain = $this->post('/__mw-stability/plain')->assertOk()->baseResponse->headers;
        $this->assertFalse($plain->hasCacheControlDirective('no-store'), 'anonymous plain page is not forced no-store');
        foreach (self::CDN_HEADERS as $name) {
            $this->assertFalse($plain->has($name), "anonymous plain page: no $name");
        }
    }

    public function test_anonymous_public_content_is_not_forced_no_store_after_a_plugin_append(): void
    {
        $this->kernel()->appendMiddlewareToGroup('web', MiddlewareGroupStabilityPluginA::class);

        $headers = $this->get('/')->baseResponse->headers;
        $this->assertFalse($headers->hasCacheControlDirective('no-store'), 'anonymous homepage (got '.$headers->get('Cache-Control').')');
        foreach (self::CDN_HEADERS as $name) {
            $this->assertFalse($headers->has($name), "anonymous homepage: no $name");
        }
    }
}

final class MiddlewareGroupStabilityPluginA
{
    public static int $runs = 0;

    public function handle(Request $request, Closure $next): Response
    {
        self::$runs++;

        return $next($request);
    }
}

final class MiddlewareGroupStabilityPluginB
{
    public static int $runs = 0;

    public function handle(Request $request, Closure $next): Response
    {
        self::$runs++;

        return $next($request);
    }
}

final class MiddlewareGroupStabilityPluginC
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }
}

final class MiddlewareGroupStabilityKernel extends \Illuminate\Foundation\Http\Kernel
{
    protected $middlewareGroups = [
        'web' => [\Illuminate\Cookie\Middleware\EncryptCookies::class, \Illuminate\Session\Middleware\StartSession::class],
    ];
}
