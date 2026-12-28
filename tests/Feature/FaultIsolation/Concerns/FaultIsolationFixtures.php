<?php

declare(strict_types=1);

namespace Tests\Feature\FaultIsolation\Concerns;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Feature\Extensions\Concerns\PluginDependencyFixtures;
use ZipArchive;

/**
 * Synthetic extensions for the Fault Isolation acceptance tests (P01-C). Every plugin gets a
 * unique slug per test (loaded PHP classes cannot be unloaded), lives in an isolated temp
 * plugins root, and records what its code did in $GLOBALS['__fi'] so a test can prove that
 * no code ran.
 */
trait FaultIsolationFixtures
{
    use PluginDependencyFixtures;

    protected function uniqueSlug(string $prefix): string
    {
        return $prefix.'-'.strtolower(Str::random(8));
    }

    /**
     * A plugin whose providers record register/boot into $GLOBALS['__fi'][$slug].
     *
     * @param  array{version?: string, register_throws?: bool, boot_throws?: bool, providers?: int, missing_provider?: int, routes?: bool, requires?: array, migration?: string}  $o
     */
    protected function codePlugin(string $slug, array $o = []): string
    {
        $studly = Str::studly($slug);
        $count = $o['providers'] ?? 1;
        $providers = [];
        $files = [];

        for ($i = 1; $i <= $count; $i++) {
            $class = 'P'.$i.'Provider';
            $providers[] = 'Plugins\\'.$studly.'\\'.$class;

            if (($o['missing_provider'] ?? 0) === $i) {
                continue;
            }

            $register = ($o['register_throws'] ?? false) && $i === $count ? "throw new \\RuntimeException('register exploded secret-detail');" : '';
            $boot = ($o['boot_throws'] ?? false) && $i === $count ? "throw new \\RuntimeException('boot exploded secret-detail');" : '';
            $files['src/'.$class.'.php'] = <<<PHP
<?php

namespace Plugins\\{$studly};

final class {$class} extends \\Illuminate\\Support\\ServiceProvider
{
    public function register(): void
    {
        \$GLOBALS['__fi']['{$slug}'][] = 'register:{$i}';
        {$register}
    }

    public function boot(): void
    {
        \$GLOBALS['__fi']['{$slug}'][] = 'boot:{$i}';
        {$boot}
    }
}
PHP;
        }

        if ($o['routes'] ?? false) {
            $files['routes/web.php'] = "<?php\n\\Illuminate\\Support\\Facades\\Route::get('/{$slug}', fn () => 'live-{$slug}');\n";
        }

        if (isset($o['migration'])) {
            $table = str_replace('-', '_', $slug).'_'.$o['migration'];
            $files['database/migrations/2026_01_01_000000_create_'.$table.'.php'] = <<<PHP
<?php
use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;
return new class extends Migration {
    public function up(): void { Schema::create('{$table}', function (Blueprint \$t) { \$t->id(); }); }
    public function down(): void { Schema::dropIfExists('{$table}'); }
};
PHP;
        }

        return $this->writePlugin($slug, array_filter([
            'version' => $o['version'] ?? '1.0.0',
            'providers' => $providers,
            'requires' => $o['requires'] ?? null,
        ], static fn ($v): bool => $v !== null), $files);
    }

    /** @return list<string> */
    protected function ran(string $slug): array
    {
        return $GLOBALS['__fi'][$slug] ?? [];
    }

    protected function zipOfDirectory(string $dir, string $slug): string
    {
        $path = $this->fixtureRoot.DIRECTORY_SEPARATOR.$slug.'-'.Str::random(6).'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            $zip->addFile($file->getPathname(), $slug.'/'.$rel);
        }
        $zip->close();

        return $path;
    }

    /** Copy a plugin folder away so it can be removed and brought back later. */
    protected function stash(string $dir): string
    {
        $to = $this->fixtureRoot.DIRECTORY_SEPARATOR.'stash-'.Str::random(6);
        File::copyDirectory($dir, $to);

        return $to;
    }

    protected function actor(): \TheNguyen\CMS\Security\LifecycleActor
    {
        return \Tests\Support\TrustedLifecycle::actor();
    }

    protected function freshExtensions(): \TheNguyen\CMS\Services\ExtensionManager
    {
        settings()->clearCache();
        $extensions = app('cms.extension');
        $extensions->flushRegistry();

        return $extensions;
    }

    /** @return list<object> lifecycle journal rows for a target, oldest first */
    protected function journal(string $action, string $target): array
    {
        return \Illuminate\Support\Facades\DB::table('cms_security_events')
            ->where('action', $action)
            ->orderBy('id')
            ->get()
            ->filter(fn ($row): bool => (json_decode((string) $row->after_state, true)['target'] ?? null) === $target)
            ->values()
            ->all();
    }
}
