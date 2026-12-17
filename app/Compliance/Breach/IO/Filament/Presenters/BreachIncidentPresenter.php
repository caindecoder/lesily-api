<?php

namespace App\Compliance\Breach\IO\Filament\Presenters;

use Illuminate\Support\Str;
use App\Compliance\Breach\Entities\BreachAmendment;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\Entities\BreachIncidentCompany;

class BreachIncidentPresenter
{
    /**
     * @return array<string, int|string|null>
     */
    public function incidentFactsOf(BreachIncidentRecord $breachIncident): array
    {
        return [
            'Incident' => $breachIncident->getKey(),
            'Stage' => $breachIncident->stage->label(),
            'Severity' => $breachIncident->severity->label(),
            'Description' => $breachIncident->description,
            'Likely consequences' => $breachIncident->likely_consequences,
            'Measures' => $breachIncident->measures,
            'Discovered' => $breachIncident->date_discovered->format('Y-m-d'),
            'Deadline' => $breachIncident->deadline->format('Y-m-d'),
            'Deadline missed' => $breachIncident->deadline_missed_at?->format('Y-m-d'),
            'Recorded on' => $breachIncident->recorded_at->format('Y-m-d'),
            'Recorded by' => $breachIncident->recordedBy->name,
            'Companies notified on' => $breachIncident->companies_notified_at?->format('Y-m-d'),
        ];
    }

    /**
     * @return array{description: string, likelyConsequences: string, measures: string, dateDiscovered: string, severity: string, companies: array<int, array{companyId: string, dataTypes: list<string>, estimatedCount: ?int}>}
     */
    public function currentFactsOf(BreachIncidentRecord $breachIncident): array
    {
        return [
            'description' => $breachIncident->description,
            'likelyConsequences' => $breachIncident->likely_consequences,
            'measures' => $breachIncident->measures,
            'dateDiscovered' => $breachIncident->date_discovered->utc()->format('Y-m-d H:i:s'),
            'severity' => $breachIncident->severity->value,
            'companies' => $breachIncident->companies
                ->map(fn (BreachIncidentCompany $breachIncidentCompany): array => [
                    'companyId' => $breachIncidentCompany->company_id,
                    'dataTypes' => $breachIncidentCompany->data_types,
                    'estimatedCount' => $breachIncidentCompany->estimated_count,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<int, string>
     */
    public function filingsWaitingOf(BreachIncidentRecord $breachIncident): array
    {
        return $breachIncident->companies
            ->filter(fn (BreachIncidentCompany $breachIncidentCompany): bool => $breachIncidentCompany->filing_requested_at !== null && $breachIncidentCompany->filed_at === null)
            ->map(fn (BreachIncidentCompany $breachIncidentCompany): string => $breachIncidentCompany->company_id)
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{id: string, name: string, facts: array<string, int|string|null>}>
     */
    public function companiesOf(BreachIncidentRecord $breachIncident): array
    {
        return $breachIncident->companies
            ->sortBy(fn (BreachIncidentCompany $breachIncidentCompany): string => $breachIncidentCompany->company->name)
            ->map(fn (BreachIncidentCompany $breachIncidentCompany): array => [
                'id' => $breachIncidentCompany->company_id,
                'name' => $breachIncidentCompany->company->name,
                'facts' => [
                    'Data types' => implode(', ', $breachIncidentCompany->data_types),
                    'Estimated count' => $breachIncidentCompany->estimated_count,
                    'Notified on' => $breachIncidentCompany->notified_at?->format('Y-m-d'),
                    'Filing requested on' => $breachIncidentCompany->filing_requested_at?->format('Y-m-d'),
                    'Filing requested by' => $breachIncidentCompany->filingRequestedBy?->name,
                    'Filed on' => $breachIncidentCompany->filed_at?->format('Y-m-d'),
                ],
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function correctionsOf(BreachIncidentRecord $breachIncident): array
    {
        return $breachIncident->amendments
            ->map(fn (BreachAmendment $breachAmendment): array => [
                'Field' => Str::ucfirst(str_replace('_', ' ', $breachAmendment->field->value)),
                'Company' => $breachAmendment->company?->name,
                'Old value' => $this->wordsFor($breachAmendment->old_value),
                'New value' => $this->wordsFor($breachAmendment->new_value),
                'Reason' => $breachAmendment->reason,
                'Corrected by' => $breachAmendment->amendedBy->name,
                'Corrected on' => $breachAmendment->amended_at->format('Y-m-d'),
            ])
            ->all();
    }

    /**
     * The resolution or the false alarm, by the words the page shows; none while the incident is open.
     *
     * @return array<string, string|null>
     */
    public function outcomeOf(BreachIncidentRecord $breachIncident): array
    {
        if ($breachIncident->resolved_at !== null) {
            return [
                'Resolved on' => $breachIncident->resolved_at->format('Y-m-d'),
                'Resolved by' => $breachIncident->resolvedBy?->name,
                'Root cause' => $breachIncident->root_cause,
                'Remediation steps' => $breachIncident->remediation_steps,
                'Summary' => $breachIncident->resolution_summary,
            ];
        }

        if ($breachIncident->false_alarm_at !== null) {
            return [
                'Closed as a false alarm on' => $breachIncident->false_alarm_at->format('Y-m-d'),
                'Closed by' => $breachIncident->falseAlarmBy?->name,
                'Reason' => $breachIncident->false_alarm_reason,
                'Findings' => $breachIncident->false_alarm_findings,
            ];
        }

        return [];
    }

    protected function wordsFor(mixed $value): mixed
    {
        return is_array($value) ? implode(', ', $value) : $value;
    }
}
