<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\TaxonomyResource\Pages;

use App\Filament\Admin\Resources\TaxonomyResource;
use Filament\Resources\Pages\ListRecords;
use TheNguyen\CMS\Filament\Admin\Support\ResourcePageLinkActions;

class ListTaxonomies extends ListRecords
{
    protected static string $resource = TaxonomyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ResourcePageLinkActions::create(static::getResource(), tn_trans('Add New Taxonomy')),
        ];
    }
}
