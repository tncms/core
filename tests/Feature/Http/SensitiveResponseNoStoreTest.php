<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContentFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;

/**
 * Admin, auth, account, Livewire
 * and session-changing responses carry the full origin no-store contract, while
 * anonymous public content keeps its existing (cacheable) headers.
 */
final class SensitiveResponseNoStoreTest extends TestCase
{
    use RefreshDatabase;

    private const CDN_HEADERS = ['CDN-Cache-Control', 'Cloudflare-CDN-Cache-Control', 'Surrogate-Control'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        config(['cms.auth.registration_enabled' => true]);
    }

    private function assertNoStore(TestResponse $response, string $label): void
    {
        $headers = $response->baseResponse->headers;
        $this->assertTrue($headers->hasCacheControlDirective('no-store'), "$label: Cache-Control no-store (got {$headers->get('Cache-Control')})");
        $this->assertTrue($headers->hasCacheControlDirective('private'), "$label: Cache-Control private");
        foreach (['public', 's-maxage'] as $shared) {
            $this->assertFalse($headers->hasCacheControlDirective($shared), "$label: no $shared");
        }
        foreach (self::CDN_HEADERS as $name) {
            $this->assertSame('no-store', $headers->get($name), "$label: $name");
        }
    }

    private function assertNotForcedNoStore(TestResponse $response, string $label): void
    {
        $headers = $response->baseResponse->headers;
        $this->assertFalse($headers->hasCacheControlDirective('no-store'), "$label: no global no-store (got {$headers->get('Cache-Control')})");
        foreach (self::CDN_HEADERS as $name) {
            $this->assertFalse($headers->has($name), "$label: no $name");
        }
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        // An e-mail-configured owner is no longer a Super Administrator;
        // the protected role is granted directly, as .41.1 tests do.
        \Tests\Support\SuperAdminFixture::grant($admin);

        return $admin;
    }

    private function publicPage(): void
    {
        app('cms.content')->create([
            'type' => 'page', 'status' => 'published', 'locale' => 'vi', 'published_at' => now()->subDay(),
            'title' => 'Public page', 'slug' => 'public-page', 'content' => '<p>Public</p>',
        ], ContentFixtures::context());
    }

    // ---- admin (§8) --------------------------------------------------------------------------------

    public function test_admin_login_dashboard_subpages_and_redirect_are_no_store(): void
    {
        $this->assertNoStore($this->get('/admin/login')->assertOk(), 'anonymous /admin/login');
        $this->assertNoStore($this->get('/admin')->assertRedirect(), 'anonymous /admin redirect');

        $this->actingAs($this->admin());
        $this->assertNoStore($this->get('/admin')->assertOk(), 'authenticated /admin');
        $this->assertNoStore($this->get('/admin/posts')->assertOk(), 'authenticated /admin/posts');
        $this->assertNoStore($this->get('/admin/settings')->assertOk(), 'authenticated /admin/settings');
    }

    public function test_admin_forbidden_response_is_no_store(): void
    {
        $this->seed(\TheNguyen\CMS\Database\Seeders\CmsRolePermissionSeeder::class); // RBAC initialised (no fail-open)
        $this->actingAs(User::factory()->create());

        $this->assertNoStore($this->get('/admin')->assertForbidden(), 'non-admin /admin 403');
    }

    // ---- frontend auth (§9, §19, §20, §21) -----------------------------------------------------------

    public function test_frontend_auth_pages_are_no_store(): void
    {
        foreach (['/login', '/login?redirect=%2Faccount', '/register', '/forgot-password', '/reset-password/some-token', '/en/login', '/en/register'] as $uri) {
            $this->assertNoStore($this->get($uri)->assertOk(), "GET $uri");
            $this->flushSession();
        }

        $this->assertNoStore($this->call('HEAD', '/login')->assertOk(), 'HEAD /login');
    }

    public function test_login_post_outcomes_are_no_store(): void
    {
        $user = User::factory()->create(['password' => bcrypt('password')]);

        $this->assertNoStore($this->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertRedirect(), 'failed login redirect');
        $this->assertNoStore($this->postJson('/login', ['email' => '', 'password' => ''])->assertStatus(422), 'login 422');
        $this->assertNoStore($this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect(), 'successful login redirect');
    }

    public function test_csrf_failure_on_a_sensitive_route_is_no_store(): void
    {
        $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        $this->assertNoStore($this->post('/login', ['email' => 'a@example.com', 'password' => 'x'])->assertStatus(419), 'login 419');
    }

