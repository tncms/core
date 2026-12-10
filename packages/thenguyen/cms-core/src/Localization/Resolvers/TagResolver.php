<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Localization\Resolvers;

/** The built-in Tag localized-resource resolver. */
final class TagResolver extends AbstractTermResolver
{
    protected function type(): string
    {
        return 'tag';
    }
}
