<?php

namespace App\Compliance\Breach\Entities;

use App\Models\User;
use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use Illuminate\Database\Eloquent\Model;
use Database\Factories\BreachAmendmentFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use App\Compliance\Breach\Enums\BreachAmendmentField;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * @property string $id
 * @property string $breach_incident_id
 * @property ?string $company_id
 * @property BreachAmendmentField $field
 * @property array<string, mixed>|null $old_value
 * @property array<string, mixed>|null $new_value
 * @property string $reason
 * @property CarbonImmutable $amended_at
 * @property string $amended_by
 * @property ?CarbonImmutable $created_at
 * @property-read User $amendedBy amended_by is NOT NULL
 * @property-read ?Company $company company_id is nullable — set only on a company field's correction
 */
class BreachAmendment extends Model
{
    /** @use HasFactory<BreachAmendmentFactory> */
    use HasFactory, HasUuids;

    public const ?string UPDATED_AT = null;

    protected $fillable = [
        'breach_incident_id',
        'company_id',
        'field',
        'old_value',
        'new_value',
        'reason',
        'amended_at',
        'amended_by',
    ];

    protected $casts = [
        'field' => BreachAmendmentField::class,
        'old_value' => 'json',
        'new_value' => 'json',
        'amended_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function amendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'amended_by');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    protected static function newFactory(): BreachAmendmentFactory
    {
        return BreachAmendmentFactory::new();
    }
}
