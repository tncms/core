<?php

declare(strict_types=1);

namespace Tests\Feature\Security\G3;

use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P09 G3 WP-A4, TD-CORE-046: "EnforceSecurityRevision is not in Livewire's persistent middleware". The .42.2
 * disposition deferred adding it because the Livewire update endpoint already runs the `web` group, which contains
 * EnforceSecurityRevision. WebGroupMandatoryMiddlewareTest proves that structurally (the route's middleware list);
 * this test proves the BEHAVIOUR through real requests on an installed site in a child process: a Livewire update
 * request made with a session whose security revision changed is refused (401) and the session is ended, while a
 * current session is not refused. If this ever fails, the persistent-middleware registration becomes necessary.
 */
final class LivewireUpdateRevocationTest extends TestCase
{
    public function test_a_livewire_update_with_a_revoked_session_is_refused_and_a_current_one_is_not(): void
    {
        $dir = sys_get_temp_dir().'/tncms-g3-lwrev-'.bin2hex(random_bytes(4));
        @mkdir($dir, 0777, true);
        $db = $dir.'/site.sqlite';
        touch($db);
        $env = ['APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'), 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db,
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
            'APP_CONFIG_CACHE' => 'bootstrap/cache/lwrev-none-config.php', 'APP_ROUTES_CACHE' => 'bootstrap/cache/lwrev-none-routes.php',
            'APP_EVENTS_CACHE' => 'bootstrap/cache/lwrev-none-events.php'];
        $php = (new PhpExecutableFinder)->find(false) ?: PHP_BINARY;
        $ini = php_ini_loaded_file();
        $prefix = array_merge([$php], $ini ? ['-c', $ini] : []);

        try {
            $migrate = new Process(array_merge($prefix, ['artisan', 'migrate', '--force', '--seed', '--seeder=TheNguyen\\CMS\\Database\\Seeders\\CmsRolePermissionSeeder']), base_path(), $env + ['TN_CMS_INSTALLED' => 'false']);
            $migrate->setTimeout(300)->run();
            $this->assertTrue($migrate->isSuccessful(), 'fixture database: '.$migrate->getOutput().$migrate->getErrorOutput());

            file_put_contents($dir.'/probe.php', self::SCRIPT);
            $probe = new Process(array_merge($prefix, [$dir.'/probe.php', base_path()]), base_path(), $env + ['TN_CMS_INSTALLED' => 'true']);
            $probe->setTimeout(300)->run();
            $lines = preg_split('/\R/', trim($probe->getOutput())) ?: [];
            $r = json_decode((string) end($lines), true);
            $this->assertIsArray($r, 'probe: '.$probe->getOutput().$probe->getErrorOutput());
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }

        $this->assertNotSame('', $r['livewire_uri'], 'the Livewire update route exists');
        $this->assertNotSame(401, $r['current']['status'], 'control: a current session is not refused');
        $this->assertTrue($r['current']['still_signed_in'], 'control: a current session keeps its login');
        $this->assertSame(401, $r['revoked']['status'], 'a revoked session is refused on the Livewire update endpoint');
        $this->assertFalse($r['revoked']['still_signed_in'], 'and the session is ended');
    }

    private const SCRIPT = <<<'PHP'
<?php
$base = $argv[1];
chdir($base);
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->instance('request', Illuminate\Http\Request::create('/', 'GET'));
$kernel->bootstrap();

$lw = collect(app('router')->getRoutes()->getRoutes())->first(static fn ($r) => str_ends_with((string) $r->uri(), 'livewire/update') || str_contains((string) $r->getName(), 'livewire.update'));
$uri = $lw ? '/'.ltrim((string) $lw->uri(), '/') : '';

$user = static function (string $email): App\Models\User {
    $u = new App\Models\User(['name' => 'Probe', 'email' => $email, 'password' => 'lw-rev-old-password-1']);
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
$signedIn = static function (string $sid): bool {
    $store = app('session')->driver();
    $store->setId($sid);
    $store->start();
    $key = app('auth')->guard('web')->getName();
    $in = $store->get($key) !== null;
    app('session')->driver()->setId(null);
    app('session')->driver()->flush();
    app('auth')->forgetGuards();
    return $in;
};
$update = static function (string $sid) use ($kernel, $uri): int {
    app('auth')->forgetGuards();
    $name = config('session.cookie');
    $value = app('encrypter')->encrypt(Illuminate\Cookie\CookieValuePrefix::create($name, app('encrypter')->getKey()).$sid, false);
    $request = Illuminate\Http\Request::create($uri, 'POST', [], [$name => $value], [], [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_LIVEWIRE' => '1',
    ], json_encode(['components' => []]));
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    app('auth')->forgetGuards();
    return $response->getStatusCode();
};

$out = ['livewire_uri' => $uri];

$a = $user('lw-rev-current@example.test');
$sid = $session($a);
$out['current'] = ['status' => $update($sid), 'still_signed_in' => $signedIn($sid)];

$b = $user('lw-rev-revoked@example.test');
$sid = $session($b);
app('session')->driver()->setId(null);
app('session')->driver()->flush();
app('auth')->forgetGuards();
$b->forceFill(['password' => 'lw-rev-new-password-2'])->save(); // a security change elsewhere bumps the revision
$out['revoked'] = ['status' => $update($sid), 'still_signed_in' => $signedIn($sid)];

echo json_encode($out), "\n";
PHP;
}
