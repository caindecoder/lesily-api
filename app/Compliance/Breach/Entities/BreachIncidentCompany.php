<?php

namespace App\Compliance\Breach\Entities;

use Carbon\Carbon;
use App\Models\User;
use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use App\Compliance\Breach\Enums\BreachFilingStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Database\Factories\BreachIncidentCompanyFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * @property string $id
 * @property string $breach_incident_id
 * @property string $company_id
 * @property list<string> $data_types
 * @property int<0, max>|null $estimated_count
 * @property CarbonImmutable $added_at
 * @property string $added_by
 * @property ?string $added_reason
 * @property ?CarbonImmutable $notified_at
 * @property ?CarbonImmutable $filing_requested_at
 * @property ?string $filing_requested_by
 * @property ?CarbonImmutable $filed_at
 * @property ?string $filed_by
 * @property ?string $filed_body_hash
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Company $company company_id is NOT NULL + restrictOnDelete
 * @property-read ?User $filingRequestedBy filing_requested_by is nullable — set once the company's owner asks Lesily to file
 * @property-read BreachIncidentRecord $breach breach_incident_id is NOT NULL
 */
class BreachIncidentCompany extends Model
{
    /** @use HasFactory<BreachIncidentCompanyFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'breach_incident_id',
        'company_id',
        'data_types',
        'estimated_count',
        'added_at',
        'added_by',
        'added_reason',
    ];

    protected $casts = [
        'data_types' => 'array',
        'added_at' => 'immutable_datetime',
        'notified_at' => 'immutable_datetime',
        'filing_requested_at' => 'immutable_datetime',
        'filed_at' => 'immutable_datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function filingRequestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'filing_requested_by');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<BreachIncidentRecord, $this>
     */
    public function breach(): BelongsTo
    {
        return $this->belongsTo(BreachIncidentRecord::class, 'breach_incident_id');
    }

    public function filingStatus(): BreachFilingStatus
    {
        if ($this->filed_at !== null) {
            return BreachFilingStatus::Filed;
        }

        return $this->filing_requested_at !== null ? BreachFilingStatus::Requested : BreachFilingStatus::NotRequested;
    }

    /**
     * @param  Builder<self>  $breachIncidentCompanies
     */
    protected function scopeWhereCompany(Builder $breachIncidentCompanies, Company $company): void
    {
        $breachIncidentCompanies->where('company_id', $company->getKey());
    }

    /**
     * @param  Builder<self>  $breachIncidentCompanies
     */
    protected function scopeWhereNotified(Builder $breachIncidentCompanies): void
    {
        $breachIncidentCompanies->whereNotNull('notified_at');
    }

    protected static function newFactory(): BreachIncidentCompanyFactory
    {
        return BreachIncidentCompanyFactory::new();
    }
}
