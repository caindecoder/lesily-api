<?php

namespace App\Compliance\Breach\Entities;

use Carbon\Carbon;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use App\Compliance\Breach\Enums\BreachStage;
use Illuminate\Database\Eloquent\Collection;
use App\Compliance\Breach\Enums\BreachSeverity;
use Database\Factories\BreachIncidentRecordFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * @property string $id
 * @property BreachStage $stage
 * @property BreachSeverity $severity
 * @property string $description
 * @property string $likely_consequences
 * @property string $measures
 * @property CarbonImmutable $date_discovered
 * @property CarbonImmutable $deadline
 * @property CarbonImmutable $recorded_at
 * @property string $recorded_by
 * @property ?CarbonImmutable $deadline_missed_at
 * @property ?CarbonImmutable $companies_notified_at
 * @property ?CarbonImmutable $resolved_at
 * @property ?string $resolved_by
 * @property ?string $root_cause
 * @property ?string $remediation_steps
 * @property ?string $resolution_summary
 * @property ?CarbonImmutable $false_alarm_at
 * @property ?string $false_alarm_by
 * @property ?string $false_alarm_reason
 * @property ?string $false_alarm_findings
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Collection<int, BreachIncidentCompany> $companies
 * @property-read Collection<int, BreachAmendment> $amendments
 * @property-read User $recordedBy recorded_by is NOT NULL
 * @property-read ?User $resolvedBy resolved_by is nullable — set once the incident is resolved
 * @property-read ?User $falseAlarmBy false_alarm_by is nullable — set once the incident is closed as a false alarm
 * @property-read int<0, max> $companies_count the queue's withCount
 * @property-read string|int|null $companies_sum_estimated_count the queue's withSum — the driver returns a decimal string; null when no count is known
 */
class BreachIncidentRecord extends Model
{
    /** @use HasFactory<BreachIncidentRecordFactory> */
    use HasFactory, HasUuids;

    protected $table = 'breach_incidents';

    protected $fillable = [
        'id',
        'stage',
        'severity',
        'description',
        'likely_consequences',
        'measures',
        'date_discovered',
        'deadline',
        'recorded_at',
        'recorded_by',
    ];

    protected $casts = [
        'stage' => BreachStage::class,
        'severity' => BreachSeverity::class,
        'date_discovered' => 'immutable_datetime',
        'deadline' => 'immutable_datetime',
        'recorded_at' => 'immutable_datetime',
        'deadline_missed_at' => 'immutable_datetime',
        'companies_notified_at' => 'immutable_datetime',
        'resolved_at' => 'immutable_datetime',
        'false_alarm_at' => 'immutable_datetime',
    ];

    /**
     * @return HasMany<BreachIncidentCompany, $this>
     */
    public function companies(): HasMany
    {
        return $this->hasMany(BreachIncidentCompany::class, 'breach_incident_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function falseAlarmBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'false_alarm_by');
    }

    /**
     * @return HasMany<BreachAmendment, $this>
     */
    public function amendments(): HasMany
    {
        return $this->hasMany(BreachAmendment::class, 'breach_incident_id')
            ->orderByDesc('amended_at')
            ->orderBy('field')
            ->orderBy('company_id');
    }

    /**
     * @param  Builder<self>  $breachIncidents
     */
    protected function scopeWhereStage(Builder $breachIncidents, ?BreachStage $breachStage): void
    {
        $breachIncidents->when($breachStage !== null, fn (Builder $builder) => $builder->where('stage', $breachStage));
    }

    /**
     * @param  Builder<self>  $breachIncidents
     */
    protected function scopeNamingCompany(Builder $breachIncidents, ?string $companyId): void
    {
        $breachIncidents->when($companyId !== null, fn (Builder $builder) => $builder->whereRelation('companies', 'company_id', $companyId));
    }

    /**
     * @param  Builder<self>  $breachIncidents
     */
    protected function scopeOrderByDeadline(Builder $breachIncidents): void
    {
        $breachIncidents->orderBy('deadline')->orderBy('id');
    }

    /**
     * @param  Builder<self>  $breachIncidents
     */
    protected function scopeWhereDeadlineMissedToFlag(Builder $breachIncidents, CarbonInterface $scannedAt): void
    {
        $breachIncidents->where('stage', BreachStage::Recorded)->where('deadline', '<=', $scannedAt)->whereNull('deadline_missed_at');
    }

    public function totalEstimatedCount(): ?int
    {
        $collection = $this->companies->pluck('estimated_count')->filter(fn (?int $count): bool => $count !== null);
        /** @var int $total */
        $total = $collection->sum();

        return $collection->isEmpty() ? null : $total;
    }

    protected static function newFactory(): BreachIncidentRecordFactory
    {
        return BreachIncidentRecordFactory::new();
    }
}
