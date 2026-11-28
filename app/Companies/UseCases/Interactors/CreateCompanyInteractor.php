<?php

namespace App\Companies\UseCases\Interactors;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use App\Consent\Aggregates\Consent;
use App\Companies\Entities\CompanyUser;
use App\Foundation\Auth\Aggregates\User;
use App\Consent\UseCases\Audit\ConsentAudit;
use App\Companies\UseCases\Audit\CompanyAudit;
use Illuminate\Validation\ValidationException;
use App\Foundation\CountryConfig\Entities\Country;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Billing\Subscriptions\Aggregates\Subscription;
use App\Consent\UseCases\Commands\RecordConsentCommand;
use App\Companies\Aggregates\Company as CompanyAggregate;
use App\Companies\Exceptions\UnsupportedCountryException;
use App\Companies\UseCases\Commands\CreateCompanyCommand;
use Illuminate\Database\UniqueConstraintViolationException;
use App\Companies\Memberships\UseCases\Audit\MembershipAudit;
use App\Foundation\Auth\UseCases\RegistrationUniquenessGuard;
use App\Billing\Subscriptions\UseCases\Commands\StartTrialCommand;
use App\Companies\Memberships\UseCases\Commands\SetEmergencyContactCommand;

/**
 * Opens a company for its owner (UC-1-031): the company with its settings and owner
 * row, the owner's emergency contact for it, the owner's consent for it and its own
 * trial, in one transaction. Owner signup calls it inside its own transaction with the
 * company id it already put on the owner's genesis; POST /companies lets it mint one
 * (Pattern B, coordination-patterns §4).
 */
class CreateCompanyInteractor
{
    public function __construct(
        private RegistrationUniquenessGuard $registrationUniquenessGuard,
        private CompanyAudit $companyAudit,
        private ConsentAudit $consentAudit,
        private MembershipAudit $membershipAudit,
    ) {}

    public function execute(CreateCompanyCommand $createCompanyCommand, RequestOrigin $requestOrigin, ?string $companyId = null): Company
    {
        // A consent record is evidence and is never minted without the client IP
        // it was given from (UC-1-069).
        if (blank($requestOrigin->ip)) {
            throw ValidationException::withMessages(['ip' => 'The ip field is required.']);
        }

        $companyId ??= Str::uuid7()->toString();

        try {
            $this->open($createCompanyCommand, $requestOrigin, $companyId);
        } catch (UniqueConstraintViolationException $uniqueConstraintViolationException) {
            // A taken BR / EPF is refused by its UNIQUE index: the same field 409 as
            // signup's guard, and an unmapped violation re-raises untouched.
            throw $this->registrationUniquenessGuard->conflictFor($uniqueConstraintViolationException) ?? $uniqueConstraintViolationException;
        }

        return Company::query()->findOrFail($companyId);
    }

    protected function open(CreateCompanyCommand $createCompanyCommand, RequestOrigin $requestOrigin, string $companyId): void
    {
        DB::transaction(function () use ($createCompanyCommand, $requestOrigin, $companyId): void {
            $this->assertSupportedCountry($createCompanyCommand->country);

            CompanyAggregate::retrieve($companyId)->create($createCompanyCommand)->persist();
            $company = Company::query()->findOrFail($companyId);

            $setEmergencyContactCommand = SetEmergencyContactCommand::from([
                'name' => $createCompanyCommand->emergencyContactName,
                'email' => $createCompanyCommand->emergencyContactEmail,
                'phone' => $createCompanyCommand->emergencyContactPhone,
                'relationship' => $createCompanyCommand->emergencyContactRelationship,
            ]);
            $companyUser = CompanyUser::query()->where(['company_id' => $companyId, 'user_id' => $createCompanyCommand->owner->getKey()])->sole();
            $fieldChanges = $setEmergencyContactCommand->changesFrom($companyUser);

            User::retrieve($createCompanyCommand->owner->getKey())
                ->setEmergencyContact($companyId, $setEmergencyContactCommand)
                ->persist();

            $consentId = Str::uuid7()->toString();
            Consent::retrieve($consentId)
                ->record(RecordConsentCommand::from([
                    'user' => $createCompanyCommand->owner,
                    'company' => $company,
                    'policyVersions' => config('lesily.policies'),
                    'ip' => $requestOrigin->ip,
                ]))
                ->persist();

            Subscription::retrieve(Str::uuid7()->toString())
                ->startTrial(StartTrialCommand::from([
                    'company' => $company,
                    'trialEndsAt' => CarbonImmutable::now()->addDays(CompanyAggregate::TRIAL_DAYS),
                ]))
                ->persist();

            $this->companyAudit->created($company, $createCompanyCommand->owner, $requestOrigin);
            $this->membershipAudit->emergencyContactSet($companyUser, $fieldChanges, $requestOrigin);
            $this->consentAudit->recorded($consentId, $createCompanyCommand->owner, $requestOrigin);
        });
    }

    /**
     * The code must match a stored country exactly — the column's collation
     * ignores case, so `lk` would otherwise find Sri Lanka.
     */
    protected function assertSupportedCountry(string $code): void
    {
        if (Country::query()->where('code', $code)->value('code') !== $code) {
            throw UnsupportedCountryException::notSupported();
        }
    }
}
