<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\AdminAuth;

use RuntimeException;

/** A refused admin-authentication completion. The reason is a fixed code, safe to show; it carries no user data. */
final class AdminAuthException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Admin authentication step refused: '.$reason);
    }
}
