<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * The identity a package must have: type (core|plugin|theme), slug, version
 * and, for a remote update, the feed channel. Generic Core data only; no
 * Marketplace catalogue, plan or entitlement concept.
 */
final class PackageIdentity
{
    public function __construct(
        public readonly string $type,
        public readonly string $slug,
        public readonly string $version,
        public readonly ?string $channel = null,
    ) {}

    public function matches(array $attestation): bool
    {
        return ($attestation['type'] ?? null) === $this->type
            && ($attestation['slug'] ?? null) === $this->slug
            && ($attestation['version'] ?? null) === $this->version;
    }

    /** @return array{type: string, slug: string, version: string} */
    public function toArray(): array
    {
        return ['type' => $this->type, 'slug' => $this->slug, 'version' => $this->version];
    }
}
