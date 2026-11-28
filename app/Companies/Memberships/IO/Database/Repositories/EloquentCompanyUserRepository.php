<?php

namespace App\Companies\Memberships\IO\Database\Repositories;

use stdClass;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Query\Builder;
use App\Companies\Entities\CompanyUser;
use App\Companies\Memberships\Enums\MembershipStatus;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use App\Companies\Memberships\UseCases\Commands\ListMembershipsCommand;
use App\Companies\Memberships\UseCases\Repositories\CompanyUserRepositoryInterface;

/**
 * The roster reader (UC-1-017): a UNION ALL of the company's ACTIVE memberships
 * and its LIVE-PENDING invitations (the Task-4 union — s110 R4a/R4b).
 * Query-builder, not Eloquent: the two arms align on one aliased column shape
 * and sort on the user's name with the invitation email as its fallback
 * (`sort_name` — s110 sort ruling), so invited rows interleave alphabetically.
 * Filters span both arms uniformly (s110 filters ruling); SQL stays below this
 * boundary (E11).
 */
class EloquentCompanyUserRepository implements CompanyUserRepositoryInterface
{
    /**
     * The member's-role aliases every row shape shares — the roster arms and the
     * switcher list all surface role {code, name} from the same join.
     */
    private const array ROLE_COLUMNS = [
        'roles.code as role_code',
        'roles.name as role_name',
    ];

    /**
     * @return LengthAwarePaginator<int, stdClass>
     */
    public function listForCompany(string $companyId, ListMembershipsCommand $listMembershipsCommand): LengthAwarePaginator
    {
        $rowsBuilder = match ($listMembershipsCommand->status) {
            MembershipStatus::Active => $this->activeMembers($companyId, $listMembershipsCommand),
            MembershipStatus::Invited => $this->pendingInvitations($companyId, $listMembershipsCommand),
            null => $this->activeMembers($companyId, $listMembershipsCommand)
                ->unionAll($this->pendingInvitations($companyId, $listMembershipsCommand)),
        };

        return $rowsBuilder
            ->when(
                // Newest membership/invitation first (?sort=-created_at, api-1-users).
                $listMembershipsCommand->sort === '-created_at',
                fn (Builder $builder) => $builder->orderByDesc('created_at'),
                fn (Builder $builder) => $builder->orderBy('sort_name'),
            )
            // Stable tie-breaker: equal sort keys must not shuffle rows between
            // page requests of a paginated union.
            ->orderBy('id')
            // page defaults HERE, never by falling through to Laravel's resolver:
            // that reads $request->input('page'), which would honour a body-supplied
            // page and bypass the whitelisted, validated query DTO (api-conventions §10.1).
            ->paginate(perPage: $listMembershipsCommand->perPage ?? 15, page: $listMembershipsCommand->page ?? 1);
    }

    /**
     * @return Collection<int, stdClass>
     */
    public function listForUser(string $userId): Collection
    {
        return DB::table('company_user')
            ->join('companies', 'companies.id', '=', 'company_user.company_id')
            ->join('roles', 'roles.id', '=', 'company_user.role_id')
            ->where('company_user.user_id', $userId)
            // DB::table sees no Eloquent SoftDeletes scope — removed memberships
            // are excluded here explicitly (UC-1-024 D5).
            ->whereNull('company_user.deleted_at')
            ->orderBy('companies.name')
            // Stable tie-breaker for identically-named companies.
            ->orderBy('company_user.id')
            ->select([
                'companies.id as id',
                'companies.name as name',
                ...self::ROLE_COLUMNS,
                'companies.current_billing_plan as plan',
                'companies.status as status',
                'company_user.onboarding_completed as onboarding_completed',
                'company_user.onboarding_skipped as onboarding_skipped',
                'company_user.created_at as joined_at',
            ])
            ->get();
    }

    public function findById(string $companyId, string $membershipId): ?stdClass
    {
        return $this->activeMembers($companyId, ListMembershipsCommand::from([]))
            ->where('company_user.id', $membershipId)
            ->first();
    }

    public function findWithEmergencyContact(string $companyId, string $userId): ?CompanyUser
    {
        return CompanyUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->whereNotNull('emergency_contact_name')
            ->first();
    }

    protected function activeMembers(string $companyId, ListMembershipsCommand $listMembershipsCommand): Builder
    {
        return DB::table('company_user')
            ->join('users', 'users.id', '=', 'company_user.user_id')
            ->join('roles', 'roles.id', '=', 'company_user.role_id')
            ->where('company_user.company_id', $companyId)
            // DB::table sees no Eloquent SoftDeletes scope — removed members are
            // excluded here explicitly (UC-1-024 D5).
            ->whereNull('company_user.deleted_at')
            ->when($listMembershipsCommand->role !== null, fn (Builder $builder) => $builder->where('roles.code', $listMembershipsCommand->role))
            ->tap(fn (Builder $builder) => $this->applyMemberSearch($builder, $listMembershipsCommand->search))
            ->select([
                'company_user.id as id',
                'users.id as user_id',
                'users.name as user_name',
                'users.email as user_email',
                ...self::ROLE_COLUMNS,
                DB::raw("'active' as status"),
                DB::raw('null as invited_at'),
                DB::raw('null as last_active_at'),
                'users.name as sort_name',
                'company_user.created_at as created_at',
            ]);
    }

    protected function pendingInvitations(string $companyId, ListMembershipsCommand $listMembershipsCommand): Builder
    {
        return DB::table('invitations')
            ->join('roles', 'roles.id', '=', 'invitations.role_id')
            ->where('invitations.company_id', $companyId)
            // Live pending only (R1 s110 + R6 s111): unaccepted + not-revoked +
            // unexpired — an accepted, revoked, or lapsed invitation never rides
            // the roster.
            ->whereNull('invitations.accepted_at')
            ->whereNull('invitations.revoked_at')
            ->where('invitations.expires_at', '>', now())
            ->when($listMembershipsCommand->role !== null, fn (Builder $builder) => $builder->where('roles.code', $listMembershipsCommand->role))
            ->tap(fn (Builder $builder) => $this->applyInvitationSearch($builder, $listMembershipsCommand->search))
            ->select([
                'invitations.id as id',
                DB::raw('null as user_id'),
                DB::raw('null as user_name'),
                'invitations.email as user_email',
                ...self::ROLE_COLUMNS,
                DB::raw("'invited' as status"),
                'invitations.created_at as invited_at',
                DB::raw('null as last_active_at'),
                'invitations.email as sort_name',
                'invitations.created_at as created_at',
            ]);
    }

    protected function applyMemberSearch(Builder $builder, ?string $search): void
    {
        if ($search === null) {
            return;
        }

        $term = $this->literalLikeTerm($search);

        $builder->where(fn (Builder $matchBuilder) => $matchBuilder
            ->where('users.name', 'like', "%{$term}%")
            ->orWhere('users.email', 'like', "%{$term}%"));
    }

    protected function applyInvitationSearch(Builder $builder, ?string $search): void
    {
        if ($search === null) {
            return;
        }

        $term = $this->literalLikeTerm($search);

        $builder->where('invitations.email', 'like', "%{$term}%");
    }

    /**
     * LIKE metacharacters in user input are inert — a literal `_`/`%` search
     * must not wildcard-over-match (MySQL's default escape is \).
     */
    protected function literalLikeTerm(string $search): string
    {
        return addcslashes($search, '%_\\');
    }
}
