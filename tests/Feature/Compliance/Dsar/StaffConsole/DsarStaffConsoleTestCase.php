<?php

namespace Tests\Feature\Compliance\Dsar\StaffConsole;

use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Database\Factories\DsarRequestRecordFactory;
use App\Compliance\Dsar\Entities\DsarRequestRecord;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Tests\Feature\PlatformAdmin\PlatformAdminTestCase;
use Tests\Feature\Compliance\Dsar\AssertsDsarStaffReads;

abstract class DsarStaffConsoleTestCase extends PlatformAdminTestCase
{
    use AssertsDsarStaffReads;

    protected const string TODAY = '2026-12-14 09:00:00';

    protected const string OVERDUE_ON = '2026-12-11';

    protected const string DUE_IN_THREE_DAYS_ON = '2026-12-17';

    protected const string DUE_IN_SIX_DAYS_ON = '2026-12-20';

    protected const string BREACH_FLAGGED_ON = '2026-12-12 09:00:00';

    protected const string DOWNLOAD_EXPIRED_ON = '2026-12-08 09:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(self::TODAY);
        $this->makeFreeTierCompany();
        config(['app.debug' => false]);
        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
    }

    protected function aRequestOnContoso(): DsarRequestRecordFactory
    {
        return DsarRequestRecord::factory()
            ->forSubject($this->company, $this->member)
            ->requestedBy($this->owner, 'owner');
    }

    protected function aRequestOnAnotherCompany(): DsarRequestRecordFactory
    {
        $otherCompany = $this->aCompanyOwnedByTheAdmin();
        $this->travelTo(self::TODAY);
        $subject = $this->aCompanyMember($otherCompany);

        return DsarRequestRecord::factory()
            ->forSubject($otherCompany, $subject)
            ->requestedBy($subject, 'employee');
    }

    /**
     * Where a staff request made by the test came from, as its audit row records it.
     */
    protected function consoleRequestOriginOf(TestResponse $response): RequestOrigin
    {
        $correlationId = $response->headers->get('Correlation-Id');
        $this->assertIsString($correlationId);

        return new RequestOrigin('127.0.0.1', 'Symfony', $correlationId);
    }
}
