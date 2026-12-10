<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions\Concerns;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Isolated plugin roots for dependency
 * and uninstall tests. Plugins are written to a per-test temp directory that
 * `cms.paths.plugins` points at; the real plugins/ and public/ are never touched.
 */
trait PluginDependencyFixtures
{
    protected string $pluginsRoot = '';

    protected string $fixtureRoot = '';

    protected function setUpPluginRoot(): void
    {
        $this->fixtureRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-pdu-'.bin2hex(random_bytes(6));
        $this->pluginsRoot = $this->fixtureRoot.DIRECTORY_SEPARATOR.'plugins';
        File::makeDirectory($this->pluginsRoot, 0o755, true, true);
        File::makeDirectory($this->fixtureRoot.DIRECTORY_SEPARATOR.'assets', 0o755, true, true);

        config([
            'cms.paths.plugins' => $this->pluginsRoot,
            'cms.paths.plugin_assets' => $this->fixtureRoot.DIRECTORY_SEPARATOR.'assets',
        ]);

        $this->forgetExtensionServices();
    }

    protected function tearDownPluginRoot(): void
    {
        if ($this->fixtureRoot !== '' && File::isDirectory($this->fixtureRoot)) {
            File::deleteDirectory($this->fixtureRoot);
        }
    }

    protected function forgetExtensionServices(): void
    {
        foreach (['cms.extension', 'cms.extension_installer', 'cms.plugin_lifecycle', 'cms.plugin_dependencies', 'cms.plugin_installation_guard'] as $id) {
            $this->app->forgetInstance($id);
        }
    }

    /**
     * Write a plugin folder. `$manifest` is merged over a valid minimal manifest;
     * pass `requires => null` style keys to remove nothing — use $raw to write
     * an arbitrary manifest body.
     *
     * @param  array<string, mixed>  $manifest
     * @param  array<string, string>  $files  relative path => contents
     */
    protected function writePlugin(string $slug, array $manifest = [], array $files = [], ?string $raw = null): string
    {
        $dir = $this->pluginsRoot.DIRECTORY_SEPARATOR.$slug;
        File::ensureDirectoryExists($dir);

        $body = $raw ?? json_encode(array_merge([
            'name' => Str::headline($slug),
            'slug' => $slug,
            'version' => '1.0.0',
            'author' => 'Fixture',
        ], $manifest), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        File::put($dir.DIRECTORY_SEPARATOR.'plugin.json', (string) $body);

        foreach ($files as $relative => $contents) {
            $path = $dir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
            File::ensureDirectoryExists(dirname($path));
            File::put($path, $contents);
        }

        app('cms.extension')->flushRegistry();

        return $dir;
    }

    /** Put plugins into the active registry directly (legacy / pre-A-1 state). */
    protected function forceActive(string ...$slugs): void
    {
        // `extensions.*` is system-owned; seed it as .41.1 tests do.
        \Tests\Support\ProtectedSettingsFixture::set('extensions.active_plugins', array_values($slugs), 'array', ['autoload' => true, 'is_public' => false]);
        settings()->clearCache();
    }

    protected function studly(string $slug): string
    {
        return Str::studly($slug);
    }

    /**
     * A plugin uninstaller class source (implements the Core contract) that
     * records its calls in $GLOBALS['__pdu_uninstall'] and optionally throws.
     */
    protected function uninstallerSource(string $slug, bool $throws = false): string
    {
        $ns = 'Plugins\\'.$this->studly($slug);
        $throw = $throws ? "throw new \\RuntimeException('cleanup exploded');" : '';

        return <<<PHP
<?php

namespace {$ns};

use TheNguyen\\CMS\\Contracts\\PluginUninstaller;
use TheNguyen\\CMS\\Support\\Plugin;

final class Uninstaller implements PluginUninstaller
{
    public function uninstall(Plugin \$plugin, bool \$purgeData): void
    {
        \$GLOBALS['__pdu_uninstall'][] = [\$plugin->slug, \$purgeData];
        {$throw}
    }
}
PHP;
    }

    /** A provider class that records register() order in $GLOBALS['__pdu_boot']. */
    protected function providerSource(string $slug): string
    {
        $ns = 'Plugins\\'.$this->studly($slug);
        $class = $this->studly($slug).'ServiceProvider';

        return <<<PHP
<?php

namespace {$ns};

use Illuminate\\Support\\ServiceProvider;

final class {$class} extends ServiceProvider
{
    public function register(): void
    {
        \$GLOBALS['__pdu_boot'][] = '{$slug}';
    }
}
PHP;
    }

    /** Plugin with a recording provider. */
    protected function writeBootablePlugin(string $slug, array $manifest = []): string
    {
        $class = 'Plugins\\'.$this->studly($slug).'\\'.$this->studly($slug).'ServiceProvider';

        return $this->writePlugin(
            $slug,
            array_merge(['providers' => [$class]], $manifest),
            ['src/'.$this->studly($slug).'ServiceProvider.php' => $this->providerSource($slug)],
        );
    }
}
