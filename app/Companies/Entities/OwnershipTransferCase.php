<?php

namespace App\Companies\Entities;

use Carbon\Carbon;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use App\Companies\Enums\RejectionReasonCode;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use Database\Factories\OwnershipTransferCaseFactory;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * A support-assisted ownership-transfer case (UC-1-140; slice-11R spec §4).
 * Plain-write workflow state, interactor-owned — no projector writes this
 * table and no domain event exists until verify (UC-1-113) records one.
 *
 * @property string $id
 * @property string $company_id
 * @property string $expected_owner_user_id
 * @property OwnershipTransferCaseStatus $status
 * @property ?OwnershipTransferCaseOutcome $closed_outcome
 * @property ?string $new_owner_user_id
 * @property string $requested_context
 * @property ?CarbonImmutable $verified_at
 * @property ?string $verified_by
 * @property ?string $verification_notes
 * @property ?array<int, array<string, string>> $verification_artefacts
 * @property ?string $rejection_reason
 * @property ?RejectionReasonCode $rejection_reason_code
 * @property ?CarbonImmutable $executed_at
 * @property ?string $executed_by
 * @property int<0, max>|null $verification_event_id
 * @property int<0, max>|null $transfer_event_id
 * @property Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Company $company
 * @property-read ?User $newOwner
 * @property-read ?User $verifier
 * @property-read ?User $executor
 */
class OwnershipTransferCase extends Model
{
    /** @use HasFactory<OwnershipTransferCaseFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'company_id',
        'expected_owner_user_id',
        'status',
        'closed_outcome',
        'new_owner_user_id',
        'requested_context',
        'verified_at',
        'verified_by',
        'verification_notes',
        'verification_artefacts',
        'rejection_reason',
        'rejection_reason_code',
        'executed_at',
        'executed_by',
        'verification_event_id',
        'transfer_event_id',
    ];

    protected $casts = [
        'status' => OwnershipTransferCaseStatus::class,
        'closed_outcome' => OwnershipTransferCaseOutcome::class,
        'rejection_reason_code' => RejectionReasonCode::class,
        'verification_artefacts' => 'array',
        'verified_at' => 'immutable_datetime',
        'executed_at' => 'immutable_datetime',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function newOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'new_owner_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function executor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }

    protected static function newFactory(): OwnershipTransferCaseFactory
    {
        return OwnershipTransferCaseFactory::new();
    }

    /**
     * Newest case first; the id tie-break keeps the order total when two
     * cases share a created_at second (uuid7 ids are time-ordered).
     *
     * @param  Builder<self>  $ownershipTransferCases
     */
    protected function scopeNewestFirst(Builder $ownershipTransferCases): void
    {
        $ownershipTransferCases->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * @param  Builder<self>  $ownershipTransferCases
     */
    protected function scopeWithStatus(Builder $ownershipTransferCases, OwnershipTransferCaseStatus $ownershipTransferCaseStatus): void
    {
        $ownershipTransferCases->where('status', $ownershipTransferCaseStatus);
    }

    /**
     * A cross-tenant FILTER, not a tenant scope — the admin queue is
     * deliberately unscoped and this narrows it to one company on request.
     *
     * @param  Builder<self>  $ownershipTransferCases
     */
    protected function scopeForCompanyId(Builder $ownershipTransferCases, string $companyId): void
    {
        $ownershipTransferCases->where('company_id', $companyId);
    }
}
