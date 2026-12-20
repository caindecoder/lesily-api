<?php

namespace Tests\Unit\Conventions\Fixtures\ModelPropertyBlocks;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Foundation\RolesPermissions\Entities\RolePermission;

/**
 * @property string $id
 * @property string $code
 * @property string $name
 * @property ?string $description
 * @property string $module
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Collection<int, RolePermission> $roleAssignments
 * @property-read int<0, max> $role_assignments_count
 */
class CountOfATwoWordRelation extends Model
{
    use HasUuids;

    protected $table = 'permissions';

    /**
     * @return HasMany<RolePermission, $this>
     */
    public function roleAssignments(): HasMany
    {
        return $this->hasMany(RolePermission::class, 'permission_id');
    }
}
