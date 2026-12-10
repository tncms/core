<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\UserResource\Pages;

use App\Filament\Admin\Resources\UserResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityService;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    /**
     * The role set is authorized (protected roles, delegation)
     * BEFORE the account row is created, and account + roles + audit are written in
     * one serialized transaction by the identity authority.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $roleIds = (array) ($data['roles'] ?? []);
        unset($data['roles']);

        return UserResource::throughAuthority(
            fn (): Model => app(PrivilegedIdentityService::class)->createAccount(fn (): Model => parent::handleRecordCreation($data), $roleIds, auth()->user()),
            UserResource::getUrl('create'),
        );
    }
}
