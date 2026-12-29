<?php

namespace App\Companies\Aggregates;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Crypt;
use App\Companies\Enums\CompanyStatus;
use App\Companies\Events\CompanyCreated;
use App\Companies\Enums\ResettableSetting;
use App\Foundation\EventStore\AggregateRoot;
use App\Companies\Events\CompanySettingReset;
use App\Companies\Events\CompanyTrialExpired;
use App\Companies\Events\CompanyDetailsUpdated;
use App\Companies\Events\CompanySettingsCreated;
use App\Companies\Events\CompanySettingsUpdated;
use App\Companies\Events\CompanyOwnershipTransferred;
use App\Companies\Events\CompanyDataProtectionOfficerSet;
use App\Companies\UseCases\Commands\CreateCompanyCommand;
use App\Companies\UseCases\Commands\UpdateCompanyCommand;
use App\Companies\Exceptions\CompanyAlreadyExistsException;
use App\Companies\Events\CompanyDataProtectionOfficerRemoved;
use App\Companies\Events\CompanyOwnershipVerificationRecorded;
use App\Companies\UseCases\Commands\SetDataProtectionOfficerCommand;
use App\Companies\UseCases\Commands\TransferCompanyOwnershipCommand;
use App\Companies\UseCases\Commands\VerifyOwnershipTransferCaseCommand;

class Company extends AggregateRoot
{
    public const int TRIAL_DAYS = 30;

    protected ?CompanyStatus $companyStatus = null;

    protected ?string $name = null;

    public function create(CreateCompanyCommand $createCompanyCommand): static
    {
        if ($this->companyStatus !== null) {
            throw CompanyAlreadyExistsException::withId($this->uuid());
        }

        return $this->forCompany($this->uuid())
            ->recordThat(new CompanyCreated(
                name: $createCompanyCommand->name,
                brNumber: $createCompanyCommand->brNumber,
                epfNumber: $createCompanyCommand->epfNumber,
                country: $createCompanyCommand->country,
                ownerUserId: $createCompanyCommand->owner->getKey(),
                trialEndsAt: CarbonImmutable::now()->addDays(self::TRIAL_DAYS),
            ))
            ->recordThat(new CompanySettingsCreated(
                companyId: $this->uuid(),
                settingsId: Str::uuid7()->toString(),
            ));
    }

    /**
     * Update the editable details (UC-1-033). The details event fires only for a
     * name other than the company's own. A setting sent with its country's
     * default over an own value follows the country again (UC-1-058); the other
     * sent settings that differ become own values.
     */
    public function updateDetails(UpdateCompanyCommand $updateCompanyCommand, SettingsBaseline $settingsBaseline, string $updatedBy): static
    {
        if ($updateCompanyCommand->name !== null && $updateCompanyCommand->name !== $this->name) {
            $this->recordThat(new CompanyDetailsUpdated(
                name: $updateCompanyCommand->name,
                updatedBy: $updatedBy,
                updatedAt: CarbonImmutable::now(),
            ));
        }

        foreach ($settingsBaseline->settingsFollowingAgain($updateCompanyCommand->settingsSent()) as $resettableSetting) {
            $this->recordReset($resettableSetting, $updatedBy);
        }

        /** @var array{timezone?: string, fiscal_year_start_month?: int, working_days_per_week?: int, default_work_hours_per_day?: float} $ownValues */
        $ownValues = $settingsBaseline->ownValueChanges($updateCompanyCommand->settingsSent());

        if ($ownValues !== []) {
            $this->recordThat(new CompanySettingsUpdated(
                timezone: $ownValues['timezone'] ?? null,
                fiscalYearStartMonth: $ownValues['fiscal_year_start_month'] ?? null,
                workingDaysPerWeek: $ownValues['working_days_per_week'] ?? null,
                defaultWorkHoursPerDay: $ownValues['default_work_hours_per_day'] ?? null,
                updatedBy: $updatedBy,
                updatedAt: CarbonImmutable::now(),
            ));
        }

        return $this;
    }

