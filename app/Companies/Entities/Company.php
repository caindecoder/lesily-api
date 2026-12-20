<?php

namespace App\Companies\Entities;

use Carbon\Carbon;
use App\Models\User;
use Carbon\CarbonImmutable;
use App\Companies\Enums\CompanyStatus;
use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Model;
use App\Foundation\Billing\Enums\Feature;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use App\Foundation\Billing\Enums\BillingPlan;
use App\Foundation\RolesPermissions\Entities\Role;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Chunk-1 read-model stub for the company.
 *
 * The full Company is an event-sourced aggregate (cd-companies, App\Companies\
 * Aggregates\Company) whose projector will eventually write this same `companies`
 * table. For chunk-1 only the billing-gate slice exists: the current plan and the
 * feature check the two-gate middleware reads.
 *
 * @property string $id
 * @property string $name
 * @property string $br_number
 * @property string $epf_number
 * @property string $country
 * @property string $owner_id
 * @property ?BillingPlan $current_billing_plan
 * @property CompanyStatus $status
 * @property ?CarbonImmutable $trial_ends_at
 * @property int<0, max> $access_log_retention_years
 * @property Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read User $ownerAccount
 * @property-read Collection<int, CompanyUser> $memberships
 * @property-read Collection<int, CompanyAddon> $addons
 * @property-read ?CompanySettings $settings
 * @property-read ?CompanyDataProtectionOfficer $dataProtectionOfficer
 * @property-read Collection<int, User&object{pivot: CompanyUser}> $users
 */
class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'companies';

    protected $fillable = [
        'id',
        'name',
        'br_number',
        'epf_number',
        'country',
        'owner_id',
        'current_billing_plan',
        'status',
        'trial_ends_at',
    ];

    protected $casts = [
        'current_billing_plan' => BillingPlan::class,
        'status' => CompanyStatus::class,
        'trial_ends_at' => 'immutable_datetime',
    ];

    /**
     * The plan the company is held to: the stored plan, or Enterprise while it is on its
     * trial with no plan stored — the trial unlocks every plan feature.
     */
    public function planInForce(): ?BillingPlan
    {
        if ($this->current_billing_plan === null && $this->status === CompanyStatus::Trial) {
            return BillingPlan::Enterprise;
        }

        return $this->current_billing_plan;
    }

    /**
     * The billing gate: a feature is available when the plan grants it, or when an
     * active add-on does (plan checked first, then add-ons).
     */
    public function canUseFeature(Feature $feature): bool
    {
        $planFeatures = $this->planInForce()?->features() ?? [];

        if (in_array($feature, $planFeatures, strict: true)) {
            return true;
        }

        foreach ($this->addons as $companyAddon) {
            if (in_array($feature, $companyAddon->addon->features(), strict: true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return HasMany<CompanyUser, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(CompanyUser::class, 'company_id');
    }

    /**
     * @return HasMany<CompanyAddon, $this>
     */
    public function addons(): HasMany
    {
        return $this->hasMany(CompanyAddon::class, 'company_id');
    }

    /**
     * The company's settings row — created with the company at genesis
     * (CompanySettingsProjector), one per company (unique company_id).
     *
     * @return HasOne<CompanySettings, $this>
     */
    public function settings(): HasOne
    {
        return $this->hasOne(CompanySettings::class, 'company_id');
    }

    /**
     * The company's data protection officer (UC-1-146) — none when it has not recorded one.
     *
     * @return HasOne<CompanyDataProtectionOfficer, $this>
     */
    public function dataProtectionOfficer(): HasOne
    {
        return $this->hasOne(CompanyDataProtectionOfficer::class, 'company_id');
    }

    /**
     * Members of this company; the pivot carries the member's role_id, which the
     * PermissionEvaluator resolves to evaluate the role gate. attach() routes
     * through the CompanyUser pivot so its UUID primary key is minted;
     * withTimestamps() stamps the pivot's created_at — the member's join date the
     * roster sorts on (UC-1-017 ?sort=-created_at).
     *
     * @return BelongsToMany<User, $this, CompanyUser>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'company_user', 'company_id', 'user_id')
            ->using(CompanyUser::class)
            ->withPivot('role_id')
            ->withTimestamps()
            ->wherePivotNull('deleted_at');
    }

    /**
     * The owner's account by `owner_id`, which the projector keeps in step with the
     * owner-role membership — a relation, so a list can load every owner at once.
     *
     * @return BelongsTo<User, $this>
     */
    public function ownerAccount(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * The single member holding the Owner role (UC-1-049 owner notification, ownership
     * transfer) — null when no owner is linked. `owner` is one system-seeded role; `roles.code`
     * is unique, so `findByCode` resolves it unambiguously (a null id matches no pivot row).
     */
    public function owner(): ?User
    {
        return $this->users()->wherePivot('role_id', Role::findByCode('owner')?->getKey())->first();
    }

    /**
     * The members told when the company must act as data controller — its
     * owner and its current admins.
     *
     * @return Collection<int, User>
     */
    public function ownerAndAdmins(): Collection
    {
        return $this->users()
            ->wherePivotIn('role_id', Role::query()->whereIn('code', ['owner', 'admin'])->pluck('id'))
            ->get();
    }

    /**
     * @return array<string, string>
     */
    public static function namesMatching(string $search): array
    {
        $companies = static::query()
            ->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')
            ->orderBy('name')
            ->orderBy('br_number')
            ->limit(20)
            ->get(['id', 'name', 'br_number']);

        return static::labelsOf($companies);
    }

    /**
     * @param  array<int, string>  $companyIds
     * @return array<string, string>
     */
    public static function namesOf(array $companyIds): array
    {
        $companies = static::query()
            ->whereKey($companyIds)
            ->get(['id', 'name', 'br_number']);

        return static::labelsOf($companies);
    }

    /**
     * The company's current members by name (User::companies leaves a removed member out).
     *
     * @return array<string, string>
     */
    public static function memberNamesOf(string $companyId): array
    {
        return User::query()
            ->whereHas('companies', fn (Builder $builder) => $builder->whereKey($companyId))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @param  Collection<int, static>  $companies
     * @return array<string, string>
     */
    protected static function labelsOf(Collection $companies): array
    {
        return $companies
            ->mapWithKeys(fn (self $company): array => [$company->getKey() => "{$company->name} ({$company->br_number})"])
            ->all();
    }

    protected static function newFactory(): CompanyFactory
    {
        return CompanyFactory::new();
    }
}
