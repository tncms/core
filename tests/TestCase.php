<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        // Process taint is process-local state; PHPUnit runs many applications in one process.
        \TheNguyen\CMS\FaultIsolation\ExtensionTaint::resetForTesting();
        \TheNguyen\CMS\FaultIsolation\CacheFingerprint::resetForTesting();
        // Tests boot as a normal-context process whatever files exist in the worktree; the recovery
        // harness opts in explicitly, and trigger/env detection is tested with real child processes.
        if (! \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::isForcedForTesting()) {
            \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::forceForTesting('none');
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        \TheNguyen\CMS\FaultIsolation\ExtensionTaint::resetForTesting();
        // The recovery mode is decided once per application boot; never leak a forced mode.
        \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::forceForTesting(null);
    }
}
