<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Support\SecurityEvent;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    /** @var list<string> */
    private array $previousRoleIds = [];

    protected function beforeValidate(): void
    {
        /** @var User $record */
        $record = $this->getRecord();
        $this->previousRoleIds = $this->roleIds($record);
    }

    protected function afterSave(): void
    {
        /** @var User $record */
        $record = $this->getRecord();
        $roleIds = $this->roleIds($record);
        $actorId = SecurityEvent::actorId();

        foreach (array_diff($roleIds, $this->previousRoleIds) as $roleId) {
            SecurityEvent::record('role.assign', 'success', $actorId, 'user', $record->id, $roleId, $record->getConnection());
        }

        foreach (array_diff($this->previousRoleIds, $roleIds) as $roleId) {
            SecurityEvent::record('role.remove', 'success', $actorId, 'user', $record->id, $roleId, $record->getConnection());
        }
    }

    /** @return list<string> */
    private function roleIds(User $user): array
    {
        $ids = [];
        foreach ($user->roles()->pluck('roles.id') as $value) {
            $id = SecurityEvent::identifier($value);
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var User $record */
        $record->fill($data)->saveWithPasswordRevocation();

        return $record;
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
