<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * The manual-install policy decision for one staged package.
 *
 * `result` is the untouched C-3 {@see PackageTrustResult} (null only in LEGACY,
 * where no trust decision is made). `reason` is the stable policy reason code.
 * `overridden` is true only for an UNSIGNED / UNKNOWN_SIGNER package a Super
 * Admin explicitly accepted for THIS attempt; it never changes the classification
 * and is never persisted as trust.
 */
final class ManualInstallDecision
{
    public function __construct(
        public readonly ManualInstallOutcome $outcome,
        public readonly PackageTrustMode $mode,
        public readonly string $reason,
        public readonly ?PackageTrustResult $result = null,
        public readonly bool $overridden = false,
        // Identity DECLARED by the package manifest (unverified; for display/logging only, never for trust).
        public readonly ?PackageIdentity $declared = null,
    ) {}

    public function withDeclared(?PackageIdentity $declared): self
    {
        return new self($this->outcome, $this->mode, $this->reason, $this->result, $this->overridden, $declared);
    }

    /** A DENY with a new policy reason, keeping the C-3 result and the declared identity. */
    public function denied(string $reason): self
    {
        return new self(ManualInstallOutcome::Deny, $this->mode, $reason, $this->result, false, $this->declared);
    }

    public function allowed(): bool
    {
        return $this->outcome === ManualInstallOutcome::Allow;
    }

    /** sha256 of the exact staged bytes the decision was made on (null in LEGACY). */
    public function sha256(): ?string
    {
        return $this->result?->sha256;
    }

    public function message(): string
    {
        return match ($this->reason) {
            'override_required' => 'This package is not signed by a trusted authority. A Super Admin may explicitly accept the risk for this one installation.',
            'override_requires_super_admin' => 'This package is not signed by a trusted authority. Only a Super Admin can accept it, for one installation.',
            'trusted_test_not_permitted' => 'TEST-signed packages are accepted only in TEST trust mode.',
            'package_changed_after_verification' => 'The package changed after it was verified. Nothing was installed.',
            'manifest_identity_mismatch' => 'The extracted manifest does not match the verified package identity. Nothing was installed.',
            default => $this->result?->message ?? 'The package was not accepted by the trust policy.',
        };
    }

    /** Safe, secret-free summary (no paths). */
    public function toArray(): array
    {
        return [
            'outcome' => $this->outcome->value,
            'mode' => $this->mode->value,
            'reason' => $this->reason,
            'overridden' => $this->overridden,
            'classification' => $this->result?->classification->value,
            'trust_reason' => $this->result?->reason,
            'sha256' => $this->result?->sha256,
            'size' => $this->result?->size,
            'identity' => $this->result?->identity?->toArray(),
            'declared' => $this->declared?->toArray(),
        ];
    }
}
