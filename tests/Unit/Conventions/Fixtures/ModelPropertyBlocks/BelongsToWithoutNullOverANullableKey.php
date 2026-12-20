<?php

namespace Tests\Unit\Conventions\Fixtures\ModelPropertyBlocks;

use Carbon\Carbon;
use App\Companies\Entities\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $type
 * @property string $notifiable_type
 * @property string $notifiable_id
 * @property ?string $company_id
 * @property string $data
 * @property ?Carbon $read_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Company $company
 */
class BelongsToWithoutNullOverANullableKey extends Model
{
    use HasUuids;

    protected $table = 'notifications';

    protected $casts = [
        'read_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
