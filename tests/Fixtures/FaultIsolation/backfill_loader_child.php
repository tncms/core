<?php

declare(strict_types=1);

/*
 * WP-B-FINALIZATION-R1 (RF-1) child process. Emulates the previous release's updater process with an
 * AUTHORITATIVE Composer classmap that does not list the classes new in this release, then loads the
 * backfill migration file and reports whether the two new classes are declared and from which file.
 *
 * usage: php backfill_loader_child.php <project root> <normal|authoritative|preloaded> <times>
 *            [require|filesystem] [migration file]
 *   filesystem: load it as Laravel's Migrator does (Illuminate\Filesystem\Filesystem::getRequire)
 *   migration file: default the real one; a copy elsewhere is used for the failure cases
 */

[$_, $root, $mode, $times] = $argv;
$via = $argv[4] ?? 'require';
$migration = $argv[5] ?? $root.'/packages/thenguyen/cms-core/database/migrations/2026_12_20_000001_backfill_extension_activation_records.php';
$composer = require $root.'/vendor/autoload.php';
$targets = ['TheNguyen\CMS\FaultIsolation\ActivationRecord', 'TheNguyen\CMS\FaultIsolation\ActivationRecordBackfill'];

// Classes the previous release's classmap always lists, loaded before the loader is swapped.
class_exists(Illuminate\Database\Migrations\Migration::class);
class_exists(Illuminate\Filesystem\Filesystem::class);

if ($mode === 'authoritative') {
    $map = $composer->getClassMap();
    foreach ($targets as $class) {
        unset($map[$class]);
    }
    $previous = new Composer\Autoload\ClassLoader($root.'/vendor');
    $previous->addClassMap($map);
    $previous->setClassMapAuthoritative(true);
    $composer->unregister();
    $previous->register(true);
    foreach ($targets as $class) {
        echo 'precondition ', $class, ' loadable=', var_export(class_exists($class), true), PHP_EOL;
    }
} elseif ($mode === 'preloaded') {
    foreach ($targets as $class) {
        class_exists($class); // already declared before the migration runs
    }
}

try {
    for ($i = 0; $i < (int) $times; $i++) {
        $instance = $via === 'filesystem' ? (new Illuminate\Filesystem\Filesystem)->getRequire($migration) : require $migration;
    }
    echo 'migration ', is_object($instance) ? get_parent_class($instance) : 'none', PHP_EOL;
} catch (Throwable $e) {
    echo 'error ', get_class($e), ': ', $e->getMessage(), PHP_EOL;
}

foreach ($targets as $class) {
    $declared = class_exists($class, false);
    echo 'declared ', $class, '=', var_export($declared, true), ' file=', $declared ? str_replace('\\', '/', (string) (new ReflectionClass($class))->getFileName()) : '-', PHP_EOL;
}
