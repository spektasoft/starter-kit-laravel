<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Support\SecurityEvent;
use Filament\Resources\Pages\CreateRecord;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected function afterCreate(): void
    {
        /** @var User $record */
        $record = $this->getRecord();
        $actorId = SecurityEvent::actorId();
        foreach ($record->roles()->pluck('roles.id') as $roleId) {
            SecurityEvent::record('role.assign', 'success', $actorId, 'user', $record->id, SecurityEvent::identifier($roleId), $record->getConnection());
        }
    }
}
