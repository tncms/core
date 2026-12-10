<?php

declare(strict_types=1);

namespace Tests\Support;

use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\SystemContext;

/**
 * Tests that set up plugins and themes call the
 * lifecycle services as a trusted operator command would (the console context,
 * which PHPUnit runs under). Authorization of user actors is covered by the
 * Security\B tests; this only makes the actor explicit.
 */
final class TrustedLifecycle
{
    public static function actor(): LifecycleActor
    {
        return LifecycleActor::system(SystemContext::console('phpunit'));
    }
}
