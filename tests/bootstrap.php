<?php

declare(strict_types=1);

/*
 * One PHPUnit run per worktree and per database.
 *
 * Two overlapping runs once shared a worktree's compiled views and, separately, a fixed server schema,
 * and corrupted each other's results. Each run now holds, for its whole lifetime, an exclusive
 * lock on this worktree and one on the database its tests resolve to (see Tests\Support\PhpunitRunLock).
 * A second run is refused with exit 2 before any test starts. The OS releases the locks when the run's
 * process ends, so a killed run never blocks the next one; a suspended run still holds them.
 */

require __DIR__.'/../vendor/autoload.php';

$connection = Tests\Support\PhpunitRunLock::acquire(dirname(__DIR__));

// The main connection is SQLite or a declared, marker-proven disposable MySQL/MariaDB server; anything else is refused
// before the first test (tests/README.md).
if ($connection !== null) {
    Tests\Support\MainConnectionGuard::enforce($connection);
}

// Public/private test layouts: the private upgrade suite (tests/Feature/Upgrade, tools/distribution) ships only on the
// private line. Without it, the public Update tests that need a real upgrade package skip with the reason instead of
// failing to load (tests/README.md).
if (! trait_exists(Tests\Feature\Upgrade\BuildsUpgradeFixtures::class)) {
    class_alias(Tests\Support\PrivateUpgradeFixturesAbsent::class, 'Tests\Feature\Upgrade\BuildsUpgradeFixtures');
}
