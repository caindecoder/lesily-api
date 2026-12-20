<?php

namespace Tests\Unit\Conventions\Fixtures\ModelPropertyBlocks;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use App\Foundation\RolesPermissions\Entities\Role;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $role_id
 * @property string $permission_id
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Role $role
 */
class BelongsToWithoutNullOverANotNullKey extends Model
{
    use HasUuids;

    protected $table = 'role_permission';

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
