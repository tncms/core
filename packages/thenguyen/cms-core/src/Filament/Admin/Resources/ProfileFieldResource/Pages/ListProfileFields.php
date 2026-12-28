<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Filament\Admin\Resources\ProfileFieldResource\Pages;

use Filament\Resources\Pages\ListRecords;
use TheNguyen\CMS\Filament\Admin\Resources\ProfileFieldResource;
use TheNguyen\CMS\Filament\Admin\Support\ResourcePageLinkActions;

class ListProfileFields extends ListRecords
{
    protected static string $resource = ProfileFieldResource::class;

    protected function getHeaderActions(): array
    {
        return [ResourcePageLinkActions::create(static::getResource())];
    }
}
