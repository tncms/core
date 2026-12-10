<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\RoleResource\Pages;

use App\Filament\Admin\Resources\RoleResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use TheNguyen\CMS\Security\Rbac\RoleDefinitionService;

class CreateRole extends CreateRecord
{
    protected static string $resource = RoleResource::class;

    /**
     * The role, its permissions and the delegable
     * flag are written in one audited transaction by the role-definition authority.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        return RoleResource::throughAuthority(fn () => app(RoleDefinitionService::class)->create(
            ['name' => (string) $data['name'], 'slug' => (string) $data['slug'], 'description' => $data['description'] ?? null],
            RoleResource::selectedSlugsFromState($this->data),
            RoleResource::delegableFromState($this->data),
            auth()->user(),
            RoleResource::registrationEligibleFromState($this->data),
        ), RoleResource::getUrl('create'));
    }
}
