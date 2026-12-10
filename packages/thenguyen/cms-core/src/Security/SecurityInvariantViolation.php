<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security;

use RuntimeException;

/**
 * A protected mutation was refused because it would break a security invariant or
 * the actor lacks the required authority. {@see reasonCode()} is a stable,
 * non-sensitive identifier recorded in the audit trail.
 */
class SecurityInvariantViolation extends RuntimeException
{
    public function __construct(
        private readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    /** @var array<string, mixed>|null denial to audit once the transaction has rolled back */
    private ?array $pendingDenial = null;

    public function reasonCode(): string
    {
        return $this->reasonCode;
    }

    /**
     * @param  array<string, mixed>  $denial
     */
    public function withPendingDenial(array $denial): static
    {
        $this->pendingDenial = $denial;

        return $this;
    }

    /**
     * Returns the pending denial once (later calls return null), so it is
     * recorded exactly once, after the rollback that discarded the mutation.
     *
     * @return array<string, mixed>|null
     */
    public function takePendingDenial(): ?array
    {
        $denial = $this->pendingDenial;
        $this->pendingDenial = null;

        return $denial;
    }
}
