<?php

namespace Tests\Feature\Compliance\Breach;

use Closure;
use DomainException;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Compliance\Breach\Aggregates\BreachIncident;
use App\Compliance\Breach\UseCases\Commands\AmendBreachCommand;
use App\Compliance\Breach\UseCases\Commands\ResolveBreachCommand;
use App\Compliance\Breach\Exceptions\BreachFilingNotOpenException;
use App\Compliance\Breach\UseCases\Commands\AddBreachCompanyCommand;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Compliance\Breach\Exceptions\BreachAmendmentRefusedException;
use App\Compliance\Breach\Exceptions\BreachFalseAlarmRefusedException;
use App\Compliance\Breach\Exceptions\BreachResolutionRefusedException;
use App\Compliance\Breach\Exceptions\LateBreachCompanyRefusedException;
use App\Compliance\Breach\UseCases\Commands\RequestBreachFilingCommand;
use App\Compliance\Breach\Exceptions\BreachIncidentNotRecordedException;
use App\Compliance\Breach\UseCases\Commands\MarkBreachFalseAlarmCommand;

/**
 * The close's finality at the domain seam (conv-plan §2.14 Rule C): every
 * interactor refuses a resolved incident on its locked row first, so the
 * aggregate's own resolved arms are unreachable via HTTP — they protect future
 * callers and replay integrity, and are provable only at this seam.
 */
class ResolveBreachIncidentOnceTest extends BreachIncidentsTestCase
{
    // Sad
    /**
     * @param  class-string<DomainException>  $refusal
     */
    #[Test]
    #[DataProvider('provideCommandsAfterTheClose')]
    public function when_a_resolved_incident_takes_another_command_then_the_aggregate_refuses_it(Closure $command, string $refusal, string $message): void
    {
        // Given an incident company A was notified of, resolved after its deadline
        $breachId = $this->aResolvedIncident();
        $eventsBefore = LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->count();

        // When the aggregate is given another command
        try {
            $command($this, $breachId);
            $this->fail('A resolved breach incident must accept no further command.');
        } catch (DomainException $domainException) {
            // Then it is refused with the reason named, and nothing more is recorded
            $this->assertInstanceOf($refusal, $domainException);
            $this->assertSame($message, $domainException->getMessage());
            $this->assertSame($eventsBefore, LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->count());
        }
    }

    /**
     * @return array<string, array{Closure(self, string): BreachIncident, class-string<DomainException>, string}>
     */
    public static function provideCommandsAfterTheClose(): array
    {
        return [
            'resolve it again' => [
                fn (self $resolveBreachIncidentOnceTest, string $breachId) => BreachIncident::retrieve($breachId)->resolve($resolveBreachIncidentOnceTest->aResolutionFor($breachId), $resolveBreachIncidentOnceTest->platformAdmin)->persist(),
                BreachResolutionRefusedException::class,
                'A resolved breach incident cannot be resolved again.',
            ],
            'mark it a false alarm' => [
                fn (self $resolveBreachIncidentOnceTest, string $breachId) => BreachIncident::retrieve($breachId)->markFalseAlarm(MarkBreachFalseAlarmCommand::from([
                    'breachId' => $breachId,
                    'reason' => 'monitoring misconfiguration',
                    'findings' => 'The alert fired on the company\'s own test export.',
                ]), $resolveBreachIncidentOnceTest->platformAdmin)->persist(),
                BreachFalseAlarmRefusedException::class,
                'A resolved breach incident cannot be marked a false alarm.',
            ],
            'notify its companies again' => [
                fn (self $resolveBreachIncidentOnceTest, string $breachId) => BreachIncident::retrieve($breachId)->notifyCompanies($resolveBreachIncidentOnceTest->platformAdmin, [
                    $resolveBreachIncidentOnceTest->contosoCompany->getKey() => ['description' => 'A payroll export was emailed to the wrong recipient.'],
                ])->persist(),
                BreachIncidentNotRecordedException::class,
                'Only a recorded breach incident can have its companies notified; this incident is resolved.',
            ],
            'correct it' => [
                fn (self $resolveBreachIncidentOnceTest, string $breachId) => BreachIncident::retrieve($breachId)->amend(AmendBreachCommand::from([
                    'breachId' => $breachId,
                    'reason' => 'The description named the wrong export.',
                    'description' => 'A payroll export was emailed to two wrong recipients.',
                ]), $resolveBreachIncidentOnceTest->platformAdmin)->persist(),
                BreachAmendmentRefusedException::class,
                'A resolved breach incident cannot be amended.',
            ],
            'add a late company' => [
                fn (self $resolveBreachIncidentOnceTest, string $breachId) => BreachIncident::retrieve($breachId)->addLateCompany(AddBreachCompanyCommand::from([
                    'breachId' => $breachId,
                    'companyId' => $resolveBreachIncidentOnceTest->otherCompany,
                    'dataTypes' => ['payroll'],
                    'estimatedCount' => 12,
                    'reason' => 'The export also reached this company.',
                ]), $resolveBreachIncidentOnceTest->platformAdmin, ['description' => 'A payroll export was emailed to the wrong recipient.'])->persist(),
                LateBreachCompanyRefusedException::class,
                'A company cannot be added to a resolved breach incident.',
            ],
            'ask Lesily to file it' => [
                fn (self $resolveBreachIncidentOnceTest, string $breachId) => BreachIncident::retrieve($breachId)->requestFiling(
                    RequestBreachFilingCommand::from(['breachId' => $breachId, 'company' => $resolveBreachIncidentOnceTest->contosoCompany]),
                    $resolveBreachIncidentOnceTest->owner,
                )->persist(),
                BreachFilingNotOpenException::class,
                'A resolved breach incident takes no filing request.',
            ],
            'file it with the regulator' => [
                fn (self $resolveBreachIncidentOnceTest, string $breachId) => BreachIncident::retrieve($breachId)
                    ->fileWithRegulator($resolveBreachIncidentOnceTest->aFilingCommandFor($breachId, $resolveBreachIncidentOnceTest->contosoCompany), $resolveBreachIncidentOnceTest->platformAdmin, $resolveBreachIncidentOnceTest->aRegulatorFiling())
                    ->persist(),
                BreachFilingNotOpenException::class,
                'A resolved breach incident is not filed with the regulator.',
            ],
        ];
    }

    protected function aResolvedIncident(): string
    {
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->travelTo(CarbonImmutable::parse('2026-05-08T10:00:00Z'));
        BreachIncident::retrieve($breachId)->resolve($this->aResolutionFor($breachId), $this->platformAdmin)->persist();

        return $breachId;
    }

    protected function aResolutionFor(string $breachId): ResolveBreachCommand
    {
        return ResolveBreachCommand::from([
            'breachId' => $breachId,
            'rootCause' => 'A payroll export job sent files without checking the recipient.',
            'remediationSteps' => 'Exports now need a second person to confirm the recipient.',
            'summary' => 'One file reached one outside person, who deleted it.',
        ]);
    }
}
