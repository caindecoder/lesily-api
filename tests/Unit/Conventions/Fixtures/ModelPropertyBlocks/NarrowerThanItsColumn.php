<?php

namespace Tests\Unit\Conventions\Fixtures\ModelPropertyBlocks;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * @property string $id
 * @property string $type
 * @property string $notifiable_type
 * @property string $notifiable_id
 * @property ?string $company_id
 * @property array<string, mixed> $data
 * @property ?Carbon $read_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class NarrowerThanItsColumn extends Model
{
    use HasUuids;

    protected $table = 'notifications';

    protected $casts = [
        'read_at' => 'datetime',
        'data' => 'array',
    ];
}
