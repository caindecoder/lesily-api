<?php

namespace App\Foundation\RolesPermissions\Entities;

use Carbon\Carbon;
use Database\Factories\RoleFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property string $id
 * @property string $code
 * @property string $name
 * @property ?string $description
 * @property string $scope
 * @property bool $is_assignable
 * @property bool $is_system
 * @property int<0, max> $sort_order
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Collection<int, Permission&object{pivot: Pivot}> $permissions
 */
class Role extends Model
{
    /** @use HasFactory<RoleFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'roles';

    protected $fillable = [
        'id',
        'code',
        'name',
        'description',
        'scope',
        'is_assignable',
        'is_system',
        'sort_order',
    ];

    protected $casts = [
        'is_assignable' => 'bool',
        'is_system' => 'bool',
        'sort_order' => 'int',
    ];

    /**
     * @return BelongsToMany<Permission, $this>
     */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permission', 'role_id', 'permission_id');
    }

    public static function findByCode(string $code): ?self
    {
        return static::query()->where('code', $code)->first();
    }

    protected static function newFactory(): RoleFactory
    {
        return RoleFactory::new();
    }
}
