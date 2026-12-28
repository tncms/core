<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation;

use Illuminate\Support\Facades\Facade;

/**
 * Process-state sandbox for the activation probe (Fault Isolation §4, review M1).
 *
 * Captures the full property state of the container and of every resolved shared service the
 * plugin's register()/boot()/routes can write to (router + route collection, events, config,
 * view factory/finder, Blade, translator + loader, gate, and every resolved Core/application
 * singleton: search, ownership, profile, account, sitemap, permission registries, ...), and
 * restores it afterwards. The probe therefore runs against the LIVE registries (so duplicates
 * with the active extensions are detected) and leaves no registration behind.
 *
 * Shallow restore: array/scalar properties are restored by value; object references are put
 * back as they were. Objects created during the probe are dropped with the restored tables.
 * Facade caches are cleared so no facade keeps a probe-time instance.
 */
final class ProbeSandbox
{
    /** Framework services whose internal state a provider commonly mutates. */
    private const FRAMEWORK = ['router', 'events', 'config', 'view', 'blade.compiler', 'translator', 'translation.loader', \Illuminate\Contracts\Auth\Access\Gate::class, 'url', 'migrator', 'filament'];

    /** Resolved singletons of these namespaces are captured too (Core, app, Filament and Livewire registries). */
    private const NAMESPACES = ['TheNguyen\\CMS\\', 'App\\', 'Filament\\', 'Livewire\\'];

    /** @var list<array{0: object, 1: array<string, array<string, mixed>>}> */
    private array $states = [];

    /** @param  list<class-string>  $exclude  objects whose state must survive the probe */
    public static function capture(\Illuminate\Contracts\Foundation\Application $app, array $exclude = []): self
    {
        $sandbox = new self;
        $sandbox->remember($app);

        foreach (self::FRAMEWORK as $abstract) {
            if ($app->resolved($abstract)) {
                $sandbox->remember($app->make($abstract));
            }
        }

        if ($app->resolved('router')) {
            $sandbox->remember($app->make('router')->getRoutes());
        }

        // view.finder is a non-shared binding: capture the finder the factory actually uses.
        if ($app->resolved('view')) {
            $sandbox->remember($app->make('view')->getFinder());
        }

        if ($app->resolved('translator')) {
            $sandbox->remember($app->make('translator')->getLoader());
        }

        $instances = (fn (): array => $this->instances)->call($app);

        foreach ($instances as $instance) {
            if (is_object($instance) && ! in_array($instance::class, $exclude, true)
                && array_filter(self::NAMESPACES, static fn (string $ns): bool => str_starts_with($instance::class, $ns)) !== []) {
                $sandbox->remember($instance);
            }
        }

        return $sandbox;
    }

    public function restore(): void
    {
        foreach ($this->states as [$object, $byClass]) {
            foreach ($byClass as $class => $props) {
                $setter = function (array $props): void {
                    foreach ($props as $name => $value) {
                        $this->{$name} = $value;
                    }
                };
                \Closure::bind($setter, $object, $class)($props);
            }
        }

        Facade::clearResolvedInstances();
    }

    private function remember(object $object): void
    {
        foreach ($this->states as [$known]) {
            if ($known === $object) {
                return;
            }
        }

        $byClass = [];

        for ($ref = new \ReflectionClass($object); $ref !== false; $ref = $ref->getParentClass()) {
            $props = [];

            foreach ($ref->getProperties() as $property) {
                if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $ref->getName()
                    || ($property->isReadOnly()) || ! $property->isInitialized($object)) {
                    continue;
                }

                $props[$property->getName()] = $property->getValue($object);
            }

            $byClass[$ref->getName()] = $props;
        }

        $this->states[] = [$object, $byClass];
    }
}
