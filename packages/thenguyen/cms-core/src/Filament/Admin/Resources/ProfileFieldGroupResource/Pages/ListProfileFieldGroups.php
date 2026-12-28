<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Filament\Admin\Resources\ProfileFieldGroupResource\Pages;

use Filament\Resources\Pages\ListRecords;
use TheNguyen\CMS\Filament\Admin\Resources\ProfileFieldGroupResource;
use TheNguyen\CMS\Filament\Admin\Support\ResourcePageLinkActions;

class ListProfileFieldGroups extends ListRecords
{
    protected static string $resource = ProfileFieldGroupResource::class;

    protected function getHeaderActions(): array
    {
        return [ResourcePageLinkActions::create(static::getResource())];
    }
}
