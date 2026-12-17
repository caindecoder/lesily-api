<?php

namespace App\Compliance\Breach\IO\Filament\Pages;

use Filament\Pages\Page;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use App\Compliance\Breach\Enums\BreachStage;
use Filament\Infolists\Components\TextEntry;
use Filament\Forms\Components\DateTimePicker;
use Illuminate\Validation\ValidationException;
use App\Compliance\Breach\Enums\BreachSeverity;
use App\Companies\IO\Filament\Pages\ViewCompanyDetail;
use App\Companies\IO\Filament\Components\CompanyPicker;
use App\Compliance\Breach\Exceptions\NothingToAmendException;
use App\Compliance\Breach\UseCases\Commands\AmendBreachCommand;
use App\Compliance\Breach\UseCases\Commands\RecordBreachCommand;
use App\Compliance\Breach\UseCases\Commands\ResolveBreachCommand;
use App\Compliance\Breach\Exceptions\BreachFilingNotOpenException;
use App\Compliance\Breach\UseCases\Commands\AddBreachCompanyCommand;
use App\Compliance\Breach\Exceptions\BreachAmendmentRefusedException;
use App\Compliance\Breach\UseCases\Interactors\AmendBreachInteractor;
use App\Compliance\Breach\Exceptions\BreachFalseAlarmRefusedException;
use App\Compliance\Breach\Exceptions\BreachResolutionRefusedException;
use App\Compliance\Breach\IO\Filament\Components\BreachDataTypePicker;
use App\Compliance\Breach\Exceptions\LateBreachCompanyRefusedException;
use App\Compliance\Breach\UseCases\Commands\ReviewBreachAsAdminCommand;
use App\Compliance\Breach\UseCases\Interactors\ResolveBreachInteractor;
use App\Compliance\Breach\Exceptions\BreachIncidentNotRecordedException;
use App\Compliance\Breach\UseCases\Commands\MarkBreachFalseAlarmCommand;
use App\Compliance\Breach\IO\Filament\Presenters\BreachIncidentPresenter;
use App\Compliance\Breach\UseCases\Commands\NotifyBreachCompaniesCommand;
use App\Compliance\Breach\UseCases\Interactors\AddBreachCompanyInteractor;
use App\Foundation\Auth\IO\Filament\Concerns\ActsAsTheSignedInStaffMember;
use App\Compliance\Breach\UseCases\Commands\FileBreachWithRegulatorCommand;
use App\Compliance\Breach\Exceptions\RegulatorAddressNotConfiguredException;
use App\Compliance\Breach\UseCases\Interactors\ReviewBreachAsAdminInteractor;
use App\Compliance\Breach\UseCases\Interactors\MarkBreachFalseAlarmInteractor;
use App\Compliance\Breach\UseCases\Interactors\NotifyBreachCompaniesInteractor;
use App\Compliance\Breach\UseCases\Interactors\FileBreachWithRegulatorInteractor;

class ReviewBreachIncident extends Page
{
    use ActsAsTheSignedInStaffMember;

    protected static ?string $slug = 'breach-incidents/{breachIncident}';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Breach incident';

    #[Locked]
    public string $breachIncidentId;

    /** @var array<string, int|string|null> */
    #[Locked]
    public array $incident;

    /** @var array<string, int|string|null> */
    #[Locked]
    public array $outcome;

    /** @var array<int, array{id: string, name: string, facts: array<string, int|string|null>}> */
    #[Locked]
    public array $companies;

    #[Locked]
    public ?int $totalPeople;

    /** @var array<int, array<string, mixed>> */
    #[Locked]
    public array $corrections;

    #[Locked]
    public string $stage;

    /** @var array{description: string, likelyConsequences: string, measures: string, dateDiscovered: string, severity: string, companies: array<int, array{companyId: string, dataTypes: list<string>, estimatedCount: ?int}>} */
    #[Locked]
    public array $currentFacts;

    /** @var array<int, string> */
    #[Locked]
    public array $filingsWaiting;

