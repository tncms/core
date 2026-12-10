<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * The C-3 verdict for one package file. Immutable, secret-free, path-free.
 *
 * Two questions are answered separately and must never be conflated:
 *   - classification/reason: is this exact byte string an authentic, in-scope,
 *     non-revoked release of the attested identity? (signature validity)
 *   - automaticUpdateAllowed: may a future executor apply it WITHOUT a human,
 *     right now? (freshness, rollback, downgrade; remote context only)
 * Expired metadata produces warnings and blocks automatic update; it never
 * turns a valid signature invalid.
 */
final class PackageTrustResult
{
    /** @param list<string> $warnings */
    public function __construct(
        public readonly TrustClassification $classification,
        public readonly string $reason,
        public readonly string $message,
        public readonly ?string $sha256 = null,
        public readonly ?int $size = null,
        public readonly array $warnings = [],
        public readonly bool $automaticUpdateAllowed = false,
        public readonly ?string $signerKid = null,
        public readonly ?string $signerRole = null,
        public readonly ?string $vendor = null,
        public readonly ?int $rootSequence = null,
        public readonly ?string $rootEnvironment = null,
        public readonly ?PackageIdentity $identity = null,
    ) {}

    public function isTrusted(): bool
    {
        return $this->classification->isTrusted();
    }

    /** @return array<string, mixed> log-safe summary (no paths, no document bytes, no secrets) */
    public function toArray(): array
    {
        return [
            'classification' => $this->classification->value,
            'reason' => $this->reason,
            'message' => $this->message,
            'sha256' => $this->sha256,
            'size' => $this->size,
            'warnings' => $this->warnings,
            'automatic_update_allowed' => $this->automaticUpdateAllowed,
            'signer_kid' => $this->signerKid,
            'signer_role' => $this->signerRole,
            'vendor' => $this->vendor,
            'root_sequence' => $this->rootSequence,
            'root_environment' => $this->rootEnvironment,
            'identity' => $this->identity?->toArray(),
        ];
    }
}
