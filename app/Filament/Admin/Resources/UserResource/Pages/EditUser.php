<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\UserResource\Pages;

use App\Filament\Admin\Resources\UserResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityService;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        // Route the edit-page delete through the Core user-deletion authority
        // so a vetoed deletion shows a safe notification
        // instead of a 500, exactly like the list-view delete.
        return [
            UserResource::configureDeleteAction(DeleteAction::make()),
        ];
    }

    /**
     * E-mail, password and roles are changed in one
     * serialized, audited transaction by the identity authority, which re-checks
     * the actor, the target's protection, delegation, recent
     * authentication and the last-Super-Admin rule inside it.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $roleIds = array_key_exists('roles', $data) ? (array) $data['roles'] : null;
        unset($data['roles']);

        return UserResource::throughAuthority(
            fn (): Model => app(PrivilegedIdentityService::class)->updateAccount($record, $data, $roleIds, auth()->user()),
            UserResource::getUrl('edit', ['record' => $record]),
        );
    }
}
