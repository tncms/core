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

Tests\Support\PhpunitRunLock::acquire(dirname(__DIR__));
