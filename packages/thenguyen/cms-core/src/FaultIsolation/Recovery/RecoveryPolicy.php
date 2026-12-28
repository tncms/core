<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation\Recovery;

/**
 * Recovery credential and session parameters (owner decision NOD-3).
 *
 * PROVISIONAL — owner confirmation pending. Values are the contract's recommendation and sit
 * at or below the hard ceilings of OWNER-DECISION-CLOSURE §4 NOD-3, which are NOT adjustable
 * upward (K ≤ 10; kit ≤ 180 days; session ≤ 30 min absolute / 10 min idle; per-code failures
 * ≤ 5; per-IP ≤ 5 per 15 min; back-off ceiling ≤ 60 s). The owner may only lower them; the
 * unit test pins the ceilings.
 *
 * NOD-2 (option B, provisional): after a recovery instance in which a mutation committed,
 * termination ends the normal sessions and remember tokens of every admin-panel user.
 */
final class RecoveryPolicy
{
    public const KIT_SIZE = 3;

    public const KIT_LIFETIME_DAYS = 90;

    public const SESSION_ABSOLUTE_SECONDS = 1800;

    public const SESSION_IDLE_SECONDS = 600;

    public const PER_CODE_FAILURES = 5;

    public const PER_IP_ATTEMPTS = 5;

    public const PER_IP_WINDOW_SECONDS = 900;

    public const BACKOFF_WINDOW_SECONDS = 900;

    public const BACKOFF_CEILING_SECONDS = 60;

    /** R2-2: selector ≥ 64 random bits; secret ≥ 128 random bits. */
    public const SELECTOR_BYTES = 8;

    public const SECRET_BYTES = 16;

    /** NOD-2: 'B' = end admin-panel sessions after a mutating instance; 'A' = no automatic action. */
    public const NOD2_POLICY = 'B';

    /** Hard ceilings (contract); a value above one is refused by the unit test. */
    public const CEILINGS = [
        'KIT_SIZE' => 10,
        'KIT_LIFETIME_DAYS' => 180,
        'SESSION_ABSOLUTE_SECONDS' => 1800,
        'SESSION_IDLE_SECONDS' => 600,
        'PER_CODE_FAILURES' => 5,
        'PER_IP_ATTEMPTS' => 5,
        'BACKOFF_CEILING_SECONDS' => 60,
    ];
}
