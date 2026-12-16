<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Services;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use TheNguyen\CMS\Support\Plugin;
use TheNguyen\CMS\Support\PluginInstallationResult;

/**
 * Installs and inspects a plugin's own database.
 *
 * A plugin ships its schema as migrations (and, optionally, seeders) under its
 * own directory. This manager discovers those, runs the pending ones against the
 * shared migration repository (so activation actually creates the plugin's
 * tables), and reports whether the plugin is fully installed. It never rolls
 * anything back — see {@see PluginLifecycleManager} for the activation policy.
 *
 * Discovery honors the manifest `database` block:
 *   { "database": { "migrations": "database/migrations", "seeders": "database/seeders" } }
 * falling back to the conventional `database/migrations` + `database/seeders`.
 *
 * Idempotent: migrations already recorded in the repository are never rerun
 * (Laravel's migrator tracks them by file name), so re-activation is a no-op.
 */
class PluginDatabaseManager
{
    public function __construct(private readonly Migrator $migrator) {}

    /**
     * Whether the plugin declares any migrations at all (a plugin with no
     * database installs trivially).
     */
    public function hasMigrations(Plugin $plugin): bool
    {
        return $plugin->databaseMigrationPaths() !== [];
    }

    /**
     * Install the plugin's database: run pending migrations, then seeders, then
     * verify nothing is left pending. Never throws — a failure is captured as a
     * {@see PluginInstallationResult} with a readable message (raw exception
     * logged). Order mirrors the lifecycle contract: migrate → seed → verify.
     */
    public function install(Plugin $plugin): PluginInstallationResult
    {
        // Migrations, seeders and the verification run as one maintenance operation.
        try {
            ExtensionInstallTransaction::enterMigrationRun();
        } catch (\Throwable $e) {
            return PluginInstallationResult::failure($this->friendly($e));
        }

        try {
            return $this->installLocked($plugin);
        } finally {
            ExtensionInstallTransaction::leaveMigrationRun();
        }
    }

    private function installLocked(Plugin $plugin): PluginInstallationResult
    {
        try {
            $migrations = $this->runMigrations($plugin);
        } catch (\Throwable $e) {
            Log::error('TN CMS: plugin "'.$plugin->slug.'" migration failed: '.$e->getMessage(), ['exception' => $e]);

            return PluginInstallationResult::failure($this->friendly($e));
        }

        try {
            $seeders = $this->runSeeders($plugin);
        } catch (\Throwable $e) {
            Log::error('TN CMS: plugin "'.$plugin->slug.'" seeding failed: '.$e->getMessage(), ['exception' => $e]);

            return PluginInstallationResult::failure($this->friendly($e), $migrations);
        }

        if ($this->pendingMigrations($plugin) !== []) {
            return PluginInstallationResult::failure(
                'Some plugin migrations did not complete. The plugin database is incomplete.',
                $migrations,
            );
        }

        return PluginInstallationResult::success($migrations, $seeders);
    }

    /**
     * Run the plugin's pending migrations and return the migration names that
     * were executed (empty when everything was already applied — idempotent).
     *
     * @return array<int, string>
     */
    public function runMigrations(Plugin $plugin): array
    {
        $paths = $plugin->databaseMigrationPaths();

        if ($paths === []) {
            return [];
        }

        // Never beside an operator migrate* command (or another installation).
        ExtensionInstallTransaction::enterMigrationRun();

        try {
            if (! $this->migrator->repositoryExists()) {
                $this->migrator->getRepository()->createRepository();
            }

            // Migrator::run only runs migrations not yet in the repository, so this is
            // safe to call repeatedly.
            return array_values($this->migrator->run($paths));
        } finally {
            ExtensionInstallTransaction::leaveMigrationRun();
        }
    }

    /**
     * After the plugin's own uninstaller purged its data: forget the plugin's applied
     * migrations so a reinstall creates its schema again. Only the exact names of the
     * plugin's own migration files are removed from the migration repository; a name
     * that Core or another plugin on disk also ships is kept, since the repository
     * cannot tell whose record it is. No table or data row is touched. The caller
     * holds the migration-run lock.
     *
     * @param  array<int, Plugin>  $others  the other plugins on disk
     * @return array{forgotten: list<string>, kept: list<string>}
     */
    public function forgetPurgedMigrations(Plugin $plugin, array $others): array
    {
        $own = array_keys($this->migrator->getMigrationFiles($plugin->databaseMigrationPaths()));

        if ($own === [] || ! $this->migrator->repositoryExists()) {
            return ['forgotten' => [], 'kept' => []];
        }

        $real = realpath($plugin->path);
        if ($real === false) {
            return ['forgotten' => [], 'kept' => []];
        }

        $root = strtolower($real).DIRECTORY_SEPARATOR;
        $elsewhere = array_filter(
            [database_path('migrations'), ...$this->migrator->paths()],
            static fn (string $path): bool => ! str_starts_with(strtolower((string) realpath($path)).DIRECTORY_SEPARATOR, $root),
        );
        foreach ($others as $other) {
            if ($other->slug !== $plugin->slug) {
                array_push($elsewhere, ...$other->databaseMigrationPaths());
            }
        }

        // Compared without case: MySQL/MariaDB's default collation would let a delete match a case variant.
        $shared = array_flip(array_map('strtolower', array_keys($this->migrator->getMigrationFiles($elsewhere))));
        $repository = $this->migrator->getRepository();
        $ran = $repository->getRan();
        $ranCount = array_count_values(array_map('strtolower', $ran));
        $mine = array_values(array_intersect($own, $ran));
        $forget = array_values(array_filter($mine, static fn (string $name): bool => ! isset($shared[strtolower($name)]) && $ranCount[strtolower($name)] === 1));

        $connection = DB::connection($this->migrator->getConnection());
        // Resolved like Laravel's MigrationServiceProvider: `database.migrations` is a table name or ['table' => ...].
        $configured = config('database.migrations');
        $table = (string) ((is_array($configured) ? ($configured['table'] ?? null) : $configured) ?: 'migrations');
        $forgotten = [];
        $connection->transaction(static function () use ($forget, $repository, $connection, $table, &$forgotten): void {
            $forgotten = [];
            foreach ($forget as $name) {
                // The database decides what `migration = ?` matches (accent- or pad-insensitive collations): only an exact, sole match is deleted.
                // Locked (MySQL/MariaDB next-key locks), so no equal row can be inserted between this check and the delete.
                if ($connection->table($table)->where('migration', $name)->lockForUpdate()->pluck('migration')->all() === [$name]) {
                    $repository->delete((object) ['migration' => $name]);
                    $forgotten[] = $name;
                }
            }
        });

        return ['forgotten' => $forgotten, 'kept' => array_values(array_diff($mine, $forgotten))];
    }