    // ---- account + verification (§9) ---------------------------------------------------------------

    public function test_account_pages_and_guest_redirects_are_no_store(): void
    {
        $this->assertNoStore($this->get('/account')->assertRedirect(), 'anonymous /account redirect');
        $this->assertNoStore($this->get('/en/account')->assertRedirect(), 'anonymous /en/account redirect');

        $this->actingAs(User::factory()->create());
        foreach (['/account', '/account/profile', '/account/security', '/en/account'] as $uri) {
            $this->assertNoStore($this->get($uri)->assertOk(), "authenticated $uri");
        }
    }

    public function test_email_verification_surfaces_are_no_store(): void
    {
        $user = User::factory()->unverified()->create();
        $this->actingAs($user);
        $this->assertNoStore($this->get('/email/verify'), 'GET /email/verify');

        $signed = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]);
        $this->assertNoStore($this->get($signed), 'signed verification link');
    }

    // ---- Livewire (§10) ----------------------------------------------------------------------------

    public function test_livewire_endpoints_are_no_store(): void
    {
        $update = app('livewire')->getUpdateUri();
        $response = $this->withHeaders(['X-Livewire' => '1'])->postJson($update, ['components' => []]);

        $this->assertNoStore($response, "POST $update ({$response->getStatusCode()})");
    }

    // ---- authenticated public content (§16) ----------------------------------------------------------

    public function test_authenticated_view_of_public_content_is_no_store(): void
    {
        $this->publicPage();
        $this->actingAs(User::factory()->create());

        $this->assertNoStore($this->get('/')->assertOk(), 'authenticated homepage');
        $this->assertNoStore($this->get('/public-page')->assertOk(), 'authenticated public page');
    }

    public function test_a_real_login_session_makes_public_content_no_store(): void
    {
        $this->publicPage();
        $user = User::factory()->create(['password' => bcrypt('password')]);
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();
        $this->app['auth']->forgetGuards(); // next request resolves identity from the session only

        $this->assertNoStore($this->get('/public-page')->assertOk(), 'public page with a login session');
    }

    // ---- shared-cache model (§24) -----------------------------------------------------------------

    /**
     * TEST MODEL of a shared cache (not Cloudflare certification): a cache honours its own
     * targeted field first (RFC 9213: Cloudflare-CDN-Cache-Control, then CDN-Cache-Control;
     * Surrogate-Control for surrogates), else Cache-Control (RFC 9111: no-store/private forbid
     * storing). Returns whether each cache type may store the response.
     *
     * @return array<string, bool>
     */
    private function sharedCacheMayStore(TestResponse $response): array
    {
        $h = $response->baseResponse->headers;
        $cc = fn (string $value): bool => ! preg_match('/(^|,)\s*(no-store|private)\s*(,|$)/i', $value);
        $origin = $cc((string) $h->get('Cache-Control', ''));
        $field = fn (string ...$names): bool => ($v = collect($names)->map(fn ($n) => $h->get($n))->first(fn ($v) => $v !== null)) === null ? $origin : $cc($v);

        return [
            'cloudflare' => $field('Cloudflare-CDN-Cache-Control', 'CDN-Cache-Control'),
            'generic-cdn' => $field('CDN-Cache-Control'),
            'surrogate' => $field('Surrogate-Control'),
            'rfc9111-proxy' => $origin,
        ];
    }

    public function test_no_modelled_shared_cache_may_store_a_sensitive_response(): void
    {
        $this->actingAs($this->admin());

        foreach (['/admin', '/account'] as $uri) {
            $this->assertSame(['cloudflare' => false, 'generic-cdn' => false, 'surrogate' => false, 'rfc9111-proxy' => false],
                $this->sharedCacheMayStore($this->get($uri)), $uri);
        }
    }

    // ---- public non-regression (§15) ---------------------------------------------------------------

    public function test_anonymous_public_content_is_not_forced_no_store(): void
    {
        $this->publicPage();

        $home = $this->get('/')->assertOk();
        $this->assertNotForcedNoStore($home, 'anonymous homepage');
        $this->assertSame('no-cache, private', $home->headers->get('Cache-Control'), 'homepage headers unchanged');

        $this->flushSession();
        $page = $this->get('/public-page')->assertOk();
        $this->assertNotForcedNoStore($page, 'anonymous public page');
        $this->assertSame('no-cache, private', $page->headers->get('Cache-Control'), 'page headers unchanged');

        $this->assertNotForcedNoStore($this->get('/up')->assertOk(), '/up health');
    }
}
