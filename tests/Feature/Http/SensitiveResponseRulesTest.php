<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\TestCase;
use TheNguyen\CMS\Http\Middleware\SensitiveResponseCacheHeaders;

/**
 * The detection rules and the header merge of
 * {@see SensitiveResponseCacheHeaders}, exercised on the middleware directly (ad-hoc
 * routes would be shadowed by the frontend catch-all).
 */
final class SensitiveResponseRulesTest extends TestCase
{
    use RefreshDatabase;

    private function middleware(): SensitiveResponseCacheHeaders
    {
        return app(SensitiveResponseCacheHeaders::class);
    }

    /** A request on a route with the given middleware, optionally with a live session. */
    private function request(array $routeMiddleware = ['web'], ?string $incomingSessionId = null, bool $withSession = true, string $uri = '/some/public/path'): Request
    {
        $request = Request::create($uri, 'GET');
        $route = (new Route(['GET'], ltrim($uri, '/'), ['uses' => fn () => 'x']))->middleware($routeMiddleware);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);

        if ($withSession) {
            $session = $this->app['session']->driver();
            $session->start();
            $request->setLaravelSession($session);

            if ($incomingSessionId !== null) {
                $request->cookies->set($session->getName(), $incomingSessionId);
            }
        }

        return $request;
    }

    private function handled(Request $request, ?SymfonyResponse $response = null): SymfonyResponse
    {
        return $this->middleware()->handle($request, fn () => $response ?? new Response('ok'));
    }

    private function isNoStore(SymfonyResponse $response): bool
    {
        return $response->headers->hasCacheControlDirective('no-store')
            && $response->headers->get('CDN-Cache-Control') === 'no-store';
    }

    // ---- Set-Cookie / session rule (§11) ----------------------------------------------------------

    public function test_a_rotated_session_on_a_public_route_is_no_store(): void
    {
        $request = $this->request(incomingSessionId: str_repeat('a', 40));

        $this->assertTrue($this->isNoStore($this->handled($request)), 'incoming session id differs from the outgoing one');
    }

    public function test_an_unchanged_or_new_guest_session_is_not_sensitive(): void
    {
        $request = $this->request();
        $request->cookies->set($request->session()->getName(), $request->session()->getId());
        $this->assertFalse($this->isNoStore($this->handled($request)), 'same session id re-sent');

        $this->assertFalse($this->isNoStore($this->handled($this->request())), 'first visit: new guest session only');
        $this->assertFalse($this->isNoStore($this->handled($this->request(withSession: false))), 'no session at all');
    }

    // ---- plugin independence (§23) ----------------------------------------------------------------

    public function test_any_route_behind_core_or_framework_auth_middleware_is_sensitive(): void
    {
        foreach ([['web', 'cms.auth'], ['web', 'cms.guest'], ['web', 'cms.verified'], ['web', 'auth'], ['web', 'signed']] as $mw) {
            $request = $this->request($mw, uri: '/plugin-area/thing');
            $this->assertTrue($this->isNoStore($this->handled($request)), implode(',', $mw));
        }

        $this->assertFalse($this->isNoStore($this->handled($this->request(['web', 'cms.locale']))), 'public locale-only route');
    }

    // ---- Cache-Control merge (§4, §13) ------------------------------------------------------------

    public function test_existing_directives_are_strengthened_not_replaced(): void
    {
        $sensitive = fn () => $this->request(['web', 'cms.auth']);

        $r = $this->handled($sensitive(), new Response('x', 200, ['Cache-Control' => 'max-age=0, must-revalidate, no-cache, no-store, private']));
        $this->assertSame('max-age=0, must-revalidate, no-cache, no-store, private', $r->headers->get('Cache-Control'), 'stronger value kept');

        $r = $this->handled($sensitive());
        $this->assertSame('no-cache, no-store, private', $r->headers->get('Cache-Control'), 'framework default strengthened');

        $r = $this->handled($sensitive(), new Response('x', 200, ['Cache-Control' => 'public, max-age=3600, s-maxage=600, immutable', 'Expires' => 'Wed, 21 Oct 2099 07:28:00 GMT']));
        $this->assertSame('no-store, private', $r->headers->get('Cache-Control'), 'shared-cache permissions removed');
        $this->assertFalse($r->headers->has('Expires'));

        $r = $this->handled($sensitive(), new \Illuminate\Http\RedirectResponse('/login'));
        $this->assertTrue($this->isNoStore($r), 'redirect');
    }

    // ---- header injection (§29) -------------------------------------------------------------------

    public function test_request_input_never_reaches_the_security_headers(): void
    {
        $request = $this->request(['web', 'cms.auth'], uri: '/x?Cache-Control=public&CDN-Cache-Control=max-age%3D99');
        $request->headers->set('CDN-Cache-Control', 'public, max-age=99');
        $request->headers->set('Surrogate-Control', 'max-age=99');

        $r = $this->handled($request);
        foreach (SensitiveResponseCacheHeaders::CDN_HEADERS as $name) {
            $this->assertSame('no-store', $r->headers->get($name), $name);
        }
        $this->assertSame('no-cache, no-store, private', $r->headers->get('Cache-Control'));
    }

    // ---- performance (§30) ------------------------------------------------------------------------

    public function test_the_decision_runs_no_query(): void
    {
        $requests = [$this->request(['web', 'cms.auth']), $this->request(), $this->request(incomingSessionId: str_repeat('b', 40))];
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        foreach ($requests as $request) {
            $this->handled($request);
        }

        $this->assertSame(0, $queries);
    }
}
