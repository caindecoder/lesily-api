<?php

namespace Tests\Unit\Conventions\Fixtures\ModelPropertyBlocks;

use Carbon\Carbon;
use App\Foundation\Billing\Enums\Addon;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int<0, max> $id
 * @property string $company_id
 * @property string $addon
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class EnumColumnAsAString extends Model
{
    protected $table = 'company_addons';

    protected $casts = [
        'addon' => Addon::class,
    ];
}
