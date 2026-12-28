<?php

declare(strict_types=1);

namespace Tests\Feature\FaultIsolation;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Feature\PlatformSeams\Concerns\PlatformSeamFixtures;
use Tests\TestCase;
use TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed;
use TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionarySourceRegistry;

/**
 * Review R1 M1: the activation probe sees the running extension set (collisions, duplicate
 * registrations) and leaves no state behind in the activating process.
 */
final class ProbeIsolationTest extends TestCase
{
    use PlatformSeamFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app('cms.language')->create(['code' => 'vi', 'name' => 'Vietnamese', 'is_default' => true, 'is_active' => true, 'sort_order' => 1]);
        app('cms.language')->create(['code' => 'en', 'name' => 'English', 'is_default' => false, 'is_active' => true, 'sort_order' => 2]);
        $this->useSeamPluginsRoot();
        foreach ([RouteDictionarySourceRegistry::class, \TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionaryComposer::class, 'cms.localization.dictionary', 'cms.localized_routes'] as $id) {
            app()->forgetInstance($id);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownSeamThemes();
        parent::tearDown();
    }

    public function test_a_plugin_whose_route_segment_collides_with_an_active_plugin_is_refused_at_activation(): void
    {
        $a = 'col-a-'.strtolower(Str::random(5));
        $b = 'col-b-'.strtolower(Str::random(5));
        $this->writeSeamPlugin($a, ['key-'.$a => ['en' => 'shared-seg']]);
        $this->writeSeamPlugin($b, ['key-'.$b => ['en' => 'shared-seg']]);
        $this->bootSeamPlugins($a); // A is active and running (its source composed)

        $result = app('cms.plugin_lifecycle')->activate($b, \Tests\Support\TrustedLifecycle::actor());

        $this->assertFalse($result->success, 'a colliding plugin must not be activated');
        $this->assertStringContainsString('conflicts with the running extensions', (string) $result->error);
        $this->assertFalse(app('cms.extension')->isPluginActiveCommitted($b));
        $this->assertFalse(app(RouteDictionarySourceRegistry::class)->isRefused('plugin:'.$a), 'the running plugin is not harmed');
    }

    private function writeStatefulPlugin(string $slug, string $searchKey): void
    {
        $studly = Str::studly($slug);
        $dir = config('cms.paths.plugins').DIRECTORY_SEPARATOR.$slug;
        File::ensureDirectoryExists($dir.'/src');
        File::ensureDirectoryExists($dir.'/routes');
        File::put($dir.'/plugin.json', (string) json_encode(['name' => $slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 't', 'providers' => ["Plugins\\{$studly}\\{$studly}ServiceProvider"]]));
        File::put($dir.'/routes/web.php', "<?php\n\\Illuminate\\Support\\Facades\\Route::get('/{$slug}-route', fn () => 'x')->name('{$slug}.route');\n");
        File::put($dir."/src/{$studly}ServiceProvider.php", <<<PHP
<?php
namespace Plugins\\{$studly};

final class {$studly}ServiceProvider extends \\Illuminate\\Support\\ServiceProvider
{
    public function register(): void
    {
        \$this->app->bind('{$slug}.binding', fn () => 'bound');
        config(['{$slug}.flag' => true]);
    }

    public function boot(): void
    {
        \\Illuminate\\Support\\Facades\\Event::listen('{$slug}.event', fn () => null);
        \\Illuminate\\Support\\Facades\\Route::get('/{$slug}-boot', fn () => 'x')->name('{$slug}.boot');
        \$this->loadViewsFrom(__DIR__, '{$slug}ns');
        \$this->loadMigrationsFrom(__DIR__.'/migrations-{$slug}');
        \Filament\Support\Facades\FilamentView::registerRenderHook('{$slug}.hook', fn () => 'x');
        \$this->app->make(\\App\\Search\\SearchRegistry::class)->register(new SearchFixture('{$searchKey}'));
    }
}
PHP);
        File::put($dir.'/src/SearchFixture.php', <<<PHP
<?php
namespace Plugins\\{$studly};

final class SearchFixture implements \\App\\Search\\Contracts\\SearchProvider
{
    public function __construct(private string \$key) {}
    public function key(): string { return \$this->key; }
    public function definitions(): array { return [new Definition(\$this->key.'-type')]; }
    public function search(\\App\\Search\\SearchQuery \$query): array { return []; }
}
PHP);
        File::put($dir.'/src/Definition.php', <<<PHP
<?php
namespace Plugins\\{$studly};

final class Definition implements \\App\\Search\\Contracts\\SearchableEntityDefinition
{
    public function __construct(private string \$type) {}
    public function type(): string { return \$this->type; }
    public function label(): string { return 'Fixture'; }
    public function modelClass(): string { return \\App\\Models\\User::class; }
    public function searchableFields(): array { return ['name']; }
    public function supportsLocales(): bool { return false; }
    public function visibilityRules(): array { return ['published', 'public', 'non-deleted']; }
    public function resolveTitle(object \$entity, string \$locale): string { return 'x'; }
    public function resolveUrl(object \$entity, string \$locale): ?string { return null; }
}
PHP);
        app('cms.extension')->flushRegistry();
    }