    /**
     * Run the plugin's seeders (if any) and return the seeder classes executed.
     * Seeders are discovered from the seeder directories; each file is loaded and
     * its Seeder subclass resolved through the container and invoked.
     *
     * @return array<int, string>
     */
    public function runSeeders(Plugin $plugin): array
    {
        $ran = [];

        foreach ($plugin->databaseSeederPaths() as $dir) {
            foreach ($this->seederFiles($dir) as $file) {
                $class = $this->resolveSeederClass($file);

                if ($class === null) {
                    continue;
                }

                $seeder = app($class);
                app()->call([$seeder, 'run']);
                $ran[] = $class;
            }
        }

        return $ran;
    }

    /**
     * Whether the plugin's database is fully installed (no pending migrations).
     */
    public function verify(Plugin $plugin): bool
    {
        return $this->pendingMigrations($plugin) === [];
    }

    /**
     * Migration names discovered for the plugin that have not yet been run.
     *
     * @return array<int, string>
     */
    public function pendingMigrations(Plugin $plugin): array
    {
        $paths = $plugin->databaseMigrationPaths();

        if ($paths === []) {
            return [];
        }

        $files = $this->migrator->getMigrationFiles($paths);

        if (! $this->migrator->repositoryExists()) {
            // Nothing has ever been recorded → everything is pending.
            return array_values(array_keys($files));
        }

        $ran = $this->migrator->getRepository()->getRan();

        return array_values(array_diff(array_keys($files), $ran));
    }

    /**
     * A machine-readable status snapshot for the plugin's database.
     *
     * @return array{has_migrations: bool, installed: bool, pending: array<int, string>}
     */
    public function status(Plugin $plugin): array
    {
        $pending = $this->pendingMigrations($plugin);

        return [
            'has_migrations' => $this->hasMigrations($plugin),
            'installed' => $pending === [],
            'pending' => $pending,
        ];
    }

    /**
     * PHP files inside a seeder directory (non-recursive).
     *
     * @return array<int, string>
     */
    private function seederFiles(string $dir): array
    {
        $files = glob($dir.DIRECTORY_SEPARATOR.'*.php');

        return $files === false ? [] : $files;
    }

    /**
     * Load a seeder file and resolve the Seeder subclass it declares. Falls back
     * to the filename-as-classname convention when the file was already loaded.
     */
    private function resolveSeederClass(string $file): ?string
    {
        $before = get_declared_classes();

        require_once $file;

        foreach (array_reverse(array_diff(get_declared_classes(), $before)) as $class) {
            if (is_subclass_of($class, Seeder::class)) {
                return $class;
            }
        }

        // require_once was a no-op (already loaded, e.g. by the plugin autoloader):
        // infer the class from the file's declared namespace + file name, then
        // the legacy un-namespaced file-name convention.
        $name = pathinfo($file, PATHINFO_FILENAME);
        $namespace = $this->declaredNamespace($file);

        foreach (array_filter([$namespace !== '' ? $namespace.'\\'.$name : null, $name]) as $guess) {
            if (class_exists($guess, false) && is_subclass_of($guess, Seeder::class)) {
                return $guess;
            }
        }

        return null;
    }

    /** The namespace declared by a PHP file ('' when none), read with the tokenizer. */
    private function declaredNamespace(string $file): string
    {
        $source = @file_get_contents($file);

        if (! is_string($source)) {
            return '';
        }

        $tokens = token_get_all($source);

        foreach ($tokens as $i => $token) {
            if (! is_array($token) || $token[0] !== T_NAMESPACE) {
                continue;
            }

            $name = '';

            for ($j = $i + 1, $n = count($tokens); $j < $n; $j++) {
                $part = $tokens[$j];

                if (is_array($part) && in_array($part[0], [T_NAME_QUALIFIED, T_STRING, T_NS_SEPARATOR], true)) {
                    $name .= $part[1];
                } elseif (! is_array($part) || $part[0] !== T_WHITESPACE) {
                    break;
                }
            }

            return trim($name, '\\');
        }

        return '';
    }

    /**
     * A short, user-facing reason from an installation exception. The full
     * exception (with any SQL) is logged separately; this stays friendly.
     */
    private function friendly(\Throwable $e): string
    {
        $message = trim($e->getMessage());

        if ($message === '') {
            return 'The plugin database could not be installed.';
        }

        // Keep it to a single, readable line.
        $firstLine = strtok($message, "\n");

        return $firstLine === false ? 'The plugin database could not be installed.' : $firstLine;
    }
}
