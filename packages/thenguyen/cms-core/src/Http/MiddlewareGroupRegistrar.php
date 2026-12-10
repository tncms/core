<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Http;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel as FoundationHttpKernel;

/**
 * Adds Core-owned middleware to a route middleware group through the HTTP Kernel, the
 * authority Laravel re-syncs onto the Router.
 *
 * `Kernel::appendMiddlewareToGroup()` / `prependMiddlewareToGroup()` / `setMiddlewareGroups()`
 * overwrite every Router group with the Kernel's copy, so an entry added on the Router only
 * disappears as soon as a plugin uses that supported API. Registering through the Kernel
 * keeps Core's middleware in both. Before mutating, entries present on the Router but not
 * yet in the Kernel are adopted, so this sync cannot drop them either. Boot-time only: no
 * per-request work.
 *
 * @internal Core registration helper; plugins use Laravel's Kernel group API directly.
 */
final class MiddlewareGroupRegistrar
{
    public function __construct(private readonly Application $app) {}

    public function prepend(string $group, string $middleware): void
    {
        $this->add($group, $middleware, true);
    }

    public function append(string $group, string $middleware): void
    {
        $this->add($group, $middleware, false);
    }

    private function add(string $group, string $middleware, bool $prepend): void
    {
        $router = $this->app['router'];
        $kernelWasResolved = $this->app->resolved(HttpKernel::class);
        // Read before resolving: constructing the Kernel re-syncs (overwrites) the Router groups.
        $routerGroup = array_values($router->getMiddlewareGroups()[$group] ?? []);
        $kernel = $this->app->bound(HttpKernel::class) ? $this->app->make(HttpKernel::class) : null;

        if (! $kernel instanceof FoundationHttpKernel || ! array_key_exists($group, $kernel->getMiddlewareGroups())) {
            $prepend ? $router->prependMiddlewareToGroup($group, $middleware) : $router->pushMiddlewareToGroup($group, $middleware);

            return;
        }

        $groups = $kernel->getMiddlewareGroups();
        $kernelGroup = array_values($groups[$group]);
        // A resolved Kernel's last sync is the Router's base, so the Router group is the
        // effective state. Otherwise keep the Kernel group and add the Router-only entries.
        $effective = $kernelWasResolved && $routerGroup !== []
            ? $routerGroup
            : [...$kernelGroup, ...array_values(array_diff($routerGroup, $kernelGroup))];

        if ($effective !== $kernelGroup) {
            $groups[$group] = $effective;
            $kernel->setMiddlewareGroups($groups);
        }

        $prepend ? $kernel->prependMiddlewareToGroup($group, $middleware) : $kernel->appendMiddlewareToGroup($group, $middleware);
    }
}
