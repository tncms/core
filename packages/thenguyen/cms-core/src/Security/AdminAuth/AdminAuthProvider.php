<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\AdminAuth;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Supported extension contract (P09 G3, Gate 004): an admin authentication step contributed by a plugin, for example a
 * second factor. A plugin declares the implementing classes in plugin.json:
 *
 *     "admin_auth": { "providers": ["Plugins\\MyTwoFactor\\Auth\\TotpProvider"] }
 *
 * Core decides when the step runs and what it can do ({@see AdminAuthGate}). A provider can only demand that the
 * already-authenticated admin user completes its challenge; it cannot authenticate anyone, pick the user, change roles
 * or permissions, or skip Core authorization. Its challenge page calls {@see AdminAuthGate::complete()} after verifying
 * the factor, with a fingerprint of the factor used so Core refuses a replay.
 */
interface AdminAuthProvider
{
    /** Stable identifier within the plugin: ^[a-z0-9][a-z0-9-]{0,39}$. Core addresses it as "<plugin slug>:<key>". */
    public function key(): string;

    /** Lower runs first; ties are ordered by the full identifier. */
    public function priority(): int;

    /** Whether this user must complete the challenge before admin access. Throwing denies access (fail-closed). */
    public function requiresChallenge(Authenticatable $user): bool;

    /** Same-site path of the challenge page, outside the admin panel and /upgrade, e.g. "/two-factor/challenge". */
    public function challengePath(): string;
}
