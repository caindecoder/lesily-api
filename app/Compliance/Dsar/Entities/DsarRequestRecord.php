<?php

namespace App\Compliance\Dsar\Entities;

use Carbon\Carbon;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use App\Companies\Entities\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use App\Compliance\Dsar\Enums\DsarRequestStatus;
use Database\Factories\DsarRequestRecordFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Compliance\Dsar\Entities\Exceptions\DsarExportNotReadyException;
use App\Compliance\Dsar\Entities\Exceptions\DsarExportFileMissingException;

/**
 * @property string $id
 * @property string $company_id
 * @property string $subject_user_id
 * @property string $requested_by
 * @property string $requested_by_role
 * @property string $request_type
 * @property DsarRequestStatus $status
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable $sla_deadline
 * @property ?CarbonImmutable $sla_breached_at
 * @property ?CarbonImmutable $completed_at
 * @property ?string $file_path
 * @property ?CarbonImmutable $download_expires_at
 * @property ?CarbonImmutable $download_expired_at
 * @property ?CarbonImmutable $rejected_at
 * @property ?string $rejection_reason
 * @property ?CarbonImmutable $cancelled_at
 * @property ?string $cancelled_by
 * @property ?bool $open_request_flag
 * @property Carbon $created_at
 * @property ?Carbon $updated_at
 * @property ?string $created_by
 * @property ?string $updated_by
 * @property-read User $subject subject_user_id is NOT NULL + restrictOnDelete
 * @property-read User $requestedBy requested_by is NOT NULL + restrictOnDelete
 * @property-read Company $company company_id is NOT NULL + restrictOnDelete
 */
class DsarRequestRecord extends Model
{
    /** @use HasFactory<DsarRequestRecordFactory> */
    use HasFactory, HasUuids;

    protected $table = 'dsar_requests';

    protected $fillable = [
        'id',
        'company_id',
        'subject_user_id',
        'requested_by',
        'requested_by_role',
        'request_type',
        'status',
        'requested_at',
        'sla_deadline',
        'sla_breached_at',
        'completed_at',
        'file_path',
        'download_expires_at',
        'download_expired_at',
        'rejected_at',
        'rejection_reason',
        'cancelled_at',
        'cancelled_by',
        'created_by',
    ];

    protected $casts = [
        'status' => DsarRequestStatus::class,
        'requested_at' => 'immutable_datetime',
        'sla_deadline' => 'immutable_datetime',
        'sla_breached_at' => 'immutable_datetime',
        'completed_at' => 'immutable_datetime',
        'download_expires_at' => 'immutable_datetime',
        'download_expired_at' => 'immutable_datetime',
        'rejected_at' => 'immutable_datetime',
        'cancelled_at' => 'immutable_datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Calendar days from today to the 30-day deadline's date — 0 on the
     * deadline day, negative after it. Dates are the app's, UTC.
     */
    public function daysRemaining(): int
    {
        return (int) now()->startOfDay()->diffInDays($this->sla_deadline->startOfDay(), false);
    }

    /**
     * @param  Builder<self>  $dsarRequests
     */
    protected function scopeWhereCompany(Builder $dsarRequests, Company $company): void
    {
        $dsarRequests->where('company_id', $company->getKey());
    }

    /**
     * The export's path on the dsar disk — every fulfilled request has one.
     */
    public function exportFilePath(): string
    {
        return $this->file_path ?? throw new DsarExportFileMissingException($this->getKey());
    }

    /**
     * When the export was fulfilled. Only fulfilment records that moment, so
     * a request without it — in progress, withdrawn, rejected — is not ready.
     */
    public function fulfilledAt(): CarbonImmutable
    {
        return $this->completed_at ?? throw new DsarExportNotReadyException;
    }

    /**
     * The seven-day download window is open — only a fulfilled request has
     * one, and it closes at download_expires_at itself, before the daily
     * expiry records it.
     */
    public function isDownloadWindowOpen(): bool
    {
        return $this->download_expires_at > now();
    }

    /**
     * Requests whose download window has closed by $scannedAt — the instant the
     * download is refused — and whose expiry is not yet recorded. Only
     * fulfilment sets download_expires_at.
     *
     * @param  Builder<self>  $dsarRequests
     */
    protected function scopeWhereDownloadDueToExpire(Builder $dsarRequests, CarbonInterface $scannedAt): void
    {
        $dsarRequests->where('download_expires_at', '<=', $scannedAt)->whereNull('download_expired_at');
    }

    /**
     * Requests still in progress whose 30-day deadline passed by $scannedAt and
     * whose breach is not yet recorded.
     *
     * @param  Builder<self>  $dsarRequests
     */
    protected function scopeWhereBreachDueToFlag(Builder $dsarRequests, CarbonInterface $scannedAt): void
    {
        $dsarRequests->where('status', DsarRequestStatus::InProgress)->where('sla_deadline', '<=', $scannedAt)->whereNull('sla_breached_at');
    }

    /**
     * Requests still in progress with 0 days or fewer left on $viewedAt — due
     * before the start of the next calendar day.
     *
     * @param  Builder<self>  $dsarRequests
     */
    protected function scopeWhereOverdue(Builder $dsarRequests, CarbonInterface $viewedAt): void
    {
        $dsarRequests->where('status', DsarRequestStatus::InProgress)
            ->where('sla_deadline', '<', CarbonImmutable::instance($viewedAt)->startOfDay()->addDay());
    }

    /**
     * Requests whose missed deadline the daily sweep has flagged.
     *
     * @param  Builder<self>  $dsarRequests
     */
    protected function scopeWhereSlaBreached(Builder $dsarRequests): void
    {
        $dsarRequests->whereNotNull('sla_breached_at');
    }

    /**
     * Requests about $user — the data subject's own.
     *
     * @param  Builder<self>  $dsarRequests
     */
    protected function scopeWhereSubject(Builder $dsarRequests, User $user): void
    {
        $dsarRequests->where('subject_user_id', $user->getKey());
    }

    /**
     * Requests about $user or made by $user.
     *
     * @param  Builder<self>  $dsarRequests
     */
    protected function scopeWhereVisibleTo(Builder $dsarRequests, User $user): void
    {
        $dsarRequests->where('subject_user_id', $user->getKey())->orWhere('requested_by', $user->getKey());
    }

    protected static function newFactory(): DsarRequestRecordFactory
    {
        return DsarRequestRecordFactory::new();
    }
}
