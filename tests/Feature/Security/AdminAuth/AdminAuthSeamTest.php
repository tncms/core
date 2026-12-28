<?php

declare(strict_types=1);

namespace Tests\Feature\Security\AdminAuth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\SuperAdminFixture;
use Tests\Support\TrustedLifecycle;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Database\Seeders\CmsRolePermissionSeeder;
use TheNguyen\CMS\FaultIsolation\ExtensionTaint;
use TheNguyen\CMS\Http\Middleware\RequireAdminAuthentication;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\AdminAuth\AdminAuthGate;
use TheNguyen\CMS\Security\SecurityRevision;

/**
 * Gate 004 (P07-NEW-004 / NAT-05): a real TOTP plugin (tests/Fixtures/Plugins/twofa-fixture) installed, activated
 * through the Core lifecycle and booted like a later request, contributing a mandatory second factor through the
 * supported admin-authentication seam. Every case goes through real HTTP routes and middleware.
 */
final class AdminAuthSeamTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXP';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        $this->seed(CmsRolePermissionSeeder::class);
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-adminauth-'.getmypid().'-'.bin2hex(random_bytes(3));
        File::ensureDirectoryExists($this->root);
        config(['cms.paths.plugins' => $this->root]);
        app('cms.extension')->flushRegistry();
        ExtensionTaint::resetForTesting();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        ExtensionTaint::resetForTesting();
        parent::tearDown();
    }

    // ----- fixtures -------------------------------------------------------------------------------------------------

    /** Copy the fixture plugin (optionally as another slug), activate it through the lifecycle and boot it. */
    private function installPlugin(string $slug = 'twofa-fixture', array $manifest = []): string
    {
        $dir = $this->root.DIRECTORY_SEPARATOR.$slug;
        File::copyDirectory(base_path('tests/Fixtures/Plugins/twofa-fixture'), $dir);

        if ($slug !== 'twofa-fixture') {
            $studly = str_replace(' ', '', ucwords(str_replace('-', ' ', $slug)));
            foreach (File::allFiles($dir) as $file) {
                File::put($file->getPathname(), str_replace(['TwofaFixture', 'twofa-fixture'], [$studly, $slug], File::get($file->getPathname())));
                if (str_contains($file->getFilename(), 'TwofaFixture')) {
                    File::move($file->getPathname(), $file->getPath().DIRECTORY_SEPARATOR.str_replace('TwofaFixture', $studly, $file->getFilename()));
                }
            }
        }

        if ($manifest !== []) {
            $this->editManifest($slug, $manifest);
        }

        $result = app('cms.plugin_lifecycle')->activate($slug, actor: TrustedLifecycle::actor());
        $this->assertTrue($result->success, 'fixture plugin activates: '.$result->message.' '.$result->error);
        $this->nextRequest();

        return $dir;
    }

    private function editManifest(string $slug, array $changes): void
    {
        $path = $this->root.DIRECTORY_SEPARATOR.$slug.DIRECTORY_SEPARATOR.'plugin.json';
        $data = array_replace(json_decode(File::get($path), true), $changes);
        File::put($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        app('cms.extension')->flushRegistry();
    }

    /** What a later request does: boot active plugins (their routes), fresh plugin state. */
    private function nextRequest(): void
    {
        app('cms.extension')->flushRegistry();
        app('cms.extension')->bootActivePlugins();
        $this->promoteRoutes(static fn (\Illuminate\Routing\Route $route): bool => str_starts_with($route->uri(), 'twofa-'));
    }

    /**
     * In a real request plugin and upgrade routes are registered before the frontend catch-all `/{slug}`; routes
     * added after boot in a test must be moved ahead of it the same way.
     */
    private function promoteRoutes(\Closure $match): void
    {
        $router = app('router');
        $first = new \Illuminate\Routing\RouteCollection;
        $rest = [];
        foreach ($router->getRoutes() as $route) {
            $match($route) ? $first->add($route) : $rest[] = $route;
        }
        foreach ($rest as $route) {
            $first->add($route);
        }
        $router->setRoutes($first);
        $first->refreshNameLookups();
    }

    /** /upgrade is reachable only on an installed site. */
    private function markInstalled(): void
    {
        $installer = \Mockery::mock(app('cms.installer'))->makePartial();
        $installer->shouldReceive('isInstalled')->andReturn(true);
        $this->app->instance('cms.installer', $installer);

        if (! Route::has('cms.upgrade.index')) {
            Route::group([], base_path('packages/thenguyen/cms-core/routes/upgrade.php'));
        }
        $this->promoteRoutes(static fn (\Illuminate\Routing\Route $route): bool => str_starts_with($route->uri(), 'upgrade') || str_starts_with($route->uri(), 'twofa-'));
    }

    private function admin(bool $secret = true): User
    {
        $user = User::factory()->create(['password' => bcrypt('correct horse battery')]);
        Role::query()->where('slug', 'admin')->firstOrFail()->users()->syncWithoutDetaching([$user->id]);
        app('cms.permission')->flushResolutionCache();

        if ($secret) {
            settings()->set('twofa-fixture.secret.'.$user->id, self::SECRET, 'string');
        }

        return $user;
    }

    /** Authenticate exactly as a password login does (session login + Login event). */
    private function passwordLogin(User $user): void
    {
        $this->actingAs($user);
        Event::dispatch(new \Illuminate\Auth\Events\Login('web', $user, false));
    }

    private function code(int $stepOffset = 0): string
    {
        return \Plugins\TwofaFixture\Totp::code(self::SECRET, intdiv(time(), 30) + $stepOffset);
    }

    private function submit(string $code, string $prefix = 'twofa-fixture'): TestResponse
    {
        return $this->post('/'.$prefix.'/challenge', ['_token' => csrf_token(), 'code' => $code]);
    }

    private function assertChallenged(TestResponse $r, string $prefix = 'twofa-fixture'): void
    {
        $this->assertSame([302, url('/'.$prefix.'/challenge')], [$r->getStatusCode(), $r->headers->get('Location')], substr((string) $r->getContent(), 0, 300));
    }

    private function assertUnavailable(TestResponse $r): void
    {
        $r->assertStatus(503);
        $body = (string) $r->getContent();
        foreach (['hunter2', '/srv/secret', 'RuntimeException', 'twofa', 'cURL', 'Stack trace'] as $leak) {
            $this->assertStringNotContainsString($leak, $body, 'the 503 exposes nothing about the provider');
        }
    }

    // ----- 1-3: unauthenticated, password only, valid 2FA ----------------------------------------------------------

    public function test_01_unauthenticated_admin_access_still_goes_to_the_login(): void
    {
        $this->installPlugin();

        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/xml-sitemap')->assertRedirect('/admin/login');
        $r = $this->get('/twofa-fixture/challenge');
        $this->assertSame([302, url('/admin/login')], [$r->getStatusCode(), $r->headers->get('Location')]);
        $this->assertContains($this->post('/twofa-fixture/challenge', ['code' => '000000'])->getStatusCode(), [302, 419]);
    }

    public function test_02_password_only_login_with_mandatory_2fa_is_sent_to_the_challenge_everywhere(): void
    {
        $this->installPlugin();
        $this->markInstalled();
        $this->passwordLogin($this->admin());

        $this->assertChallenged($this->get('/admin'));
        $this->assertChallenged($this->get('/admin/xml-sitemap'));
        $this->get('/upgrade')->assertForbidden(); // not a Super Admin: Core authorization refuses first
        $this->get('/twofa-fixture/challenge')->assertOk()->assertSee('Authentication code');
    }

    public function test_02b_mandatory_mode_blocks_an_admin_without_an_enrolled_factor(): void
    {
        $this->installPlugin();
        settings()->set('twofa-fixture.mandatory', true, 'boolean');
        $this->passwordLogin($this->admin(secret: false));

        $this->assertChallenged($this->get('/admin'));
        $this->submit('123456')->assertStatus(422);
        $this->assertChallenged($this->get('/admin'));
    }

    public function test_03_a_valid_code_completes_the_step_returns_to_the_intended_page_and_rotates_the_session(): void
    {
        $this->installPlugin();
        $this->passwordLogin($this->admin());

        $this->assertChallenged($this->get('/admin/xml-sitemap'));
        $before = session()->getId();
        $this->submit($this->code())->assertRedirect('/admin/xml-sitemap');

        $this->assertNotSame($before, session()->getId(), 'session id regenerated on completion (fixation)');
        $this->get('/admin')->assertOk();
        $this->get('/admin/xml-sitemap')->assertOk();
    }

    // ----- 4-6: invalid/expired, replay, concurrency --------------------------------------------------------------

    public function test_04_invalid_and_expired_codes_are_refused(): void
    {
        $this->installPlugin();
        $this->passwordLogin($this->admin());

        $this->submit('000000')->assertStatus(422);
        $this->submit('abc')->assertStatus(422);
        $this->submit($this->code(-3))->assertStatus(422);
        $this->submit($this->code(+3))->assertStatus(422);
        $this->assertChallenged($this->get('/admin'));
    }

    public function test_05_a_code_already_used_is_refused_in_a_new_login(): void
    {
        $this->installPlugin();
        $user = $this->admin();
        $code = $this->code();

        $this->passwordLogin($user);
        $this->submit($code)->assertRedirect();
        $this->get('/admin')->assertOk();

        $this->post('/admin/logout', ['_token' => csrf_token()]);
        $this->flushSession();
        $this->passwordLogin($user);

        $this->submit($code)->assertStatus(422)->assertSee('replayed');
        $this->assertChallenged($this->get('/admin'));
    }

    public function test_06_two_sessions_racing_the_same_code_complete_only_once(): void
    {
        $this->installPlugin();
        $user = $this->admin();
        $code = $this->code();

        $this->passwordLogin($user);
        $this->assertChallenged($this->get('/admin'));
        $first = $this->submit($code);

        $this->flushSession();
        $this->passwordLogin($user);
        $second = $this->submit($code);

        $this->assertSame([302, 422], [$first->getStatusCode(), $second->getStatusCode()], 'exactly one wins (atomic Cache::add)');
        $this->assertChallenged($this->get('/admin'));
    }

    // ----- 7-10: session renewal, revocation, login resets --------------------------------------------------------

    public function test_07_completion_survives_session_renewal_but_never_a_new_login(): void
    {
        $this->installPlugin();
        $user = $this->admin();
        $this->passwordLogin($user);
        $this->submit($this->code())->assertRedirect();

        session()->migrate(true);
        $this->get('/admin')->assertOk();

        // Remember-me, recovery-ended and password logins all raise Login: the step starts again.
        Event::dispatch(new \Illuminate\Auth\Events\Login('web', $user, true));
        $this->assertChallenged($this->get('/admin'));
    }

    public function test_08_revoked_sessions_end_before_the_step_and_a_new_login_is_challenged(): void
    {
        $this->installPlugin();
        $user = $this->admin();
        $this->passwordLogin($user);
        SecurityRevision::stamp(session()->driver(), $user);
        $this->submit($this->code())->assertRedirect();
        $this->get('/admin')->assertOk();

        SecurityRevision::bump($user->id);
        app('cms.permission')->flushResolutionCache();
        $this->get('/admin')->assertRedirect();
        $this->assertGuest();

        $this->passwordLogin($user->fresh());
        $this->assertChallenged($this->get('/admin'));
    }

    public function test_09_10_recovery_never_runs_the_provider_and_the_next_normal_login_is_challenged(): void
    {
        $this->installPlugin();
        $user = $this->admin();
        SuperAdminFixture::grant($user);

        // Recovery: the recovery allowlist has no admin, upgrade, Livewire or plugin route, and a recovery process
        // computes no eligible plugin, so provider code never runs there (NAT-05 / S-6).
        foreach (['GET', 'POST'] as $method) {
            foreach (['/admin', '/admin/login', '/upgrade', '/livewire/update', '/twofa-fixture/challenge'] as $path) {
                $this->assertNull(\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryRoutes::match($method, $path), "$method $path is not a recovery route");
            }
        }

        // Recovery ended (trigger removed): a normal login must hit the plugin challenge.
        $this->passwordLogin($user);
        $this->assertChallenged($this->get('/admin'));
        $this->submit($this->code())->assertRedirect();
        $this->get('/admin')->assertOk();
    }

    // ----- 11-15: provider faults fail closed ---------------------------------------------------------------------

    /** @return iterable<string, array{0: string}> */
    public static function faults(): iterable
    {
        yield 'crash' => ['throw'];
        yield 'timeout' => ['timeout'];
        yield 'malformed key' => ['badkey'];
        yield 'challenge under /admin' => ['badpath'];
        yield 'wrong return type' => ['type'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('faults')]
    public function test_11_12_15_a_failing_or_malformed_provider_fails_closed(string $fault): void
    {
        $this->installPlugin();
        $this->markInstalled();
        $user = SuperAdminFixture::grant($this->admin());
        app('cms.permission')->flushResolutionCache();
        $this->passwordLogin($user);
        $this->submit($this->code())->assertRedirect();
        $this->get('/admin')->assertOk();
        $this->get('/upgrade')->assertOk();

        settings()->set('twofa-fixture.fault', $fault, 'string');
        ExtensionTaint::resetForTesting();

        $this->assertUnavailable($this->get('/admin'));
        $this->assertUnavailable($this->get('/admin/xml-sitemap'));
        $this->assertUnavailable($this->get('/upgrade'));
    }

    public function test_15b_a_malformed_manifest_declaration_fails_closed(): void
    {
        $this->installPlugin(manifest: ['admin_auth' => ['providers' => 'Plugins\\TwofaFixture\\TotpProvider']]);
        $this->passwordLogin($this->admin());

        $this->assertUnavailable($this->get('/admin'));
    }

    public function test_13_lifecycle_deactivation_removes_the_step_at_once_and_ends_enrollment(): void
    {
        $this->installPlugin();
        $this->passwordLogin($this->admin());
        $this->assertChallenged($this->get('/admin'));
        $this->assertSame(['twofa-fixture'], settings()->readCommitted(AdminAuthGate::ENROLLED_KEY));

        app('cms.plugin_lifecycle')->deactivate('twofa-fixture', actor: TrustedLifecycle::actor());
        $this->nextRequest();

        $this->get('/admin')->assertOk();
        $this->assertSame([], settings()->readCommitted(AdminAuthGate::ENROLLED_KEY));
    }

    public function test_14_a_missing_provider_class_plugin_folder_or_tampered_manifest_fails_closed(): void
    {
        $dir = $this->installPlugin();
        $this->passwordLogin($this->admin());
        $this->assertChallenged($this->get('/admin'));

        // The provider class file is gone (plugin still active and recorded).
        File::move($dir.'/src/TotpProvider.php', $dir.'/TotpProvider.bak');
        app('cms.extension')->flushRegistry();
        $this->assertUnavailable($this->get('/admin'));
        File::move($dir.'/TotpProvider.bak', $dir.'/src/TotpProvider.php');

        // The manifest drops the declaration without a lifecycle: the record no longer matches.
        $this->editManifest('twofa-fixture', ['admin_auth' => null]);
        $this->assertUnavailable($this->get('/admin'));

        // The whole plugin folder is gone while it is still configured active.
        File::moveDirectory($dir, $dir.'-away');
        app('cms.extension')->flushRegistry();
        $this->assertUnavailable($this->get('/admin'));
    }

    // ----- 16-17: multiple providers, Super Admin, no privilege change --------------------------------------------

    public function test_16_multiple_providers_run_in_priority_order_and_all_must_complete(): void
    {
        $this->installPlugin();
        $this->installPlugin('twofa-second');
        settings()->set('twofa-second.priority', 5, 'integer');
        settings()->set('twofa-second.secret.'.($user = $this->admin())->id, self::SECRET, 'string');
        $this->passwordLogin($user);

        $this->assertChallenged($this->get('/admin'), 'twofa-second');
        $this->submit($this->code(), 'twofa-second')->assertRedirect();
        $this->assertChallenged($this->get('/admin'), 'twofa-fixture');
        $this->submit($this->code(), 'twofa-fixture')->assertRedirect();
        $this->get('/admin')->assertOk();
    }

    public function test_16b_two_providers_with_one_identifier_conflict_and_fail_closed(): void
    {
        $dir = $this->installPlugin();
        File::put($dir.'/src/TotpProviderTwin.php', str_replace('class TotpProvider ', 'class TotpProviderTwin ', File::get($dir.'/src/TotpProvider.php')));
        $this->editManifest('twofa-fixture', ['admin_auth' => ['providers' => ['Plugins\\TwofaFixture\\TotpProvider', 'Plugins\\TwofaFixture\\TotpProviderTwin']]]);
        app('cms.plugin_lifecycle')->deactivate('twofa-fixture', actor: TrustedLifecycle::actor());
        app('cms.plugin_lifecycle')->activate('twofa-fixture', actor: TrustedLifecycle::actor());
        $this->nextRequest();
        $this->passwordLogin($this->admin());

        $this->assertUnavailable($this->get('/admin'));
    }

    public function test_17_super_admin_is_challenged_and_completion_changes_no_privilege(): void
    {
        $this->installPlugin();
        $this->markInstalled();
        $super = SuperAdminFixture::grant($this->admin());
        $plain = $this->admin();
        app('cms.permission')->flushResolutionCache();
        $roles = fn (User $u): array => $u->fresh()->roles()->pluck('slug')->sort()->values()->all();
        [$superRoles, $plainRoles] = [$roles($super), $roles($plain)];

        $this->passwordLogin($super);
        $this->assertChallenged($this->get('/admin'));
        $this->assertChallenged($this->get('/upgrade'));
        $this->submit($this->code())->assertRedirect();
        $this->get('/upgrade')->assertOk();

        $this->post('/admin/logout', ['_token' => csrf_token()]);
        $this->flushSession();
        $this->passwordLogin($plain);
        $this->submit($this->code(+1))->assertRedirect();
        $this->get('/upgrade')->assertForbidden();

        app('cms.permission')->flushResolutionCache();
        $this->assertSame($superRoles, $roles($super));
        $this->assertSame($plainRoles, $roles($plain));
        $this->assertFalse(app('cms.permission')->isSuperAdmin($plain->fresh()));
    }

    // ----- 18-19: every admin entry point, methods, parameters, Livewire ------------------------------------------

    public function test_18_every_admin_route_runs_the_gate(): void
    {
        $exempt = ['filament.admin.auth.login', 'filament.admin.auth.logout', 'filament.admin.auth.password-reset.request', 'filament.admin.auth.password-reset.reset'];
        $checked = [];

        if (! Route::has('cms.upgrade.index')) {
            Route::group([], base_path('packages/thenguyen/cms-core/routes/upgrade.php'));
        }
        if (! Route::has('tncms.recovery_kit.show')) {
            app()->getProvider(\TheNguyen\CMS\Providers\CmsServiceProvider::class)->registerRecoveryKitRoutes();
        }
        Route::getRoutes()->refreshNameLookups();

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();
            $uri = '/'.ltrim($route->uri(), '/');
            $admin = str_starts_with($name, 'filament.') || str_starts_with($uri, '/admin') || str_starts_with($uri, '/upgrade');

            if (! $admin || in_array($name, $exempt, true)) {
                continue;
            }

            $this->assertContains(RequireAdminAuthentication::class, Route::gatherRouteMiddleware($route), "$name ($uri) runs the admin authentication gate");
            $checked[] = $name;
        }

        $this->assertGreaterThan(20, count($checked));
        foreach (['filament.admin.pages.dashboard', 'cms.upgrade.index', 'cms.upgrade.start', 'cms.upgrade.recover', 'filament.exports.download', 'filament.imports.failed-rows.download', 'tncms.recovery_kit.show', 'tncms.recovery_kit.issue', 'tncms.recovery_kit.revoke'] as $required) {
            $this->assertContains($required, $checked, "$required is covered by the sweep");
        }
        $this->assertContains(RequireAdminAuthentication::class, Livewire::getPersistentMiddleware(), 'replayed on /livewire/update');
    }

    public function test_19_other_methods_parameterised_routes_and_livewire_updates_are_refused(): void
    {
        $this->installPlugin();
        $user = $this->admin();

        // A Livewire snapshot captured while fully authenticated...
        $this->passwordLogin($user);
        $this->submit($this->code())->assertRedirect();
        preg_match('/wire:snapshot="([^"]+)"/', (string) $this->get('/admin/xml-sitemap')->assertOk()->getContent(), $m);
        $snapshot = html_entity_decode($m[1], ENT_QUOTES);

        // ...replayed by a password-only session of the same user.
        $this->post('/admin/logout', ['_token' => csrf_token()]);
        $this->flushSession();
        $this->passwordLogin($user);
        $this->get('/admin');

        $update = $this->withHeaders(['X-Livewire' => 'true', 'Accept' => 'application/json'])->postJson(Livewire::getUpdateUri(), [
            '_token' => csrf_token(),
            'components' => [['snapshot' => $snapshot, 'updates' => new \stdClass, 'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]]]],
        ]);
        $this->assertSame(403, $update->getStatusCode(), 'a Livewire update without the step is refused');
        $this->flushHeaders();

        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $status = $this->{$method}('/admin/xml-sitemap', ['_token' => csrf_token()])->getStatusCode();
            $this->assertContains($status, [403, 405], strtoupper($method).' never reaches the page');
        }
        $this->assertChallenged($this->get('/admin/xml-sitemap?tab=x&page=2'));
        $this->assertSame(403, $this->get('/admin/xml-sitemap', ['X-Livewire' => 'true'])->getStatusCode());
        $this->assertNotSame(200, $this->get('/admin/users/1/edit')->getStatusCode());
        $this->assertChallenged($this->get('/admin/users/1/edit'));
    }

    // ----- 20: plugin upgrade and rollback ------------------------------------------------------------------------

    public function test_20_plugin_upgrade_and_rollback_keep_the_step_fail_closed_until_reactivated(): void
    {
        $dir = $this->installPlugin();
        $original = File::get($dir.'/plugin.json');
        $user = $this->admin();
        $this->passwordLogin($user);
        $this->assertChallenged($this->get('/admin'));

        // Files upgraded without the lifecycle: activation required -> fail closed, never open.
        $this->editManifest('twofa-fixture', ['version' => '1.1.0']);
        $this->assertUnavailable($this->get('/admin'));

        // The lifecycle activates the upgraded version: the step is back.
        app('cms.plugin_lifecycle')->activate('twofa-fixture', actor: TrustedLifecycle::actor());
        $this->nextRequest();
        $this->assertChallenged($this->get('/admin'));

        // Rolled back to the old files: the record matches 1.1.0, so fail closed again until reactivated.
        File::put($dir.'/plugin.json', $original);
        app('cms.extension')->flushRegistry();
        $this->assertUnavailable($this->get('/admin'));
        app('cms.plugin_lifecycle')->activate('twofa-fixture', actor: TrustedLifecycle::actor());
        $this->nextRequest();
        $this->assertChallenged($this->get('/admin'));
        $this->submit($this->code())->assertRedirect();
        $this->get('/admin')->assertOk();
    }

    public function test_core_limits_factor_guessing_per_user_across_sessions(): void
    {
        $this->installPlugin();
        $user = $this->admin();
        $this->passwordLogin($user);

        foreach (range(1, 5) as $i) {
            $this->submit('000000')->assertStatus(422);
        }
        $this->flushSession();
        $this->passwordLogin($user);

        $this->submit($this->code())->assertStatus(429)->assertHeader('Retry-After');
        $this->assertChallenged($this->get('/admin'));
    }

    public function test_in_production_the_challenge_limit_answers_429_not_a_themed_500(): void
    {
        config(['app.debug' => false]);
        $this->installPlugin();
        $this->passwordLogin($this->admin());

        foreach (range(1, 5) as $i) {
            $this->submit('000000')->assertStatus(422);
        }
        $this->submit('000000')->assertStatus(429)->assertHeader('Retry-After')->assertSee('Too many attempts');
    }

    public function test_background_requests_are_refused_and_never_become_the_return_target(): void
    {
        $this->installPlugin();
        $this->passwordLogin($this->admin());

        $this->assertChallenged($this->get('/admin/xml-sitemap'));
        $this->getJson('/admin')->assertForbidden();
        $this->get('/admin', ['X-Requested-With' => 'XMLHttpRequest'])->assertForbidden();
        $this->submit($this->code())->assertRedirect('/admin/xml-sitemap');
    }

    public function test_without_any_provider_the_admin_stack_behaves_as_before(): void
    {
        $this->actingAs($this->admin(secret: false));

        $this->get('/admin')->assertOk();
        $this->get('/admin/xml-sitemap')->assertOk();
        $this->assertSame([], app(AdminAuthGate::class)->resolve());
    }
}
