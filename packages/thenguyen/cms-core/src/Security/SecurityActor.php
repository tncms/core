<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Who performed (or attempted) a security-relevant operation, as recorded in the
 * audit trail. Immutable.
 */
final class SecurityActor
{
    public const USER = 'user';

    public const SYSTEM = 'system';

    public const GUEST = 'guest';

    private function __construct(
        public readonly string $kind,
        public readonly ?int $id,
        public readonly bool $wasSuper,
        public readonly ?string $label,
    ) {}

    public static function user(Authenticatable $user): self
    {
        $id = $user->getAuthIdentifier();

        return new self(
            self::USER,
            is_numeric($id) ? (int) $id : null,
            app('cms.permission')->isSuperAdmin($user),
            null,
        );
    }

    public static function system(SystemContext $context): self
    {
        return new self(self::SYSTEM, null, false, $context->purpose().':'.$context->label());
    }

    public static function guest(): self
    {
        return new self(self::GUEST, null, false, null);
    }

    public static function from(Authenticatable|SystemContext|null $actor): self
    {
        return match (true) {
            $actor instanceof SystemContext => self::system($actor),
            $actor instanceof Authenticatable => self::user($actor),
            default => self::guest(),
        };
    }
}
