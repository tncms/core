<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\RoleResource\Pages;

use App\Filament\Admin\Resources\RoleResource;
use Filament\Resources\Pages\ListRecords;
use TheNguyen\CMS\Filament\Admin\Support\ResourcePageLinkActions;

class ListRoles extends ListRecords
{
    protected static string $resource = RoleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ResourcePageLinkActions::create(static::getResource()),
        ];
    }
}
