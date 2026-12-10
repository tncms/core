<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * A trust document or package failed a package trust rule. `reason` is a stable,
 * path-free code;
 * the message never contains secrets, local paths or document bytes.
 */
final class TrustException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
