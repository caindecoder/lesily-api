<?php

namespace App\Foundation\RolesPermissions\Entities;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * @property string $id
 * @property string $role_id
 * @property string $permission_id
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class RolePermission extends Model
{
    use HasUuids;

    protected $table = 'role_permission';

    protected $fillable = [
        'id',
        'role_id',
        'permission_id',
    ];
}