    /**
     * Put one setting back on its country's default (UC-1-058); a setting that
     * already follows records nothing.
     */
    public function resetSetting(ResettableSetting $resettableSetting, SettingsBaseline $settingsBaseline, string $resetBy): static
    {
        if (! $settingsBaseline->hasOwnValue($resettableSetting)) {
            return $this;
        }

        return $this->recordReset($resettableSetting, $resetBy);
    }

    protected function recordReset(ResettableSetting $resettableSetting, string $resetBy): static
    {
        return $this->recordThat(new CompanySettingReset(
            setting: $resettableSetting->value,
            resetBy: $resetBy,
            resetAt: CarbonImmutable::now(),
        ));
    }

    /**
     * Record or replace the company's data protection officer (UC-1-146) — the values
     * encrypted before they reach the stream. Guardless: the interactor decides the no-op.
     */
    public function setDataProtectionOfficer(SetDataProtectionOfficerCommand $setDataProtectionOfficerCommand, string $setBy): static
    {
        return $this->recordThat(new CompanyDataProtectionOfficerSet(
            encryptedName: Crypt::encryptString($setDataProtectionOfficerCommand->name),
            encryptedEmail: Crypt::encryptString($setDataProtectionOfficerCommand->email),
            encryptedPhone: $setDataProtectionOfficerCommand->phone === null ? null : Crypt::encryptString($setDataProtectionOfficerCommand->phone),
            setBy: $setBy,
            setAt: CarbonImmutable::now(),
        ));
    }

    public function removeDataProtectionOfficer(string $removedBy): static
    {
        return $this->recordThat(new CompanyDataProtectionOfficerRemoved(
            removedBy: $removedBy,
            removedAt: CarbonImmutable::now(),
        ));
    }

    public function trialExpire(): static
    {
        if ($this->companyStatus !== CompanyStatus::Trial) {
            return $this;
        }

        return $this->recordThat(new CompanyTrialExpired);
    }

    /**
     * Record the ownership move (UC-1-028 / UC-1-093). Guardless — eligibility
     * and staleness are decided at the interactor seam under row locks (T2
     * precedent), which supplies previousOwnerUserId from the locked read.
     */
    public function transferOwnership(TransferCompanyOwnershipCommand $transferCompanyOwnershipCommand, string $previousOwnerUserId): static
    {
        return $this->recordThat(new CompanyOwnershipTransferred(
            previousOwnerUserId: $previousOwnerUserId,
            newOwnerUserId: $transferCompanyOwnershipCommand->newOwnerUserId,
            transferredBy: $transferCompanyOwnershipCommand->transferredBy->getKey(),
            source: $transferCompanyOwnershipCommand->source->value,
            caseId: $transferCompanyOwnershipCommand->case?->getKey(),
        ));
    }

    /**
     * Record how the identity behind a support-assisted handover was proven
     * (UC-1-113). Guardless — the open-only case guard lives at the interactor
     * seam (T2 precedent). Artefact METADATA only, never the prose notes
     * (spec §2 invariant: the Command projects entries to the closed shape).
     */
    public function recordOwnershipVerification(VerifyOwnershipTransferCaseCommand $verifyOwnershipTransferCaseCommand, string $verifiedBy): static
    {
        return $this->recordThat(new CompanyOwnershipVerificationRecorded(
            caseId: $verifyOwnershipTransferCaseCommand->caseId,
            verifiedBy: $verifiedBy,
            artefacts: $verifyOwnershipTransferCaseCommand->artefactMetadata(),
            verifiedAt: CarbonImmutable::now(),
        ));
    }

    protected function applyCompanyCreated(CompanyCreated $companyCreated): void
    {
        $this->companyStatus = CompanyStatus::Trial;
        $this->name = $companyCreated->name;
    }

    protected function applyCompanyDetailsUpdated(CompanyDetailsUpdated $companyDetailsUpdated): void
    {
        $this->name = $companyDetailsUpdated->name;
    }

    protected function applyCompanyTrialExpired(CompanyTrialExpired $companyTrialExpired): void
    {
        $this->companyStatus = CompanyStatus::TrialExpired;
    }
}
