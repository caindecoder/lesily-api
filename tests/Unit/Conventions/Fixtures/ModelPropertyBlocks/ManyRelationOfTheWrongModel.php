<?php

namespace Tests\Unit\Conventions\Fixtures\ModelPropertyBlocks;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Collection;
use App\Foundation\RolesPermissions\Entities\Role;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Foundation\RolesPermissions\Entities\Permission;

/**
 * @property string $id
 * @property string $code
 * @property string $name
 * @property ?string $description
 * @property string $module
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Collection<int, Permission> $roles
 */
class ManyRelationOfTheWrongModel extends Model
{
    use HasUuids;

    protected $table = 'permissions';

    /**
     * @return HasMany<Role, $this>
     */
    public function roles(): HasMany
    {
        return $this->hasMany(Role::class);
    }
}
