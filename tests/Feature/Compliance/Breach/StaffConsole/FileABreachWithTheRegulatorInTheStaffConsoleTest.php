<?php

namespace Tests\Feature\Compliance\Breach\StaffConsole;

use Filament\Actions\Action;
use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\Entities\BreachIncidentCompany;
use App\Compliance\Breach\Events\BreachFiledWithRegulator;
use App\Compliance\Breach\IO\Filament\Pages\ReviewBreachIncident;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Compliance\Breach\Exceptions\RegulatorAddressNotConfiguredException;

class FileABreachWithTheRegulatorInTheStaffConsoleTest extends BreachStaffConsoleTestCase
{
    protected const string FILED = 'The breach is filed with the regulator.';

    protected const string REGULATOR_ADDRESS = 'dpa@regulator.test';

    protected const string FILING_UNAVAILABLE = 'Filing with the regulator is unavailable: no regulator address is configured.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['platform.regulator_address' => self::REGULATOR_ADDRESS]);
    }

    // Sad
    #[Test]
    public function when_no_regulator_address_is_configured_then_staff_are_told_and_the_failure_is_kept_in_the_error_log(): void
    {
        // Given an incident on Contoso whose companies were notified, Contoso asking Lesily to file, no regulator address set, open on its page
        Exceptions::fake();
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->aFilingRequestBy($this->contosoCompany, $breachId);
        config(['platform.regulator_address' => '']);
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff file the breach for Contoso
        $testable->callAction($this->theFileButtonOf($this->contosoCompany));

        // Then staff are told filing is unavailable, the page reloads, nothing is filed, and the failure stays in the error log
        $this->assertBreachActionRefused($testable, $breachId, self::FILING_UNAVAILABLE);
        $this->assertNotFiledFromThePage($breachId, 0);
        $this->assertReportedExactly([RegulatorAddressNotConfiguredException::class]);
    }

    #[Test]
    public function when_the_company_was_filed_for_after_the_page_opened_then_the_filing_is_refused_and_the_page_reloads(): void
    {
        // Given an incident on Contoso whose companies were notified and Contoso asking Lesily to file, open on its page, then filed by another request
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->aFilingRequestBy($this->contosoCompany, $breachId);
        $testable = $this->reviewTheBreachIncident($breachId);
        $this->fileForTheRegulator($breachId, $this->contosoCompany);

        // When staff file the breach for Contoso from the page they had open
        $testable->callAction($this->theFileButtonOf($this->contosoCompany));

        // Then the refusal is shown, the page reloads, and the breach is filed only once
        $this->assertBreachActionRefused($testable, $breachId, 'Lesily has already filed this breach with the regulator for the company.');
        $this->assertNotFiledFromThePage($breachId, 1);
    }

    // Edge
    /**
     * @param  'not_asked'|'asked'|'filed'  $filingState
     */
    #[Test]
    #[DataProvider('provideFilingStatesAndFileOffer')]
    public function when_a_company_is_in_a_given_filing_state_then_file_is_offered_only_while_its_request_waits(string $filingState, bool $isOffered): void
    {
        // Given an incident whose companies were notified, Contoso's filing in that state
        $breachIncident = $this->anIncidentWhoseContosoFilingIs($filingState);

        // When staff open its page
        $testable = $this->reviewTheBreachIncident($breachIncident->getKey());

        // Then filing for Contoso is offered only while its request waits
        $isOffered ? $testable->assertActionVisible($this->theFileButtonOf($this->contosoCompany)) : $testable->assertActionDoesNotExist($this->theFileButtonOf($this->contosoCompany));
    }

    // Happy
    #[Test]
    public function when_staff_confirm_the_filing_then_it_is_filed_for_that_company_and_the_page_shows_it(): void
    {
        // Given an incident on Contoso and on the other company - named Fabrikam, so it is listed after Contoso,
        // and given its owner, who is told of the breach - both notified and both asking Lesily to file, open on its page
        $this->otherCompany->update(['name' => self::OTHER_COMPANY_NAME]);
        $this->anOwnerOf($this->otherCompany);
        $breachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        $this->aFilingRequestBy($this->contosoCompany, $breachId);
        $this->aFilingRequestBy($this->otherCompany, $breachId);
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff confirm filing the breach for Fabrikam
        $testable->callAction($this->theFileButtonOf($this->otherCompany));

        // Then the breach is filed for Fabrikam alone, Contoso's request still waits, the success is shown after a confirmation, and the page reloads
        $this->assertFiledFromThePage($testable, $breachId);
    }

    #[Test]
    public function when_staff_confirm_the_filing_then_its_audit_row_records_where_the_request_came_from(): void
    {
        // Given an incident on Contoso whose owner asked Lesily to file, open on its page from a known device,
        // Contoso's filing waiting for confirmation
        $this->fromADevice();
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->aFilingRequestBy($this->contosoCompany, $breachId);
        $snapshot = $this->theFilingConfirmationOnTheConsole($breachId);

        // When staff confirm the filing
        $response = $this->submitToTheConsole($snapshot, [], 'callMountedAction');

        // Then the filing's audit row names the staff member, the device and this request
        $this->assertEveryRowCameFrom($response, $this->platformAdmin, AuditEntry::STAFF_ROLE_CODE);
    }

    protected function theFileButtonOf(Company $company): TestAction
    {
        return TestAction::make('fileWithRegulator')->schemaComponent('company-'.$company->getKey(), schema: 'content');
    }

    protected function assertNotFiledFromThePage(string $breachId, int $filingsBefore): void
    {
        $this->assertSame($filingsBefore, LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachFiledWithRegulator::class)->count());
        $this->assertDatabaseMissing('audit_trail', ['action' => 'breach_filed_with_regulator', 'subject_id' => $breachId]);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function provideFilingStatesAndFileOffer(): array
    {
        return [
            'not asked' => ['not_asked', false],
            'asked' => ['asked', true],
            'filed' => ['filed', false],
        ];
    }

    /**
     * @param  'not_asked'|'asked'|'filed'  $filingState
     */
    protected function anIncidentWhoseContosoFilingIs(string $filingState): BreachIncidentRecord
    {
        $breachIncident = $this->anIncident()->companiesNotified()->createOne();
        $breachIncidentCompanyFactory = BreachIncidentCompany::factory()->forIncident($breachIncident, $this->contosoCompany);
        (match ($filingState) {
            'not_asked' => $breachIncidentCompanyFactory->notified(),
            'asked' => $breachIncidentCompanyFactory->filingRequested($this->owner->getKey()),
            'filed' => $breachIncidentCompanyFactory->filed($this->owner->getKey(), $this->platformAdmin->getKey()),
        })->createOne();

        return $breachIncident;
    }

    protected function assertFiledFromThePage(Testable $testable, string $breachId): void
    {
        $this->assertSame([$this->otherCompany->getKey()], LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachFiledWithRegulator::class)->get()->map(fn (EloquentStoredEvent $eloquentStoredEvent): mixed => $eloquentStoredEvent->event_properties['companyId'])->all());
        $this->assertDatabaseHas('audit_trail', ['action' => 'breach_filed_with_regulator', 'severity' => 'critical', 'subject_id' => $breachId]);
        $testable->assertActionVisible($this->theFileButtonOf($this->contosoCompany));
        $testable->assertActionExists($this->theFileButtonOf($this->otherCompany), fn (Action $action): bool => $action->isConfirmationRequired());
        $this->assertBreachActionSucceeded($testable, $breachId, self::FILED);
    }

    protected function theFilingConfirmationOnTheConsole(string $breachId): string
    {
        $pageSnapshot = $this->pageSnapshotFrom($this->openTheBreachIncidentAs($this->platformAdmin, $breachId), ReviewBreachIncident::class);

        return $this->updateSnapshotFrom($this->mountOnTheConsole($pageSnapshot, 'fileWithRegulator', ['schemaComponent' => 'content.company-'.$this->contosoCompany->getKey()]));
    }
}