    public function mount(string $breachIncident): void
    {
        $reviewBreachAsAdminCommand = ReviewBreachAsAdminCommand::validateAndCreate(['breachIncident' => $breachIncident]);
        $reviewedBreachIncident = app(ReviewBreachAsAdminInteractor::class)
            ->execute($reviewBreachAsAdminCommand, $this->platformAdmin(), $this->requestOrigin());

        $breachIncidentPresenter = new BreachIncidentPresenter;

        $this->breachIncidentId = $reviewedBreachIncident->getKey();
        $this->incident = $breachIncidentPresenter->incidentFactsOf($reviewedBreachIncident);
        $this->companies = $breachIncidentPresenter->companiesOf($reviewedBreachIncident);
        $this->totalPeople = $reviewedBreachIncident->totalEstimatedCount();
        $this->outcome = $breachIncidentPresenter->outcomeOf($reviewedBreachIncident);
        $this->corrections = $breachIncidentPresenter->correctionsOf($reviewedBreachIncident);
        $this->stage = $reviewedBreachIncident->stage->value;
        $this->currentFacts = $breachIncidentPresenter->currentFactsOf($reviewedBreachIncident);
        $this->filingsWaiting = $breachIncidentPresenter->filingsWaitingOf($reviewedBreachIncident);
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->notifyCompaniesButton(),
            $this->resolveIncidentButton(),
            $this->markFalseAlarmButton(),
            $this->amendBreachButton(),
            $this->addLateCompanyButton(),
        ];
    }

    protected function notifyCompaniesButton(): Action
    {
        return Action::make('notifyCompanies')
            ->label('Notify affected companies')
            ->visible(fn (): bool => $this->stage === BreachStage::Recorded->value)
            ->requiresConfirmation()
            ->action(fn () => $this->notifyCompanies());
    }

    protected function resolveIncidentButton(): Action
    {
        return Action::make('resolveIncident')
            ->label('Resolve')
            ->visible(fn (): bool => $this->isAfterTheNotices())
            ->requiresConfirmation()
            ->schema([
                Textarea::make('rootCause')->label('Root cause'),
                Textarea::make('remediationSteps')->label('Remediation steps'),
                Textarea::make('summary')->label('Summary'),
            ])
            ->action(fn (array $data) => $this->resolveIncident($data));
    }

    protected function markFalseAlarmButton(): Action
    {
        return Action::make('markFalseAlarm')
            ->label('Mark as false alarm')
            ->visible(fn (): bool => $this->stage === BreachStage::Recorded->value)
            ->requiresConfirmation()
            ->schema([
                Textarea::make('reason')->label('Why it is a false alarm'),
                Textarea::make('findings')->label('What was found'),
            ])
            ->action(fn (array $data) => $this->markFalseAlarm($data));
    }

    protected function amendBreachButton(): Action
    {
        return Action::make('amendBreach')
            ->label('Correct the incident')
            ->visible(fn (): bool => in_array($this->stage, [BreachStage::Recorded->value, BreachStage::CompaniesNotified->value], true))
            ->mountUsing(fn (Schema $schema) => $schema->fill($this->currentFacts))
            ->schema([
                Textarea::make('reason')->label('Why the correction'),
                Textarea::make('description')->label('What happened'),
                Textarea::make('likelyConsequences')->label('Likely consequences'),
                Textarea::make('measures')->label('Measures taken'),
                DateTimePicker::make('dateDiscovered')->label('Discovered (UTC)')->seconds()->timezone('UTC')
                    ->disabled(fn (): bool => $this->isAfterTheNotices()),
                Select::make('severity')->label('Severity')
                    ->disabled(fn (): bool => $this->isAfterTheNotices())
                    ->options(array_combine(
                        array_column(BreachSeverity::cases(), 'value'),
                        array_map(fn (BreachSeverity $breachSeverity): string => $breachSeverity->label(), BreachSeverity::cases()),
                    )),
                Repeater::make('companies')->label('Affected companies')
                    ->addable(fn (): bool => ! $this->isAfterTheNotices())
                    ->deletable(fn (): bool => ! $this->isAfterTheNotices())
                    ->schema([
                        CompanyPicker::make('companyId')->disabled(fn (): bool => $this->isAfterTheNotices())->saved(),
                        BreachDataTypePicker::make(),
                        TextInput::make('estimatedCount')->label('People affected (estimate)')->integer(),
                    ]),
            ])
            ->action(fn (array $data) => $this->amendBreach($data));
    }

    protected function addLateCompanyButton(): Action
    {
        return Action::make('addLateCompany')
            ->label('Add a company found late')
            ->visible(fn (): bool => $this->isAfterTheNotices())
            ->schema([
                CompanyPicker::make('companyId'),
                BreachDataTypePicker::make(),
                TextInput::make('estimatedCount')->label('People affected (estimate)')->integer(),
                Textarea::make('reason')->label('Why it is added'),
            ])
            ->action(fn (array $data) => $this->addLateCompany($data));
    }

    protected function notifyCompanies(): void
    {
        $notifyBreachCompaniesCommand = NotifyBreachCompaniesCommand::validateAndCreate(['breachId' => $this->breachIncidentId]);

        try {
            app(NotifyBreachCompaniesInteractor::class)->execute($notifyBreachCompaniesCommand, $this->platformAdmin(), $this->requestOrigin());
            $this->notifySuccess('The affected companies are notified.');
            $this->reload();
        } catch (BreachIncidentNotRecordedException $breachIncidentNotRecordedException) {
            $this->refuse($breachIncidentNotRecordedException->getMessage());
        }
    }

    protected function fileWithRegulator(string $companyId): void
    {
        $fileBreachWithRegulatorCommand = FileBreachWithRegulatorCommand::validateAndCreate(['breachId' => $this->breachIncidentId, 'company' => $companyId]);

        try {
            app(FileBreachWithRegulatorInteractor::class)->execute($fileBreachWithRegulatorCommand, $this->platformAdmin(), $this->requestOrigin());
            $this->notifySuccess('The breach is filed with the regulator.');
            $this->reload();
        } catch (RegulatorAddressNotConfiguredException $regulatorAddressNotConfiguredException) {
            report($regulatorAddressNotConfiguredException);
            $this->refuse('Filing with the regulator is unavailable: no regulator address is configured.');
        } catch (BreachFilingNotOpenException $breachFilingNotOpenException) {
            $this->refuse($breachFilingNotOpenException->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function resolveIncident(array $data): void
    {
        try {
            $resolveBreachCommand = ResolveBreachCommand::validateAndCreate([
                'breachId' => $this->breachIncidentId,
                'rootCause' => $data['rootCause'],
                'remediationSteps' => $data['remediationSteps'],
                'summary' => $data['summary'],
            ]);
        } catch (ValidationException $validationException) {
            throw $this->onTheActionForm($validationException);
        }

        try {
            app(ResolveBreachInteractor::class)->execute($resolveBreachCommand, $this->platformAdmin(), $this->requestOrigin());
            $this->notifySuccess('The breach incident is resolved.');
            $this->reload();
        } catch (BreachResolutionRefusedException $breachResolutionRefusedException) {
            $this->refuse($breachResolutionRefusedException->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function markFalseAlarm(array $data): void
    {
        try {
            $markBreachFalseAlarmCommand = MarkBreachFalseAlarmCommand::validateAndCreate([
                'breachId' => $this->breachIncidentId,
                'reason' => $data['reason'],
                'findings' => $data['findings'],
            ]);
        } catch (ValidationException $validationException) {
            throw $this->onTheActionForm($validationException);
        }

        try {
            app(MarkBreachFalseAlarmInteractor::class)->execute($markBreachFalseAlarmCommand, $this->platformAdmin(), $this->requestOrigin());
            $this->notifySuccess('The breach incident is closed as a false alarm.');
            $this->reload();
        } catch (BreachFalseAlarmRefusedException $breachFalseAlarmRefusedException) {
            $this->refuse($breachFalseAlarmRefusedException->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function amendBreach(array $data): void
    {
        try {
            $amendBreachCommand = AmendBreachCommand::validateAndCreate($this->amendmentInputOf($data));
        } catch (ValidationException $validationException) {
            throw $this->onTheActionForm($validationException);
        }

        try {
            app(AmendBreachInteractor::class)->execute($amendBreachCommand, $this->platformAdmin(), $this->requestOrigin());
            $this->notifySuccess('The breach incident is corrected.');
            $this->reload();
        } catch (ValidationException $validationException) {
            throw $this->onTheActionForm($validationException);
        } catch (NothingToAmendException|BreachAmendmentRefusedException $refusal) {
            $this->refuse($refusal->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function addLateCompany(array $data): void
    {
        try {
            $addBreachCompanyCommand = AddBreachCompanyCommand::validateAndCreate([
                'breachId' => $this->breachIncidentId,
                'companyId' => $data['companyId'],
                'dataTypes' => $data['dataTypes'],
                'estimatedCount' => $data['estimatedCount'],
                'reason' => $data['reason'],
            ]);
        } catch (ValidationException $validationException) {
            throw $this->onTheActionForm($validationException);
        }

        try {
            app(AddBreachCompanyInteractor::class)->execute($addBreachCompanyCommand, $this->platformAdmin(), $this->requestOrigin());
            $this->notifySuccess('The company is added and told.');
            $this->reload();
        } catch (LateBreachCompanyRefusedException $lateBreachCompanyRefusedException) {
            $this->refuse($lateBreachCompanyRefusedException->getMessage());
        }
    }

    protected function isAfterTheNotices(): bool
    {
        return $this->stage === BreachStage::CompaniesNotified->value;
    }

    protected function refuse(string $message): void
    {
        $this->notifyRefusal($message);
        $this->reload();
    }

    protected function reload(): void
    {
        $this->redirect(static::getUrl(['breachIncident' => $this->breachIncidentId]));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function amendmentInputOf(array $data): array
    {
        $input = ['breachId' => $this->breachIncidentId, 'reason' => $data['reason']];

        foreach (['description', 'likelyConsequences', 'measures', 'severity'] as $key) {
            if (array_key_exists($key, $data)) {
                $input[$key] = $data[$key];
            }
        }

        if (array_key_exists('dateDiscovered', $data)) {
            $input['dateDiscovered'] = $data['dateDiscovered'] === null
                ? null
                : CarbonImmutable::parse($data['dateDiscovered'], 'UTC')->format(RecordBreachCommand::DATE_DISCOVERED_FORMAT);
        }

        if (array_key_exists('companies', $data)) {
            $input['companies'] = $data['companies'];
        }

        return $input;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Incident')->schema($this->entries($this->incident)),
            Section::make('Companies')->schema([
                ...array_map(
                    fn (array $company): Section => Section::make()->key('company-'.$company['id'])->afterHeader([
                        Action::make('fileWithRegulator')
                            ->label('File with the regulator')
                            ->visible(fn (): bool => in_array($company['id'], $this->filingsWaiting, true))
                            ->requiresConfirmation()
                            ->action(fn () => $this->fileWithRegulator($company['id'])),
                    ])->schema([
                        TextEntry::make('company')->label('Company')->state($company['name'])
                            ->url(ViewCompanyDetail::getUrl(['company' => $company['id']])),
                        ...$this->entries($company['facts']),
                    ]),
                    $this->companies,
                ),
                TextEntry::make('totalPeople')->label('Total people')->state($this->totalPeople)->placeholder('—'),
            ]),
            Section::make('Outcome')
                ->visible($this->outcome !== [])
                ->schema($this->entries($this->outcome)),
            Section::make('Corrections')
                ->description($this->corrections === [] ? 'No corrections' : null)
                ->schema(array_map(
                    fn (array $correction): Section => Section::make()->schema($this->entries($correction)),
                    $this->corrections,
                )),
        ]);
    }

    /**
     * One entry per labelled value, "—" for a value not yet set.
     *
     * @param  array<string, mixed>  $values
     * @return list<TextEntry>
     */
    protected function entries(array $values): array
    {
        return array_map(
            fn (string $label, mixed $value): TextEntry => TextEntry::make(Str::camel($label))->label($label)->state($value)->placeholder('—'),
            array_keys($values),
            $values,
        );
    }
}
