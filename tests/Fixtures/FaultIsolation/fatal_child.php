<?php

// WP-A1 child process: one real HTTP request through a freshly bootstrapped application whose active plugins live in
// argv[1] (plugins root); argv[2] is the request path and argv[3] the method (default GET /). A PHP fatal ends this process; Laravel's shutdown handler
// renders the response. The status is reported on STDERR by a shutdown function that is queued after Laravel's, the
// body is what the application sent to STDOUT.
declare(strict_types=1);

[$_, $pluginsRoot] = $argv;
$path = $argv[2] ?? '/';
$method = $argv[3] ?? 'GET';
require dirname(__DIR__, 3).'/vendor/autoload.php';

register_shutdown_function(static function (): void {
    register_shutdown_function(static function (): void {
        fwrite(STDERR, "\nSTATUS ".var_export(http_response_code(), true)."\n");
    });
});

$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class, static function ($app) use ($pluginsRoot): void {
    $app['config']->set('cms.paths.plugins', $pluginsRoot);
});

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$request = Illuminate\Http\Request::create($path, $method, [], [], [], ['HTTP_ACCEPT' => 'text/html']);
$response = $kernel->handle($request);
http_response_code($response->getStatusCode());
echo $response->getContent();
$kernel->terminate($request, $response);
