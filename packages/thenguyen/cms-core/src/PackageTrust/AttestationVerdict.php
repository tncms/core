<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/** Internal result of {@see AttestationVerifier::classify()}: a reason code plus the resolved signer. */
final class AttestationVerdict
{
    /** @param array<string, mixed>|null $attestation */
    public function __construct(
        public readonly string $reason,
        public readonly ?string $kid = null,
        public readonly ?string $role = null,
        public readonly ?string $vendor = null,
        public readonly ?array $attestation = null,
    ) {}

    public function classification(): TrustClassification
    {
        return TrustClassification::fromReason($this->reason);
    }
}
