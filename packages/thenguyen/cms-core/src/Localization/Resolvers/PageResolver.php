<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Localization\Resolvers;

/** The built-in Page localized-resource resolver. */
final class PageResolver extends AbstractContentResolver
{
    protected function type(): string
    {
        return 'page';
    }
}
