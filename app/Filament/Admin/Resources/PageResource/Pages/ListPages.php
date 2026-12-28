<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\PageResource\Pages;

use App\Filament\Admin\Resources\PageResource;
use Filament\Resources\Pages\ListRecords;
use TheNguyen\CMS\Filament\Admin\Support\ResourcePageLinkActions;

class ListPages extends ListRecords
{
    protected static string $resource = PageResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ResourcePageLinkActions::create(static::getResource(), tn_trans('Add New Page')),
        ];
    }
}
