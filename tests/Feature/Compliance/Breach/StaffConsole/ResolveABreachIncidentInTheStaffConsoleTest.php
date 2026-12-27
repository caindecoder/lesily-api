<?php

namespace Tests\Feature\Compliance\Breach\StaffConsole;

use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use PHPUnit\Framework\Attributes\Test;
use App\Compliance\Breach\Enums\BreachStage;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Compliance\Breach\Events\BreachResolved;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\IO\Filament\Pages\ReviewBreachIncident;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class ResolveABreachIncidentInTheStaffConsoleTest extends BreachStaffConsoleTestCase
{
    protected const string RESOLVED = 'The breach incident is resolved.';

    protected const string ROOT_CAUSE = 'A payroll export job sent files without checking the recipient.';

    protected const string REMEDIATION_STEPS = 'Exports now need a second person to confirm the recipient.';

    protected const string SUMMARY = 'One file reached one outside person, who deleted it.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-05-05T09:00:00Z'));
    }

    // Sad
    #[Test]
    public function when_staff_resolve_without_a_root_cause_then_the_field_shows_why_and_nothing_changes(): void
    {
        // Given an incident on Contoso whose companies were notified, open on its page
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff resolve it without a root cause
        $testable->callAction('resolveIncident', data: ['rootCause' => '', 'remediationSteps' => self::REMEDIATION_STEPS, 'summary' => self::SUMMARY]);

        // Then the field shows why, and the incident stays open
        $testable->assertHasActionErrors(['rootCause' => 'The root cause field is required.']);
        $this->assertNotResolved($breachId);
    }

    #[Test]
    public function when_the_deadline_has_not_passed_then_the_refusal_is_shown_and_the_page_reloads(): void
    {
        // Given an incident on Contoso whose companies were notified, its 72-hour deadline still ahead, open on its page
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff resolve it with every field
        $testable->callAction('resolveIncident', data: $this->aResolutionForm());

        // Then the refusal is shown, the page reloads, and the incident stays open
        $this->assertBreachActionRefused($testable, $breachId, 'A breach incident is resolved only after its 72-hour deadline has passed.');
        $this->assertNotResolved($breachId);
    }

    // Edge
    /**
     * @param  'recorded'|'companies_notified'|'resolved'|'false_alarm'  $stage
     */
    #[Test]
    #[DataProvider('provideStagesAndResolveOffer')]
    public function when_the_incident_is_in_a_given_stage_then_resolve_is_offered_only_after_the_notices(string $stage, bool $isOffered): void
    {
        // Given an incident at that stage
        $breachIncident = $this->anIncidentAt($stage, $this->aPlatformAdmin());

        // When staff open its page
        $testable = $this->reviewTheBreachIncident($breachIncident->getKey());

        // Then resolving it is offered only once its companies are notified
        $isOffered ? $testable->assertActionVisible('resolveIncident') : $testable->assertActionHidden('resolveIncident');
    }

    #[Test]
    public function when_staff_resolve_with_spaces_around_each_text_then_they_are_stored_without_them(): void
    {
        // Given an incident on Contoso whose companies were notified, now past its 72-hour deadline, open on its page
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff confirm resolving it, typing spaces around its root cause, remediation steps and summary
        $testable->callAction('resolveIncident', data: [
            'rootCause' => $this->withSpacesAround(self::ROOT_CAUSE),
            'remediationSteps' => $this->withSpacesAround(self::REMEDIATION_STEPS),
            'summary' => $this->withSpacesAround(self::SUMMARY),
        ]);

        // Then the incident is resolved with each text as typed between the spaces, and the page reloads
        $this->assertResolvedFromThePage($testable, $breachId);
    }

    // Happy
    #[Test]
    public function when_staff_resolve_with_every_field_then_the_incident_is_resolved_as_entered_and_the_page_shows_it(): void
    {
        // Given an incident on Contoso whose companies were notified, now past its 72-hour deadline, open on its page
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff confirm resolving it with its root cause, remediation steps and summary
        $testable->callAction('resolveIncident', data: $this->aResolutionForm());

        // Then the incident is resolved as entered, the success is shown after a confirmation, and the page reloads
        $this->assertResolvedFromThePage($testable, $breachId);
    }

    #[Test]
    public function when_staff_resolve_then_its_audit_row_records_where_the_request_came_from(): void
    {
        // Given an incident on Contoso whose companies were notified, now past its 72-hour deadline, open on its page
        // from a known device, its resolve form open
        $this->fromADevice();
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));
        $snapshot = $this->mountedOnTheConsole($this->openTheBreachIncidentAs($this->platformAdmin, $breachId), ReviewBreachIncident::class, 'resolveIncident');

        // When staff submit the form with every field
        $response = $this->submitTheMountedForm($snapshot, $this->aResolutionForm());

        // Then the resolution's audit row names the staff member, the device and this request
        $this->assertEveryRowCameFrom($response, $this->platformAdmin, AuditEntry::STAFF_ROLE_CODE);
    }

    protected function assertNotResolved(string $breachId): void
    {
        $this->assertSame(0, LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachResolved::class)->count());
        $this->assertSame(BreachStage::CompaniesNotified, BreachIncidentRecord::query()->findOrFail($breachId)->stage);
    }

    /**
     * @return array<string, string>
     */
    protected function aResolutionForm(): array
    {
        return ['rootCause' => self::ROOT_CAUSE, 'remediationSteps' => self::REMEDIATION_STEPS, 'summary' => self::SUMMARY];
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function provideStagesAndResolveOffer(): array
    {
        return [
            'recorded' => ['recorded', false],
            'companies notified' => ['companies_notified', true],
            'resolved' => ['resolved', false],
            'false alarm' => ['false_alarm', false],
        ];
    }

    protected function assertResolvedFromThePage(Testable $testable, string $breachId): void
    {
        $breachIncident = BreachIncidentRecord::query()->findOrFail($breachId);
        $this->assertSame([BreachStage::Resolved, self::ROOT_CAUSE, self::REMEDIATION_STEPS, self::SUMMARY, 1], [$breachIncident->stage, $breachIncident->root_cause, $breachIncident->remediation_steps, $breachIncident->resolution_summary, LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachResolved::class)->count()]);
        $this->assertDatabaseHas('audit_trail', ['action' => 'breach_resolved', 'severity' => 'critical', 'subject_id' => $breachId]);
        $testable->assertActionExists('resolveIncident', fn (Action $action): bool => $action->isConfirmationRequired());
        $this->assertBreachActionSucceeded($testable, $breachId, self::RESOLVED);
    }
}
