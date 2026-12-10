<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\RoleResource\Pages;

use App\Filament\Admin\Resources\RoleResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\Rbac\RoleDefinitionService;

class EditRole extends EditRecord
{
    protected static string $resource = RoleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->hidden(fn (Role $record): bool => $record->is_system)
                // Deletion through the role-definition authority.
                ->using(fn (Role $record): bool => RoleResource::throughAuthority(static function () use ($record): bool {
                    app(RoleDefinitionService::class)->delete($record, auth()->user());

                    return true;
                }, RoleResource::getUrl('edit', ['record' => $record]))),
        ];
    }

    /**
     * Inject the per-group permission checkbox state from the role's pivot.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return array_merge($data, RoleResource::fillStateFromRole($this->getRecord()));
    }

    /**
     * Attributes, permissions and the delegable flag
     * in one audited transaction through the role-definition authority.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Role $record */
        return RoleResource::throughAuthority(fn () => app(RoleDefinitionService::class)->update(
            $record,
            array_intersect_key($data, array_flip(['name', 'slug', 'description'])),
            RoleResource::selectedSlugsFromState($this->data),
            RoleResource::delegableFromState($this->data),
            auth()->user(),
            RoleResource::registrationEligibleFromState($this->data),
        ), RoleResource::getUrl('edit', ['record' => $record]));
    }
}
