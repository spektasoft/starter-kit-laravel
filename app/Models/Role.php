<?php

namespace App\Models;

use App\Support\SecurityEvent;
use BackedEnum;
use Database\Factories\RoleFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Collection;
use Spatie\Permission\Contracts\Permission as SpatiePermission;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * @method static RoleFactory factory(...$parameters)
 */
class Role extends SpatieRole
{
    /** @use HasFactory<RoleFactory> */
    use HasFactory;

    use HasUlids;

    /** @param string|int|array<array-key, mixed>|SpatiePermission|Collection<array-key, mixed>|BackedEnum ...$permissions */
    public function syncPermissions(...$permissions): static
    {
        $before = $this->permissions()->get()->map(fn ($permission) => SecurityEvent::identifier($permission->getKey()))->all();
        parent::syncPermissions(...$permissions);
        $after = $this->permissions()->get()->map(fn ($permission) => SecurityEvent::identifier($permission->getKey()))->all();
        $actorId = SecurityEvent::actorId();
        $roleId = SecurityEvent::identifier($this->getKey());
        $connection = $this->getConnection();

        foreach (array_diff($after, $before) as $permissionId) {
            SecurityEvent::record('role.permission.assign', 'success', $actorId, 'role', $roleId, $permissionId, $connection);
        }
        foreach (array_diff($before, $after) as $permissionId) {
            SecurityEvent::record('role.permission.remove', 'success', $actorId, 'role', $roleId, $permissionId, $connection);
        }

        return $this;
    }

    public function isReferenced(): bool
    {
        if ($this->users()->exists()) {
            return true;
        }

        return false;
    }
}
