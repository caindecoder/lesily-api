<?php

namespace Tests\Unit\Conventions\Fixtures\ModelPropertyBlocks;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use App\Foundation\RolesPermissions\Entities\Role;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * @property string $id
 * @property string $code
 * @property string $name
 * @property ?string $description
 * @property string $module
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Role $role
 */
class HasOneWithoutNull extends Model
{
    use HasUuids;

    protected $table = 'permissions';

    /**
     * @return HasOne<Role, $this>
     */
    public function role(): HasOne
    {
        return $this->hasOne(Role::class);
    }
}
