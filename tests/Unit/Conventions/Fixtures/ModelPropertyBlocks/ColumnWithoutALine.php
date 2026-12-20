<?php

namespace Tests\Unit\Conventions\Fixtures\ModelPropertyBlocks;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * @property string $id
 * @property string $code
 * @property string $name
 * @property ?string $description
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class ColumnWithoutALine extends Model
{
    use HasUuids;

    protected $table = 'permissions';
}
