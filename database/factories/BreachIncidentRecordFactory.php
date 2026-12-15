<?php

namespace Database\Factories;

use App\Models\User;
use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use App\Compliance\Breach\Enums\BreachStage;
use App\Compliance\Breach\Enums\BreachSeverity;
use Illuminate\Database\Eloquent\Factories\Factory;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\Entities\BreachIncidentCompany;

/**
 * @extends Factory<BreachIncidentRecord>
 */
class BreachIncidentRecordFactory extends Factory
{
    protected $model = BreachIncidentRecord::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $discoveredAt = CarbonImmutable::parse('2026-05-04 14:00:00');

        return [
            'stage' => BreachStage::Recorded,
            'severity' => BreachSeverity::High,
            'description' => 'A payroll export was emailed to the wrong recipient.',
            'likely_consequences' => 'Salary and bank details may be read by one outside person.',
            'measures' => 'The recipient was asked to delete the file.',
            'date_discovered' => $discoveredAt,
            'deadline' => $discoveredAt->addHours(72),
            'recorded_at' => $discoveredAt,
            'recorded_by' => User::factory(),
            'deadline_missed_at' => null,
            'companies_notified_at' => null,
            'resolved_at' => null,
            'resolved_by' => null,
            'root_cause' => null,
            'remediation_steps' => null,
            'resolution_summary' => null,
            'false_alarm_at' => null,
            'false_alarm_by' => null,
            'false_alarm_reason' => null,
            'false_alarm_findings' => null,
        ];
    }

    public function identifiedAs(string $id): static
    {
        return $this->state(['id' => $id]);
    }

    public function dueAt(string $deadline): static
    {
        $notificationDeadline = CarbonImmutable::parse($deadline);

        return $this->state([
            'date_discovered' => $notificationDeadline->subHours(72),
            'deadline' => $notificationDeadline,
            'recorded_at' => $notificationDeadline->subHours(72),
        ]);
    }

    public function ofSeverity(BreachSeverity $breachSeverity): static
    {
        return $this->state(['severity' => $breachSeverity]);
    }

    public function describedAs(string $description): static
    {
        return $this->state(['description' => $description]);
    }

    public function recordedBy(User $platformAdmin): static
    {
        return $this->state(['recorded_by' => $platformAdmin->getKey()]);
    }

    public function companiesNotified(): static
    {
        return $this->state(fn (array $attributes): array => [
            'stage' => BreachStage::CompaniesNotified,
            'companies_notified_at' => CarbonImmutable::parse($attributes['date_discovered'])->addDay(),
        ]);
    }

    public function deadlineMissed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'deadline_missed_at' => CarbonImmutable::parse($attributes['deadline'])->addDay()->startOfDay(),
        ]);
    }

    public function resolved(): static
    {
        return $this->companiesNotified()->state(fn (array $attributes): array => [
            'stage' => BreachStage::Resolved,
            'resolved_at' => CarbonImmutable::parse($attributes['date_discovered'])->addDays(5),
            'resolved_by' => $attributes['recorded_by'],
            'root_cause' => 'An export had no recipient check.',
            'remediation_steps' => 'Exports now need a second person to confirm the recipient.',
            'resolution_summary' => 'The file was deleted; no further reading was found.',
        ]);
    }

    public function falseAlarm(): static
    {
        return $this->state(fn (array $attributes): array => [
            'stage' => BreachStage::FalseAlarm,
            'false_alarm_at' => CarbonImmutable::parse($attributes['date_discovered'])->addDay(),
            'false_alarm_by' => $attributes['recorded_by'],
            'false_alarm_reason' => 'The recipient was the company\'s own payroll address.',
            'false_alarm_findings' => 'No data left the company.',
        ]);
    }

    public function closedBy(User $platformAdmin): static
    {
        return $this->state(fn (array $attributes): array => [
            'resolved_by' => $attributes['resolved_at'] === null ? null : $platformAdmin->getKey(),
            'false_alarm_by' => $attributes['false_alarm_at'] === null ? null : $platformAdmin->getKey(),
        ]);
    }

    /**
     * @param  list<string>  $dataTypes
     */
    public function withCompany(Company $company, array $dataTypes, ?int $estimatedCount): static
    {
        return $this->afterCreating(fn (BreachIncidentRecord $breachIncident) => BreachIncidentCompany::factory()
            ->forIncident($breachIncident, $company)
            ->withFigures($dataTypes, $estimatedCount)
            ->create());
    }
}
