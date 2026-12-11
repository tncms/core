<?php

declare(strict_types=1);

namespace Tests\Feature\Security\WebRevocation;

use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Session revocation on the `web` group must survive an extension adding its own `web`
 * middleware through the supported HTTP Kernel API (appendMiddlewareToGroup /
 * prependMiddlewareToGroup), which re-syncs every Router group from the Kernel.
 *
 * Runs in a child process that boots an INSTALLED site exactly like a web request
 * (HTTP Kernel constructed first, then bootstrapped): the suite's uninstalled boot runs
 * installer-only `web` registrations after Core's and hides the production state.
 * Outcomes are checked through real requests handled by the HTTP Kernel, not only the
 * group membership.
 */
final class WebGroupMandatoryMiddlewareTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private static ?array $result = null;

    /** Set once a child process failed: every later test fails fast instead of re-running it. */
    private static ?string $failure = null;

    private function probeResult(): array
    {
        if (self::$result !== null) {
            return self::$result;
        }
        if (self::$failure !== null) {
            $this->fail(self::$failure);
        }

        $dir = sys_get_temp_dir().'/tncms-webrev-'.bin2hex(random_bytes(4));
        @mkdir($dir, 0777, true);
        $db = $dir.'/site.sqlite';
        touch($db);
        // The child gets this suite's key (a CI checkout has no .env) and never reads cached config or routes.
        $env = ['APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'), 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db,
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
            // Relative to the base path and never created: a cached config, route or event file can't be read.
            'APP_CONFIG_CACHE' => 'bootstrap/cache/webrev-none-config.php', 'APP_ROUTES_CACHE' => 'bootstrap/cache/webrev-none-routes.php',
            'APP_EVENTS_CACHE' => 'bootstrap/cache/webrev-none-events.php'];
        $php = (new PhpExecutableFinder)->find(false) ?: PHP_BINARY;
        $ini = php_ini_loaded_file();
        $prefix = array_merge([$php], $ini ? ['-c', $ini] : []);

        try {
            $migrate = new Process(array_merge($prefix, ['artisan', 'migrate', '--force', '--seed', '--seeder=TheNguyen\\CMS\\Database\\Seeders\\CmsRolePermissionSeeder']), base_path(), $env + ['TN_CMS_INSTALLED' => 'false']);
            $migrate->setTimeout(300)->run();
            if (! $migrate->isSuccessful()) {
                self::$failure = 'fixture database: '.$migrate->getOutput().$migrate->getErrorOutput();
                $this->fail(self::$failure);
            }

            $script = $dir.'/probe.php';
            file_put_contents($script, self::SCRIPT);
            $probe = new Process(array_merge($prefix, [$script, base_path()]), base_path(), $env + ['TN_CMS_INSTALLED' => 'true']);
            $probe->setTimeout(300)->run();
            $out = trim($probe->getOutput());
            $lines = preg_split('/\R/', $out) ?: [];
            $json = json_decode((string) end($lines), true); // the probe prints its JSON result last
            if (! is_array($json)) {
                self::$failure = 'probe: '.$out.$probe->getErrorOutput();
                $this->fail(self::$failure);
            }

            return self::$result = $json;
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) { // includes SQLite -journal/-wal/-shm sidecars
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    public function test_the_web_group_keeps_session_revocation_after_extension_registration_in_either_order(): void
    {
        $r = $this->probeResult();
        $this->assertSame(1, $r['esr_before'], 'installed boot: present once');
        $this->assertSame(1, $r['esr_after'], 'present exactly once after two extensions changed the group');
        $this->assertTrue($r['no_store_after']);
        $this->assertTrue($r['extension_kept'], 'the extension middleware is kept too');
    }

    public function test_a_session_revoked_by_a_password_change_elsewhere_is_signed_out_on_web_routes(): void
    {
        $r = $this->probeResult();
        $this->assertSame('in', $r['password']['before'], 'precondition: signed in');
        $this->assertNotSame('in', $r['password']['after'], 'the stale session must not stay signed in');
        $this->assertSame('guest', $r['password']['then'], 'and stays signed out');
    }

    public function test_an_operator_session_revocation_ends_the_session_on_web_routes(): void
    {
        $r = $this->probeResult();
        $this->assertSame('in', $r['revoke']['before']);
        $this->assertNotSame('in', $r['revoke']['after']);
        $this->assertSame('guest', $r['revoke']['then']);
    }

    public function test_a_current_session_is_not_disturbed(): void
    {
        $r = $this->probeResult();
        $this->assertSame(['in', 'in'], $r['current']);
    }

    public function test_an_unstamped_session_does_not_survive_a_security_change_made_before_its_next_request(): void
    {
        $r = $this->probeResult();
        $this->assertNotSame('in', $r['legacy_after_change'][0], 'a session that cannot prove it postdates the change must not be adopted: '.json_encode($r['legacy_after_change']));
        $this->assertSame('guest', $r['legacy_after_change'][1]);
    }

    public function test_an_unstamped_session_of_a_user_without_security_changes_is_kept(): void
    {
        $r = $this->probeResult();
        $this->assertSame(['in', 'in'], $r['legacy_unchanged'], 'compatibility: legacy sessions stay valid while nothing changed');
    }

    public function test_livewire_update_and_the_admin_panel_each_run_revocation_exactly_once(): void
    {
        $r = $this->probeResult();
        $this->assertSame(1, $r['livewire_update_esr'], 'Livewire updates run revocation once');
        $this->assertSame(1, $r['admin_dashboard_esr'], 'admin pages run revocation once');
    }

    private const SCRIPT = <<<'PHP'
<?php
namespace Probe { final class ExtensionNoop { public function handle($request, \Closure $next) { return $next($request); } } }
namespace {
    $base = $argv[1];
    chdir($base);
    require $base.'/vendor/autoload.php';
    $app = require $base.'/bootstrap/app.php';
    // As public/index.php: the HTTP Kernel exists before the providers boot.
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $app->instance('request', Illuminate\Http\Request::create('/', 'GET'));
    $kernel->bootstrap();
    $esr = TheNguyen\CMS\Http\Middleware\EnforceSecurityRevision::class;
    $count = static fn (): int => count(array_keys(app('router')->getMiddlewareGroups()['web'] ?? [], $esr, true));
    $out = ['esr_before' => $count()];
    // Two extensions following the documented contract, in both orders.
    $kernel->appendMiddlewareToGroup('web', Probe\ExtensionNoop::class);
    $kernel->prependMiddlewareToGroup('web', Probe\ExtensionNoop::class);
    $web = app('router')->getMiddlewareGroups()['web'] ?? [];
    $out['esr_after'] = $count();
    $out['no_store_after'] = in_array(TheNguyen\CMS\Http\Middleware\SensitiveResponseCacheHeaders::class, $web, true);
    $out['extension_kept'] = in_array(Probe\ExtensionNoop::class, $web, true);

    Illuminate\Support\Facades\Route::middleware('web')->post('/__web-revocation/probe', static fn (): string => auth()->check() ? 'in' : 'guest');
    app('router')->getRoutes()->refreshNameLookups();

    $user = static function (string $email): App\Models\User {
        $u = new App\Models\User(['name' => 'Probe', 'email' => $email, 'password' => 'web-rev-old-password-1']);
        $u->save();
        TheNguyen\CMS\Models\Role::query()->where('slug', 'subscriber')->firstOrFail()->users()->attach($u->id);
        return $u->fresh();
    };
    $session = static function (App\Models\User $u): string {
        $store = app('session')->driver();
        $store->setId(null);
        $store->start();
        app('auth')->guard('web')->login($u);
        TheNguyen\CMS\Security\SecurityRevision::stamp($store, $u->fresh());
        $store->save();
        app('auth')->forgetGuards();
        return $store->getId();
    };
    $hit = static function (string $sid) use ($kernel): string {
        app('auth')->forgetGuards();
        $name = config('session.cookie');
        $value = app('encrypter')->encrypt(Illuminate\Cookie\CookieValuePrefix::create($name, app('encrypter')->getKey()).$sid, false);
        $request = Illuminate\Http\Request::create('/__web-revocation/probe', 'POST', [], [$name => $value]);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        app('auth')->forgetGuards();
        return $response->isRedirection() ? 'redirect' : trim((string) $response->getContent());
    };

    $a = $user('web-rev-a@example.test');
    $sid = $session($a);
    $before = $hit($sid);
    $a->forceFill(['password' => 'web-rev-new-password-2'])->save(); // the admin user editor's path
    $out['password'] = ['before' => $before, 'after' => $hit($sid), 'then' => $hit($sid)];

    $b = $user('web-rev-b@example.test');
    $sid = $session($b);
    $before = $hit($sid);
    Illuminate\Support\Facades\Artisan::call('cms:security:revoke-sessions', ['--user' => $b->id]);
    $out['revoke'] = ['before' => $before, 'after' => $hit($sid), 'then' => $hit($sid)];

    $c = $user('web-rev-c@example.test');
    $sid = $session($c);
    $out['current'] = [$hit($sid), $hit($sid)];

    // A session established before the revision existed (or never seen by the middleware) carries no stamp.
    $legacy = static function (App\Models\User $u) use ($session): string {
        $sid = $session($u);
        $store = app('session')->driver();
        $store->setId($sid);
        $store->start();
        $store->forget(TheNguyen\CMS\Security\SecurityRevision::SESSION_KEY);
        $store->save();
        return $sid;
    };
    $d = $user('web-rev-d@example.test');
    $sid = $legacy($d);
    // The change is made elsewhere: this process must not hold the victim's session as its own.
    app('session')->driver()->setId(null);
    app('session')->driver()->flush();
    app('auth')->forgetGuards();
    $d->forceFill(['password' => 'web-rev-new-password-3'])->save();
    $out['legacy_after_change'] = [$hit($sid), $hit($sid)];

    $e = $user('web-rev-e@example.test');
    $sid = $legacy($e);
    $out['legacy_unchanged'] = [$hit($sid), $hit($sid)];

    $router = app('router');
    $lw = collect($router->getRoutes()->getRoutes())->first(static fn ($r) => str_ends_with((string) $r->uri(), 'livewire/update') || str_contains((string) $r->getName(), 'livewire.update'));
    $out['livewire_update_esr'] = $lw ? count(array_keys($router->gatherRouteMiddleware($lw), $esr, true)) : -1;
    $dash = $router->getRoutes()->getByName('filament.admin.pages.dashboard');
    $out['admin_dashboard_esr'] = $dash ? count(array_keys($router->gatherRouteMiddleware($dash), $esr, true)) : -1;
    echo json_encode($out), "\n";
}
PHP;
}
