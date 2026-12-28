<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\CategoryResource\Pages;

use App\Filament\Admin\Resources\CategoryResource;
use Filament\Resources\Pages\ListRecords;
use TheNguyen\CMS\Filament\Admin\Support\ResourcePageLinkActions;

class ListCategories extends ListRecords
{
    protected static string $resource = CategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ResourcePageLinkActions::create(static::getResource(), tn_trans('Add New Category')),
        ];
    }
}
