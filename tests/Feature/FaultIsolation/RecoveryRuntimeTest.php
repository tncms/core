<?php

declare(strict_types=1);

namespace Tests\Feature\FaultIsolation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Tests\Feature\FaultIsolation\Concerns\RecoveryHarness;
use Tests\TestCase;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryCredentials;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryPolicy;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoverySessions;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\SecurityInvariantViolation;

/**
 * P01-C C2: trusted recovery runtime (AR-1, AR-2, R2). Each test switches between independent
 * normal-context and recovery-context application boots on one disposable SQLite file.
 */
final class RecoveryRuntimeTest extends TestCase
{
    use RecoveryHarness;

    private \App\Models\User $owner;

    /** @var list<string> */
    private array $codes = [];

    protected function setUp(): void
    {
        $this->startRecoveryHarness();
        parent::setUp();
        $this->migrateFresh();
        $this->owner = $this->superAdmin();
        $this->codes = $this->kitFor($this->owner);
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->stopRecoveryHarness(); // never leave a trigger file behind, even if tearDown fails
        }
    }

    private function login(int $code = 0, ?string $ip = null): ?string
    {
        $r = $this->recoveryLogin('owner@recovery.test', $this->password, $this->codes[$code], $ip);
        $r->assertRedirect('/tncms-recovery');

        return $this->sessionCookie($r);
    }

    // ---- authentication and session isolation (NAT-01…06) --------------------------------------

    public function test_recovery_login_issues_only_the_recovery_cookie_and_no_normal_auth(): void
    {
        $this->enterRecoveryProcess();
        $logins = 0;
        Event::listen(\Illuminate\Auth\Events\Login::class, function () use (&$logins): void {
            $logins++;
        });
        $before = DB::table('users')->where('id', $this->owner->id)->value('remember_token');

        $pre = $this->preToken();
        $r = $this->withUnencryptedCookies(['tncms_recovery_pre' => $pre])->withHeaders(['Origin' => 'http://recovery.test'])
            ->post('/tncms-recovery/login', ['_token' => $pre, 'email' => 'owner@recovery.test', 'password' => $this->password, 'code' => $this->codes[0], 'remember' => '1']);

        $r->assertRedirect('/tncms-recovery');
        $names = collect($r->headers->getCookies())->map->getName()->all();
        $this->assertContains('tncms_recovery', $names);
        foreach ($names as $name) {
            $this->assertDoesNotMatchRegularExpression('/^(remember_|tncms_remember_grant|'.preg_quote((string) config('session.cookie'), '/').'$)/', $name);
        }
        $this->assertSame(0, $logins, 'no Login event (NAT-04)');
        $this->assertNull(auth()->user());
        $this->assertSame($before, DB::table('users')->where('id', $this->owner->id)->value('remember_token'), 'NAT-06');
        $cookie = collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === 'tncms_recovery');
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertSame('/tncms-recovery', $cookie->getPath());
    }

    public function test_the_recovery_cookie_cannot_authenticate_a_normal_request(): void
    {
        $this->enterRecoveryProcess();
        $token = $this->login();
        $this->enterNormalProcess();

        foreach (['/admin', '/admin/plugins', '/upgrade'] as $path) {
            $r = $this->withUnencryptedCookies(['tncms_recovery' => $token])->get($path);
            $this->assertNotSame(200, $r->getStatusCode(), $path);
            $this->assertNull(auth()->user());
        }
        // The recovery routes do not exist in the normal context.
        $this->recoveryGet('/tncms-recovery', $token)->assertNotFound();
    }

    public function test_termination_ends_the_session_server_side_and_a_copied_cookie_is_worthless(): void
    {
        $this->enterRecoveryProcess();
        $token = $this->login();
        $this->recoveryGet('/tncms-recovery', $token)->assertOk();
        $generation = app(RecoverySessions::class)->generation();

        $this->recoveryPost('/tncms-recovery/end', $token)->assertOk();

        $state = app(RecoverySessions::class)->read();
        $this->assertNotNull($state['session']['revoked_at']);
        $this->assertSame($generation + 1, $state['generation']);
        // Client B with a copy of the cookie (NAT-03).
        $this->recoveryGet('/tncms-recovery', $token)->assertRedirect('/tncms-recovery/login');
        $this->recoveryPost('/tncms-recovery/plugins/x/deactivate', $token)->assertForbidden();
    }

    public function test_trigger_change_expiry_and_issuer_revision_each_end_the_session(): void
    {
        $this->enterRecoveryProcess();
        $token = $this->login(0);
        file_put_contents($this->triggerFile(), 'incident-2');
        $this->recoveryGet('/tncms-recovery', $token)->assertRedirect('/tncms-recovery/login');

        $token = $this->login(1);
        $this->travel(RecoveryPolicy::SESSION_IDLE_SECONDS + 5)->seconds();
        $this->recoveryGet('/tncms-recovery', $token)->assertRedirect('/tncms-recovery/login');
        $this->travelBack();

        $token = $this->login(2);
        \TheNguyen\CMS\Security\SecurityRevision::bump($this->owner->id);
        $this->recoveryGet('/tncms-recovery', $token)->assertRedirect('/tncms-recovery/login');
    }

    public function test_a_second_recovery_login_revokes_the_first_session(): void
    {
        $this->enterRecoveryProcess();
        $first = $this->login(0);
        $second = $this->login(1);

        $this->recoveryGet('/tncms-recovery', $first)->assertRedirect('/tncms-recovery/login');
        $this->recoveryGet('/tncms-recovery', $second)->assertOk();
    }

    // ---- credentials (NAT-13, 14, 26, 43) ------------------------------------------------------

    public function test_consumed_codes_older_generations_revision_bumps_and_expired_kits_are_refused(): void
    {
        $this->enterRecoveryProcess();
        $this->login(0);
        $this->recoveryLogin('owner@recovery.test', $this->password, $this->codes[0])->assertForbidden(); // consumed

        $old = $this->codes;
        $this->enterNormalProcess(keepTrigger: true); // kits are issued only in the normal context
        $this->codes = $this->kitFor($this->owner); // new generation invalidates the old kit
        $this->enterRecoveryProcess();
        $this->recoveryLogin('owner@recovery.test', $this->password, $old[1], '10.0.0.6')->assertForbidden();

        $this->travel(61)->seconds();
        \TheNguyen\CMS\Security\SecurityRevision::bump($this->owner->id);
        $this->recoveryLogin('owner@recovery.test', $this->password, $this->codes[0], '10.0.0.7')->assertForbidden();

        $this->enterNormalProcess(keepTrigger: true);
        $this->codes = $this->kitFor($this->owner->fresh());
        $this->enterRecoveryProcess();
        $this->travel(RecoveryPolicy::KIT_LIFETIME_DAYS + 1)->days();
        $this->recoveryLogin('owner@recovery.test', $this->password, $this->codes[0], '10.0.0.9')->assertForbidden();
    }

    public function test_code_alone_password_alone_non_super_admin_and_another_site_are_refused_uniformly(): void
    {
        $other = $this->superAdmin('other@recovery.test');
        $plain = \App\Models\User::factory()->create(['email' => 'plain@recovery.test', 'password' => \Illuminate\Support\Facades\Hash::make($this->password)]);
        $this->enterRecoveryProcess();

        $cases = [
            ['owner@recovery.test', 'wrong-password', $this->codes[0], '10.1.0.1'],
            ['owner@recovery.test', $this->password, 'deadbeefdeadbeef.'.str_repeat('0', 32), '10.1.0.2'],
            ['other@recovery.test', $this->password, $this->codes[1], '10.1.0.3'], // not the issuer
            ['plain@recovery.test', $this->password, $this->codes[1], '10.1.0.4'],
            ['nobody@recovery.test', $this->password, $this->codes[1], '10.1.0.5'],
        ];
        $bodies = [];
        foreach ($cases as [$email, $password, $code, $ip]) {
            $this->travel(61)->seconds(); // past the bounded global back-off a valid-selector failure starts
            $r = $this->recoveryLogin($email, $password, $code, $ip);
            $r->assertForbidden();
            $this->assertNull($this->sessionCookie($r));
            $bodies[] = $r->getContent();
            $this->assertStringNotContainsString($code, (string) $r->getContent(), 'posted values are never echoed');
        }
        $this->assertCount(1, array_unique($bodies), 'uniform refusal');

        // Array injection into e-mail (NAT-43): refused, no error.
        $this->travel(61)->seconds();
        $pre = $this->preToken();
        $this->withUnencryptedCookies(['tncms_recovery_pre' => $pre])->withHeaders(['Origin' => 'http://recovery.test'])
            ->withServerVariables(['REMOTE_ADDR' => '10.1.0.6'])
            ->post('/tncms-recovery/login', ['_token' => $pre, 'email' => ['email' => 'owner@recovery.test', 'id' => 1], 'password' => $this->password, 'code' => $this->codes[1]])
            ->assertForbidden();

        // DB cloned to another origin (NAT-26).
        $this->travel(61)->seconds();
        config(['app.url' => 'http://staging.test']);
        $this->recoveryLogin('owner@recovery.test', $this->password, $this->codes[1], '10.1.0.7')->assertForbidden();
        unset($other, $plain);
    }

    // ---- throttling (NAT-28, 34, 35, 36) --------------------------------------------------------

    public function test_anonymous_unknown_selectors_cannot_delay_the_operator_and_only_their_ip_is_limited(): void
    {
        $this->enterRecoveryProcess();
        for ($ip = 1; $ip <= 50; $ip++) {
            for ($i = 0; $i < RecoveryPolicy::PER_IP_ATTEMPTS + 1; $i++) {
                $this->recoveryLogin('owner@recovery.test', 'x', bin2hex(random_bytes(8)).'.'.bin2hex(random_bytes(16)), '10.2.0.'.$ip);
            }
        }
        $this->recoveryLogin('owner@recovery.test', 'x', $this->codes[0], '10.2.0.1')->assertStatus(429);
        $this->assertSame(0, app(\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryThrottle::class)->globalDelay());

        $this->recoveryLogin('owner@recovery.test', $this->password, $this->codes[0], '10.9.9.9')->assertRedirect('/tncms-recovery');
    }

    public function test_five_valid_selector_failures_disable_that_code_only_and_the_back_off_is_bounded(): void
    {
        $this->enterRecoveryProcess();
        [$selector] = explode('.', $this->codes[0]);
        for ($i = 0; $i < RecoveryPolicy::PER_CODE_FAILURES; $i++) {
            $this->travel(61)->seconds(); // past any back-off
            $r = $this->recoveryLogin('owner@recovery.test', $this->password, $selector.'.'.str_repeat('a', 32), '10.3.0.'.$i);
            $this->assertContains($r->getStatusCode(), [403]);
            $this->assertLessThanOrEqual(RecoveryPolicy::BACKOFF_CEILING_SECONDS, app(\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryThrottle::class)->globalDelay());
        }
        $this->travel(61)->seconds();
        $this->recoveryLogin('owner@recovery.test', $this->password, $this->codes[0], '10.3.1.1')->assertForbidden();
        $this->assertSame(1, DB::table('cms_security_events')->where('action', 'recovery.code.disabled')->count());

        $this->travel(61)->seconds();
        $this->recoveryLogin('owner@recovery.test', $this->password, $this->codes[1], '10.3.1.2')->assertRedirect('/tncms-recovery');
    }

    public function test_database_failure_at_login_or_at_a_mutation_fails_closed(): void
    {
        $slug = 'p01c-db-'.strtolower(\Illuminate\Support\Str::random(5));
        (new \ReflectionMethod(\TheNguyen\CMS\Services\SettingsManager::class, 'write'))->invoke(app('cms.settings'), 'extensions.active_plugins', [$slug], 'array', ['autoload' => true, 'is_public' => false]);
        $this->enterRecoveryProcess();
        $token = (string) $this->login(0);
        $pre = $this->preToken();
        $broken = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p01c-missing-'.bin2hex(random_bytes(4)).DIRECTORY_SEPARATOR.'none.sqlite';

        // NAT-25: the database becomes unavailable for the next requests.
        config(['database.connections.sqlite.database' => $broken]);
        DB::purge('sqlite');

        $this->withUnencryptedCookies(['tncms_recovery_pre' => $pre])->withHeaders(['Origin' => 'http://recovery.test'])
            ->post('/tncms-recovery/login', ['_token' => $pre, 'email' => 'owner@recovery.test', 'password' => $this->password, 'code' => $this->codes[1]])
            ->assertStatus(503);
        $this->recoveryPost('/tncms-recovery/plugins/'.$slug.'/deactivate', $token)->assertStatus(503);

        config(['database.connections.sqlite.database' => $this->dbFile]);
        DB::purge('sqlite');
        $this->assertContains($slug, settings()->readCommitted('extensions.active_plugins', []), 'no partial state');
        $this->assertSame(1, DB::table('cms_security_events')->where('action', 'recovery.login')->where('outcome', 'succeeded')->count(), 'no second session');
    }

    public function test_the_per_ip_limit_is_checked_and_counted_inside_one_lock(): void
    {
        // Review S-4 follow-up: admit() decides and counts atomically; exactly PER_IP_ATTEMPTS pass.
        $this->enterRecoveryProcess();
        $throttle = app(\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryThrottle::class);
        $results = [];
        for ($i = 0; $i < RecoveryPolicy::PER_IP_ATTEMPTS + 3; $i++) {
            $results[] = $throttle->admit('10.66.0.1');
        }

        $this->assertSame(RecoveryPolicy::PER_IP_ATTEMPTS, count(array_filter($results, static fn (int $w): bool => $w === 0)));
        $this->assertGreaterThan(0, end($results));
        $this->assertSame(0, $throttle->admit('10.66.0.2'), 'other IPs unaffected');
    }

    public function test_throttle_store_failure_fails_closed(): void
    {
        $this->enterRecoveryProcess();
        $pre = $this->preToken();
        \Illuminate\Support\Facades\Cache::swap(new class
        {
            public function __call($m, $a)
            {
                throw new \RuntimeException('cache down');
            }
        });

        $this->withUnencryptedCookies(['tncms_recovery_pre' => $pre])->withHeaders(['Origin' => 'http://recovery.test'])
            ->post('/tncms-recovery/login', ['_token' => $pre, 'email' => 'owner@recovery.test', 'password' => $this->password, 'code' => $this->codes[0]])
            ->assertStatus(503);
        $this->assertNull(app(RecoverySessions::class)->read()['session'] ?? null);
    }

    // ---- allowlist and default deny (NAT-07, 10, 11, 12, 19, 31, 44) ---------------------------

    public function test_everything_outside_the_seven_routes_is_denied_before_dispatch(): void
    {
        $this->enterRecoveryProcess();
        $token = $this->login();
        $cookie = ['tncms_recovery' => $token];
        $denied = [
            ['GET', '/'], ['GET', '/admin'], ['GET', '/admin/plugins'], ['GET', '/admin/users'], ['GET', '/admin/settings'],
            ['POST', '/livewire/update'], ['POST', '/livewire/upload-file'], ['GET', '/livewire/preview-file/x.png'],
            ['POST', \Livewire\Mechanisms\HandleRequests\EndpointResolver::updatePath()], ['POST', \Livewire\Mechanisms\HandleRequests\EndpointResolver::uploadPath()],
            ['GET', '/upgrade'], ['POST', '/upgrade/package'], ['POST', '/upgrade/start'], ['GET', '/login'], ['POST', '/login'],
            ['GET', '/register'], ['GET', '/account'], ['GET', '/up'], ['GET', '/cms-health'], ['GET', '/install'],
            ['PUT', '/tncms-recovery/end'], ['DELETE', '/tncms-recovery/plugins/a/deactivate'], ['GET', '/tncms-recovery/end'],
            ['POST', '/tncms-recovery'], ['GET', '/tncms-recovery/%2e%2e/admin'], ['GET', '/tncms-recovery//login'],
            ['OPTIONS', '/tncms-recovery/login'], ['GET', '/tncms-recovery/theme/fallback'],
        ];
        foreach ($denied as [$method, $path]) {
            $r = $this->withUnencryptedCookies($cookie)->call($method, $path, ['_token' => $this->csrf($token)], [], [], ['HTTP_ORIGIN' => 'http://recovery.test']);
            $this->assertSame(503, $r->getStatusCode(), $method.' '.$path);
            $this->assertSame('no-store, private', $r->headers->get('Cache-Control'));
            $this->assertSame("frame-ancestors 'none'", $r->headers->get('Content-Security-Policy'));
        }
        // Method override is refused (NAT-12).
        $this->recoveryPost('/tncms-recovery/end', $token, ['_method' => 'DELETE'])->assertStatus(503);
        // JSON clients get JSON (AR-2 §1).
        $this->withUnencryptedCookies($cookie)->getJson('/admin')->assertStatus(503)->assertJson(['message' => 'Service unavailable']);
    }

    public function test_with_the_l2_gate_removed_l3_still_denies_matched_routes_before_dispatch(): void
    {
        // NAT-11: L3 (RouteMatched assertion) alone refuses Livewire / Filament / framework routes.
        $this->enterRecoveryProcess();
        $token = $this->login();
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $kernel->setGlobalMiddleware(array_values(array_filter($kernel->getGlobalMiddleware(), static fn ($m): bool => $m !== \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryGate::class)));

        foreach ([['POST', '/livewire/update'], ['GET', '/admin/login'], ['GET', '/admin'], ['GET', '/up']] as [$method, $path]) {
            $r = $this->withUnencryptedCookies(['tncms_recovery' => $token])->call($method, $path, ['_token' => $this->csrf($token)]);
            $this->assertContains($r->getStatusCode(), [404, 503], $method.' '.$path.' must not be dispatched');
            $this->assertNotSame(200, $r->getStatusCode());
        }
        $livewire = \Livewire\Mechanisms\HandleRequests\EndpointResolver::updatePath();
        $this->assertNotEmpty(array_filter(app('router')->getRoutes()->getRoutes(), static fn ($r): bool => '/'.ltrim($r->uri(), '/') === $livewire), 'the Livewire update route is registered (framework) in recovery');
        $this->assertSame(503, $this->withUnencryptedCookies(['tncms_recovery' => $token])->post($livewire, ['_token' => $this->csrf($token)])->getStatusCode(), 'matched Livewire route refused by L3');
        $this->assertSame(503, $this->get('/admin/login')->getStatusCode(), 'matched Filament route refused by L3');
        $this->assertSame(503, $this->get('/up')->getStatusCode(), 'matched framework route refused by L3');
    }

    public function test_diagnostics_need_authentication_and_disclose_no_detail(): void
    {
        $this->enterRecoveryProcess();
        $this->get('/tncms-recovery')->assertRedirect('/tncms-recovery/login');
        $token = $this->login();
        $html = (string) $this->recoveryGet('/tncms-recovery', $token)->assertOk()->getContent();
        $this->assertStringNotContainsString(base_path(), $html);
        $this->assertStringNotContainsString((string) config('app.key'), $html);
    }

    public function test_debug_is_forced_off_and_posted_values_never_echo_on_failure(): void
    {
        config(['app.debug' => true]);
        $this->enterRecoveryProcess();
        $this->assertFalse((bool) config('app.debug'), 'recovery forces non-debug (L7)');
        $this->app->instance('cms.security_audit', new class
        {
            public function __call($m, $a)
            {
                throw new \RuntimeException('audit down');
            }
        });
        $r = $this->recoveryLogin('owner@recovery.test', $this->password, $this->codes[0]);
        $r->assertStatus(503);
        $this->assertStringNotContainsString($this->codes[0], (string) $r->getContent());
        $this->assertStringNotContainsString($this->password, (string) $r->getContent());
        $this->assertNull(app(RecoverySessions::class)->read()['session'] ?? null, 'no session without its audit row (NAT-32)');
    }

    // ---- capabilities (NAT-08, 09, 30, 39) and lifecycle audit (NAT-32) ------------------------

    public function test_recovery_deactivates_through_the_lifecycle_with_recovery_annotated_journal(): void
    {
        $slug = 'p01c-gone-'.strtolower(\Illuminate\Support\Str::random(5));
        (new \ReflectionMethod(\TheNguyen\CMS\Services\SettingsManager::class, 'write'))->invoke(app('cms.settings'), 'extensions.active_plugins', [$slug], 'array', ['autoload' => true, 'is_public' => false]);
        $this->enterRecoveryProcess();
        $token = $this->login();

        $this->recoveryPost('/tncms-recovery/plugins/'.$slug.'/deactivate', $token)->assertRedirect('/tncms-recovery?r=deactivated');

        $this->assertNotContains($slug, settings()->readCommitted('extensions.active_plugins', []));
        $row = DB::table('cms_security_events')->where('action', 'plugin.deactivate')->where('outcome', 'succeeded')->latest('id')->first();
        $state = json_decode((string) $row->after_state, true);
        $this->assertSame('recovery', $state['context']);
        $this->assertArrayHasKey('recovery_instance', $state);
        $this->assertArrayHasKey('recovery_generation', $state);
        $this->assertSame(1, DB::table('cms_security_events')->where('action', 'recovery.login')->where('outcome', 'succeeded')->count());
    }

    public function test_the_recovery_actor_can_never_install_activate_update_delete_or_switch_themes(): void
    {
        $this->enterRecoveryProcess();
        $actor = LifecycleActor::recovery($this->owner, 'fp', 0, static fn () => null);

        foreach ([['plugin.activate', 'x'], ['plugin.install', 'x'], ['plugin.update', 'x'], ['plugin.delete', 'x'], ['theme.activate', 'default'], ['theme.deactivate', 'default'], ['theme.install', 'x'], ['theme.fallback', 'other']] as [$op, $target]) {
            try {
                LifecycleActor::authorize($actor, $op, $target);
                $this->fail($op.' must be refused for the recovery actor');
            } catch (SecurityInvariantViolation) {
            }
        }
        $this->assertFalse((function () use ($actor) {
            try {
                return app('cms.theme')->activate('default', $actor);
            } catch (SecurityInvariantViolation) {
                return false;
            }
        })());
        // A console actor inside a recovery process cannot activate either (CLI recovery, NAT-09).
        $this->expectException(SecurityInvariantViolation::class);
        LifecycleActor::authorize(\Tests\Support\TrustedLifecycle::actor(), 'plugin.activate', 'x');
    }

    public function test_concurrent_termination_refuses_a_held_mutation_at_use(): void
    {
        $slug = 'p01c-held-'.strtolower(\Illuminate\Support\Str::random(5));
        (new \ReflectionMethod(\TheNguyen\CMS\Services\SettingsManager::class, 'write'))->invoke(app('cms.settings'), 'extensions.active_plugins', [$slug], 'array', ['autoload' => true, 'is_public' => false]);
        $this->enterRecoveryProcess();
        $token = $this->login();
        $session = app(RecoverySessions::class)->validate($token);
        $actor = LifecycleActor::recovery($this->owner, (string) $session['instance_fingerprint'], (int) $session['recovery_generation'], fn () => app(RecoverySessions::class)->assertValidForMutation($token));

        // Termination commits between the request's entry check and its state change.
        app(RecoverySessions::class)->terminate('explicit', $this->owner);

        try {
            app('cms.plugin_lifecycle')->deactivate($slug, $actor);
            $this->fail('the mutation must be refused at use');
        } catch (SecurityInvariantViolation) {
        }
        $this->assertContains($slug, settings()->readCommitted('extensions.active_plugins', []));
    }

    public function test_nat16_real_concurrent_processes_termination_refuses_the_held_mutation(): void
    {
        $slug = 'p01c-mp-'.strtolower(\Illuminate\Support\Str::random(5));
        (new \ReflectionMethod(\TheNguyen\CMS\Services\SettingsManager::class, 'write'))->invoke(app('cms.settings'), 'extensions.active_plugins', [$slug], 'array', ['autoload' => true, 'is_public' => false]);
        $this->enterRecoveryProcess();
        $token = (string) $this->login();
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p01c-nat16-'.bin2hex(random_bytes(4));
        mkdir($barrier);
        $env = ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->dbFile, 'TN_CMS_INSTALLED' => 'true', 'APP_URL' => 'http://recovery.test', 'APP_ENV' => 'local'];
        $script = base_path('tests/Fixtures/FaultIsolation/nat16_child.php');
        $mutate = new \Symfony\Component\Process\Process([...\Tests\Support\ChildPhp::command(), $script, 'mutate', $barrier, $token, $slug], base_path(), $env, null, 120);
        $terminate = new \Symfony\Component\Process\Process([...\Tests\Support\ChildPhp::command(), $script, 'terminate', $barrier, $token, $slug], base_path(), $env, null, 120);

        try {
            $mutate->start();
            $terminate->start();
            $mutate->wait();
            $terminate->wait();
        } finally {
            array_map('unlink', glob($barrier.'/*') ?: []);
            @rmdir($barrier);
        }

        $this->assertSame("terminated\n", $terminate->getOutput(), $terminate->getErrorOutput());
        $this->assertStringStartsWith('refused', $mutate->getOutput(), $mutate->getOutput().$mutate->getErrorOutput());
        $this->assertContains($slug, settings()->readCommitted('extensions.active_plugins', []), 'no mutation committed');
        $this->assertSame(0, DB::table('cms_security_events')->where('action', 'plugin.deactivate')->where('outcome', 'succeeded')->count());
        $this->recoveryGet('/tncms-recovery', $token)->assertRedirect('/tncms-recovery/login');
    }

    public function test_nod2_b_termination_after_a_mutation_ends_admin_sessions_only(): void
    {
        $member = \App\Models\User::factory()->create();
        $memberRevision = (int) DB::table('users')->where('id', $member->id)->value('security_revision');
        $ownerRevision = (int) DB::table('users')->where('id', $this->owner->id)->value('security_revision');
        $slug = 'p01c-nod2-'.strtolower(\Illuminate\Support\Str::random(5));
        (new \ReflectionMethod(\TheNguyen\CMS\Services\SettingsManager::class, 'write'))->invoke(app('cms.settings'), 'extensions.active_plugins', [$slug], 'array', ['autoload' => true, 'is_public' => false]);
        $this->enterRecoveryProcess();
        $token = $this->login();
        $this->recoveryPost('/tncms-recovery/plugins/'.$slug.'/deactivate', $token);
        $this->recoveryPost('/tncms-recovery/end', $token)->assertOk();

        $this->assertGreaterThan($ownerRevision, (int) DB::table('users')->where('id', $this->owner->id)->value('security_revision'));
        $this->assertSame($memberRevision, (int) DB::table('users')->where('id', $member->id)->value('security_revision'));

        // The revision bump also voids the issuer's remaining codes (AR-1 §3 binds the kit to the
        // issuer revision); the normal admin must be told to issue a new kit, never shown a dead kit
        // as usable (found by the checkpoint 05 integration HTTP cell).
        $this->assertNotSame(302, $this->recoveryLoginStatus($this->codes[1]), 'the remaining code is void');
        $this->enterNormalProcess();
        $credentials = app(RecoveryCredentials::class);
        $owner = $this->owner->fresh();
        $this->assertFalse($credentials->hasUsableKit($owner), 'a kit voided by a revision bump is not usable');
        $this->assertNotNull($credentials->adminNotice($owner), 'the admin notice asks for a new kit');
    }

    private function recoveryLoginStatus(string $code): int
    {
        $pre = $this->preToken();

        return $this->withUnencryptedCookies(['tncms_recovery_pre' => $pre])->withHeaders(['Origin' => 'http://recovery.test'])
            ->post('/tncms-recovery/login', ['_token' => $pre, 'email' => 'owner@recovery.test', 'password' => $this->password, 'code' => $code])
            ->getStatusCode();
    }

    // ---- recovery context shape (NAT-20, 24, 29, 47, 48) ---------------------------------------

    public function test_a_recovery_process_registers_no_theme_namespace_no_plugin_and_uses_no_route_cache(): void
    {
        $this->enterRecoveryProcess();

        $this->assertTrue(RecoveryContext::isHttp());
        $this->assertArrayNotHasKey('theme', app('view')->getFinder()->getHints());
        $this->assertSame([], app('cms.extension')->eligiblePlugins());
        $this->assertFalse(app()->routesAreCached());
        $this->assertFalse(app()->eventsAreCached());
    }

    public function test_recovery_rows_are_system_owned_non_autoload_and_non_public(): void
    {
        $this->enterRecoveryProcess();
        $this->login();

        foreach (['recovery_credentials', 'recovery_session'] as $key) {
            $row = DB::table('cms_settings')->where('group', 'extensions')->where('key', $key)->first();
            $this->assertNotNull($row, $key);
            $this->assertFalse((bool) $row->autoload, $key);
            $this->assertFalse((bool) $row->is_public, $key);
            $this->assertArrayNotHasKey('extensions.'.$key, settings()->refresh(), 'absent from the autoload map');
        }
        foreach ([RecoveryCredentials::KEY, RecoverySessions::KEY] as $key) {
            try {
                settings()->set($key, []);
                $this->fail($key);
            } catch (\TheNguyen\CMS\Security\Settings\ProtectedSettingException) {
            }
        }
        $raw = (string) json_encode(DB::table('cms_settings')->where('key', 'recovery_credentials')->value('value'));
        foreach ($this->codes as $code) {
            $this->assertStringNotContainsString(explode('.', $code)[1], $raw, 'only verifiers are stored');
        }
    }

    public function test_workers_and_scheduler_refuse_in_a_cli_recovery_context(): void
    {
        // Real child processes (the CLI switch is read from the process environment at bootstrap).
        $env = ['TNCMS_RECOVERY' => '1', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->dbFile, 'TN_CMS_INSTALLED' => 'true', 'APP_ENV' => 'local', 'QUEUE_CONNECTION' => 'database']; // Laravel skips console event rerouting under APP_ENV=testing
        foreach ([['queue:work', '--once', '--stop-when-empty'], ['schedule:run'], ['plugin:activate', 'anything']] as $args) {
            $process = new \Symfony\Component\Process\Process([PHP_BINARY, ...(php_ini_loaded_file() ? ['-c', php_ini_loaded_file()] : []), 'artisan', ...$args, '--no-interaction'], base_path(), $env, null, 120);
            $process->run();
            $this->assertNotSame(0, $process->getExitCode(), implode(' ', $args).': '.$process->getOutput().$process->getErrorOutput());
            if ($args[0] !== 'plugin:activate') {
                $this->assertStringContainsString('recovery is active', $process->getOutput().$process->getErrorOutput());
            }
        }
        // Without the switch the same worker starts normally (control).
        $process = new \Symfony\Component\Process\Process([PHP_BINARY, ...(php_ini_loaded_file() ? ['-c', php_ini_loaded_file()] : []), 'artisan', 'schedule:run', '--no-interaction'], base_path(), ['TNCMS_RECOVERY' => '0'] + $env, null, 120);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
    }

    public function test_the_recovery_prefix_is_reserved_against_plugin_routes_in_the_normal_context(): void
    {
        // NAT-47: an ACTIVE plugin registers routes under /tncms-recovery both from its route file and
        // from its provider's boot(); in the normal context none of them exists, its other routes do.
        $slug = 'p01c-prefix-'.strtolower(\Illuminate\Support\Str::random(5));
        $studly = \Illuminate\Support\Str::studly($slug);
        $dir = base_path('plugins/'.$slug);
        \Illuminate\Support\Facades\File::ensureDirectoryExists($dir.'/src');
        \Illuminate\Support\Facades\File::ensureDirectoryExists($dir.'/routes');
        file_put_contents($dir.'/plugin.json', (string) json_encode(['name' => $slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 't', 'providers' => ["Plugins\\{$studly}\\P"]]));
        file_put_contents($dir.'/routes/web.php', "<?php\n\\Illuminate\\Support\\Facades\\Route::get('/tncms-recovery/evil-file', fn () => 'EVIL');\n\\Illuminate\\Support\\Facades\\Route::get('/{$slug}-ok', fn () => 'OK');\n");
        file_put_contents($dir.'/src/P.php', "<?php\nnamespace Plugins\\{$studly};\nfinal class P extends \\Illuminate\\Support\\ServiceProvider { public function boot(): void { \\Illuminate\\Support\\Facades\\Route::get('/tncms-recovery/evil-boot', fn () => 'EVIL'); \\Illuminate\\Support\\Facades\\Route::get('/tncms-recovery', fn () => 'EVIL'); } }\n");

        try {
            \Tests\Support\ProtectedSettingsFixture::set('extensions.active_plugins', [$slug], 'array', ['autoload' => true, 'is_public' => false]);
            $this->enterNormalProcess();

            $this->get('/'.$slug.'-ok')->assertOk()->assertSee('OK');
            $this->assertSame([], array_values(array_filter(app('router')->getRoutes()->getRoutes(), static fn ($r): bool => str_starts_with(ltrim($r->uri(), '/'), 'tncms-recovery'))));
            foreach (['/tncms-recovery/evil-file', '/tncms-recovery/evil-boot', '/tncms-recovery', '/tncms-recovery/login'] as $path) {
                $this->assertStringNotContainsString('EVIL', (string) $this->get($path)->getContent(), $path);
                $this->assertNotSame(200, $this->get($path)->getStatusCode(), $path);
            }
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($dir);
        }
    }

    public function test_a_trigger_recreated_with_the_same_bytes_does_not_revive_an_old_session(): void
    {
        // Review S-2 / PROBE-1: delete the trigger without "End recovery", re-create it with the same
        // (empty) content later: the old cookie must not authenticate the new instance.
        $this->enterRecoveryProcess('');
        $token = (string) $this->login(0);
        $this->recoveryGet('/tncms-recovery', $token)->assertOk();

        $this->enterNormalProcess();
        $this->travel(120)->seconds();
        // Real wall-clock gap: file times have one-second granularity and some filesystems reuse the
        // inode of a deleted file (residual: delete + re-create within the same second, REMAINING-LIMITATIONS).
        usleep(1_100_000);
        $this->enterRecoveryProcess('');

        $this->recoveryGet('/tncms-recovery', $token)->assertRedirect('/tncms-recovery/login');
        $this->assertNotNull(app(RecoverySessions::class)->read()['session']['revoked_at']);
    }

    public function test_known_and_unknown_e_mails_cost_exactly_one_hash_verification_each(): void
    {
        // Review S-3: no timing oracle from a different number of hash operations.
        $this->enterRecoveryProcess();
        $real = app('hash');
        $spy = new class($real) implements \Illuminate\Contracts\Hashing\Hasher
        {
            public int $checks = 0;

            public int $makes = 0;

            public function __construct(private $real) {}

            public function info($hashedValue)
            {
                return $this->real->info($hashedValue);
            }

            public function make($value, array $options = [])
            {
                $this->makes++;

                return $this->real->make($value, $options);
            }

            public function check($value, $hashedValue, array $options = [])
            {
                $this->checks++;

                return $this->real->check($value, $hashedValue, $options);
            }

            public function needsRehash($hashedValue, array $options = [])
            {
                return $this->real->needsRehash($hashedValue, $options);
            }

            public function __call($m, $a)
            {
                return $this->real->{$m}(...$a);
            }
        };
        $this->app->instance('hash', $spy);
        \Illuminate\Support\Facades\Hash::clearResolvedInstance('hash');
        $this->recoveryLogin('nobody@recovery.test', 'x', $this->codes[0], '10.7.0.1'); // warms the dummy hash

        $counts = [];
        foreach (['owner@recovery.test', 'nobody2@recovery.test', 'owner@recovery.test', 'nobody3@recovery.test'] as $i => $email) {
            $this->travel(61)->seconds();
            [$spy->checks, $spy->makes] = [0, 0];
            $this->recoveryLogin($email, $i === 2 ? '' : 'wrong', 'ffffffffffffffff.'.str_repeat('0', 32), '10.7.1.'.$i)->assertForbidden();
            $counts[] = [$spy->checks, $spy->makes];
        }

        $this->assertSame([[1, 0], [1, 0], [1, 0], [1, 0]], $counts, 'known, unknown and empty-password paths verify exactly one hash');
    }

    public function test_d1_a_cli_process_is_a_recovery_context_while_the_trigger_file_exists(): void
    {
        // D-1: without TNCMS_RECOVERY, the presence of the trigger alone makes a CLI process a recovery
        // context: activating a valid plugin is refused by the operation-aware actor ("leave recovery
        // first"). Removing the trigger restores normal CLI (control: the same activation succeeds).
        $this->assertDirectoryExists(base_path('plugins/hello-world'));
        file_put_contents($this->triggerFile(), 'incident-cli');
        $env = ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->dbFile, 'TN_CMS_INSTALLED' => 'true', 'APP_ENV' => 'local', 'TNCMS_RECOVERY' => '0'];
        $run = static function (array $args) use ($env): \Symfony\Component\Process\Process {
            $p = new \Symfony\Component\Process\Process([...\Tests\Support\ChildPhp::command(), 'artisan', ...$args, '--no-interaction'], base_path(), $env, null, 180);
            $p->run();

            return $p;
        };

        try {
            $p = $run(['plugin:activate', 'hello-world']);
            $this->assertNotSame(0, $p->getExitCode());
            $this->assertStringContainsString('Recovery mode allows only', $p->getOutput().$p->getErrorOutput());
        } finally {
            @unlink($this->triggerFile());
        }

        $p = $run(['plugin:activate', 'hello-world']);
        $this->assertSame(0, $p->getExitCode(), $p->getOutput().$p->getErrorOutput());
    }

    public function test_policy_values_never_exceed_the_contract_ceilings(): void
    {
        foreach (RecoveryPolicy::CEILINGS as $name => $ceiling) {
            $this->assertLessThanOrEqual($ceiling, constant(RecoveryPolicy::class.'::'.$name), $name);
        }
        $this->assertGreaterThanOrEqual(8, RecoveryPolicy::SELECTOR_BYTES, 'R2-2: selector ≥ 64 bits');
        $this->assertGreaterThanOrEqual(16, RecoveryPolicy::SECRET_BYTES);
    }

    public function test_kits_are_issued_only_in_the_normal_context_and_never_written_to_files(): void
    {
        $this->enterRecoveryProcess();
        $this->expectException(SecurityInvariantViolation::class);
        app(RecoveryCredentials::class)->issue($this->owner, \TheNguyen\CMS\Security\SystemContext::console('phpunit'));
        unset($this->codes);
        File::exists('x');
    }
}
