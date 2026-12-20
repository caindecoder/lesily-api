<?php

namespace App\Foundation\RolesPermissions\Entities;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * @property string $id
 * @property string $code
 * @property string $name
 * @property ?string $description
 * @property string $module
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class Permission extends Model
{
    use HasUuids;

    protected $table = 'permissions';

    protected $fillable = [
        'id',
        'code',
        'name',
        'description',
        'module',
    ];
}
