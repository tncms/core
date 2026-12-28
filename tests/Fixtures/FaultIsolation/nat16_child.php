<?php

// NAT-16 child process: argv[1] = role (mutate|terminate), argv[2] = barrier dir, argv[3] = token, argv[4] = slug.
// "mutate" passes the request entry check, signals "ready", waits for "go", then deactivates with the recovery actor
// (check-at-use inside the EXTENSION_STATE transaction). "terminate" waits for "ready", ends recovery, signals "go".
declare(strict_types=1);

[$_, $role, $dir, $token, $slug] = $argv;
require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$wait = static function (string $file): void {
    $deadline = microtime(true) + 60;
    while (! is_file($file)) {
        if (microtime(true) > $deadline) {
            fwrite(STDOUT, "timeout\n");
            exit(3);
        }
        usleep(20_000);
    }
};
$sessions = app(TheNguyen\CMS\FaultIsolation\Recovery\RecoverySessions::class);

if ($role === 'terminate') {
    $wait($dir.'/ready');
    $sessions->terminate('explicit');
    touch($dir.'/go');
    fwrite(STDOUT, "terminated\n");
    exit(0);
}

$session = $sessions->validate($token);
if ($session === null) {
    fwrite(STDOUT, "entry-refused\n");
    exit(2);
}
$user = App\Models\User::query()->find($session['user_id']);
$actor = TheNguyen\CMS\Security\LifecycleActor::recovery($user, (string) $session['instance_fingerprint'], (int) $session['recovery_generation'], static fn () => $sessions->assertValidForMutation($token));
touch($dir.'/ready');
$wait($dir.'/go');

try {
    $ok = app('cms.plugin_lifecycle')->deactivate($slug, $actor);
    fwrite(STDOUT, $ok ? "mutated\n" : "not-mutated\n");
} catch (TheNguyen\CMS\Security\SecurityInvariantViolation $e) {
    fwrite(STDOUT, 'refused '.$e->getMessage()."\n");
}
