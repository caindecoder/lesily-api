<?php

namespace Tests\Feature\Foundation\AuditTrail\StaffConsole;

use App\Models\User;
use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use Tests\Feature\PlatformAdmin\PlatformAdminTestCase;

abstract class AuditTrailStaffConsoleTestCase extends PlatformAdminTestCase
{
    protected const string MADE_AT = '2026-12-01 09:00:00';

    protected const string PLATFORM_BY_STAFF_AT = '2026-12-02 10:00:00';

    protected const string CONTOSO_BY_ITS_ADMIN_AT = '2026-12-03 10:00:00';

    protected const string OTHER_COMPANY_BY_ITS_MEMBER_AT = '2026-12-04 10:00:00';

    protected const string CONTOSO_BY_STAFF_AT = '2026-12-05 10:00:00';

    protected const string PLATFORM_BY_THE_SECOND_STAFF_MEMBER_AT = '2026-12-06 10:00:00';

    protected const string PLATFORM_BY_THE_SYSTEM_AT = '2026-12-07 10:00:00';

    protected const string FIRST_INVOICE_ID = '019b2f4e-0000-7000-8000-000000000101';

    protected const string SECOND_INVOICE_ID = '019b2f4e-0000-7000-8000-000000000102';

    protected Company $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(self::MADE_AT);
        $this->makeFreeTierCompany();
        $this->otherCompany = Company::factory()->create();
    }

    protected function aSecondPlatformAdmin(): User
    {
        $platformAdmin = User::factory()->create();
        $this->allowlist([$this->platformAdmin->getKey(), $platformAdmin->getKey()]);

        return $platformAdmin;
    }

    /**
     * Six rows newer than Contoso's own, created in an order the newest-first sort disagrees with.
     *
     * @return array<string, AuditEntry>
     */
    protected function theMixedAuditTrail(): array
    {
        $platformAdmin = $this->aSecondPlatformAdmin();
        $member = $this->aCompanyMember($this->otherCompany);

        return [
            'contoso by staff' => AuditEntry::factory()->forCompany($this->company)->byStaff($this->platformAdmin)
                ->ofAction(AuditAction::CompanyViewed, AuditSubjectType::Company)->concerning($this->company->getKey())
                ->describedAs('Platform admin viewed a company.')->recordedAt(CarbonImmutable::parse(self::CONTOSO_BY_STAFF_AT))->create(),
            'platform by the system' => AuditEntry::factory()->platformLevel()->system()
                ->ofAction(AuditAction::BreachDeadlineMissed, AuditSubjectType::BreachIncident)
                ->describedAs('A data breach passed its 72-hour deadline.')->recordedAt(CarbonImmutable::parse(self::PLATFORM_BY_THE_SYSTEM_AT))->create(),
            'platform by staff' => AuditEntry::factory()->platformLevel()->byStaff($this->platformAdmin)
                ->ofAction(AuditAction::BreachRecorded, AuditSubjectType::BreachIncident)->withSeverity('critical')
                ->describedAs('Platform admin recorded a data breach.')->recordedAt(CarbonImmutable::parse(self::PLATFORM_BY_STAFF_AT))->create(),
            'other company by its member' => AuditEntry::factory()->forCompany($this->otherCompany)->byMember($member, 'employee')
                ->ofAction(AuditAction::CompanyDetailsUpdated, AuditSubjectType::Company)->concerning($this->otherCompany->getKey())
                ->describedAs('Company details updated.')->recordedAt(CarbonImmutable::parse(self::OTHER_COMPANY_BY_ITS_MEMBER_AT))->create(),
            'platform by the second staff member' => AuditEntry::factory()->platformLevel()->byStaff($platformAdmin)
                ->ofAction(AuditAction::CompanyListViewed, AuditSubjectType::CompanyList)
                ->describedAs('Platform admin viewed a page of the company list.')->recordedAt(CarbonImmutable::parse(self::PLATFORM_BY_THE_SECOND_STAFF_MEMBER_AT))->create(),
            'contoso by its admin' => AuditEntry::factory()->forCompany($this->company)->byMember($this->admin, 'admin')
                ->ofAction(AuditAction::MemberRemoved, AuditSubjectType::User)->concerning($this->member->getKey())
                ->describedAs('Member removed.')->recordedAt(CarbonImmutable::parse(self::CONTOSO_BY_ITS_ADMIN_AT))->create(),
        ];
    }

    /**
     * @return array<string, AuditEntry>
     */
    protected function twoInvoicesReviewed(): array
    {
        return [
            'first invoice' => AuditEntry::factory()->forCompany($this->company)->byStaff($this->platformAdmin)
                ->ofAction(AuditAction::AdminReviewed, AuditSubjectType::Invoice)->concerning(self::FIRST_INVOICE_ID)
                ->describedAs('Platform admin reviewed invoice INV-2026-000101.')->recordedAt(CarbonImmutable::parse(self::CONTOSO_BY_STAFF_AT))->create(),
            'second invoice' => AuditEntry::factory()->forCompany($this->company)->byStaff($this->platformAdmin)
                ->ofAction(AuditAction::AdminReviewed, AuditSubjectType::Invoice)->concerning(self::SECOND_INVOICE_ID)
                ->describedAs('Platform admin reviewed invoice INV-2026-000102.')->recordedAt(CarbonImmutable::parse(self::PLATFORM_BY_THE_SYSTEM_AT))->create(),
        ];
    }

    /**
     * Fifteen platform rows a day after Contoso's â€” one full page above Contoso's own four.
     */
    protected function aFullPageOfRows(): void
    {
        AuditEntry::factory()->count(self::PAGE_SIZE)->platformLevel()->system()->recordedAt(CarbonImmutable::parse(self::MADE_AT)->addDay())->create();
    }
}