    public function test_a_successful_probe_leaves_no_state_behind_and_reactivation_in_the_same_process_works(): void
    {
        $slug = 'leak-'.strtolower(Str::random(5));
        $key = 'leak'.strtolower(Str::random(5));
        $this->writeStatefulPlugin($slug, $key);
        app('migrator'); // resolved, as in an admin request that ran migrations
        \Filament\Support\Facades\FilamentView::hasRenderHook('warm');
        $search = app(\App\Search\SearchRegistry::class);
        $routes = count(app('router')->getRoutes()->getRoutes());

        $this->assertTrue(app('cms.plugin_lifecycle')->activate($slug, \Tests\Support\TrustedLifecycle::actor())->success);

        $this->assertFalse(app()->bound($slug.'.binding'), 'binding');
        $this->assertNull(config($slug.'.flag'), 'config');
        $this->assertFalse(app('events')->hasListeners($slug.'.event'), 'event listener');
        $this->assertSame($routes, count(app('router')->getRoutes()->getRoutes()), 'routes');
        $this->assertArrayNotHasKey($slug.'ns', app('view')->getFinder()->getHints(), 'view namespace');
        $this->assertSame($search, app(\App\Search\SearchRegistry::class), 'live search registry kept');
        $this->assertNull($search->providerFor($key.'-type'), 'search provider');
        $this->assertFalse(\Filament\Support\Facades\FilamentView::hasRenderHook($slug.'.hook'), 'Filament render hook');
        $this->assertSame([], array_filter(app('migrator')->paths(), static fn (string $p): bool => str_contains($p, 'migrations-'.$slug)), 'migrator path');

        // Deactivate + activate again in the same process: no duplicate-key failure.
        $this->assertTrue(app('cms.plugin_lifecycle')->deactivate($slug, \Tests\Support\TrustedLifecycle::actor()));
        $this->assertTrue(app('cms.plugin_lifecycle')->activate($slug, \Tests\Support\TrustedLifecycle::actor())->success);
    }

    public function test_a_duplicate_search_key_against_the_running_set_is_refused_and_isolated(): void
    {
        $slug = 'dup-'.strtolower(Str::random(5));
        $key = 'dup'.strtolower(Str::random(5));
        $this->writeStatefulPlugin($slug, $key);
        // An active extension already serves this search key in the running process.
        $running = new class($key) implements \App\Search\Contracts\SearchProvider
        {
            public function __construct(private string $key) {}

            public function key(): string
            {
                return $this->key;
            }

            public function definitions(): array
            {
                return [new class implements \App\Search\Contracts\SearchableEntityDefinition
                {
                    public function type(): string
                    {
                        return 'running-type';
                    }

                    public function label(): string
                    {
                        return 'R';
                    }

                    public function modelClass(): string
                    {
                        return \App\Models\User::class;
                    }

                    public function searchableFields(): array
                    {
                        return ['name'];
                    }

                    public function supportsLocales(): bool
                    {
                        return false;
                    }

                    public function visibilityRules(): array
                    {
                        return ['published', 'public', 'non-deleted'];
                    }

                    public function resolveTitle(object $entity, string $locale): string
                    {
                        return 'r';
                    }

                    public function resolveUrl(object $entity, string $locale): ?string
                    {
                        return null;
                    }
                }];
            }

            public function search(\App\Search\SearchQuery $query): array
            {
                return [];
            }
        };
        app(\App\Search\SearchRegistry::class)->register($running);

        try {
            app('cms.plugin_lifecycle')->activate($slug, \Tests\Support\TrustedLifecycle::actor());
            $this->fail('a duplicate registration with the running set must fail the probe');
        } catch (ExtensionBootstrapFailed $e) {
            $this->assertSame('boot_probe', $e->stage);
        }

        $this->assertFalse(app('cms.extension')->isPluginActiveCommitted($slug));
        $this->assertSame($running, app(\App\Search\SearchRegistry::class)->providers()[$key] ?? null, 'running entry untouched');
    }
}
