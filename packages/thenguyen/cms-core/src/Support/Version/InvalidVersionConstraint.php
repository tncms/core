<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Support\Version;

use InvalidArgumentException;

/**
 * A version or version constraint outside the supported grammar. Callers that
 * make compatibility decisions treat it as UNSATISFIED (fail closed).
 */
final class InvalidVersionConstraint extends InvalidArgumentException
{
    public static function for(string $value, string $reason = 'unsupported constraint'): self
    {
        return new self(sprintf('"%s" is not a valid version constraint (%s).', mb_substr($value, 0, 80), $reason));
    }
}
