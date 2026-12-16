<?php

namespace App\Compliance\Breach\IO\Filament\Pages;

use Throwable;
use Filament\Pages\Page;
use Filament\Tables\Table;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Livewire\Attributes\Url;
use Livewire\Attributes\Locked;
use App\Companies\Entities\Company;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Filters\SelectFilter;
use App\Compliance\Breach\Enums\BreachStage;
use Filament\Forms\Components\DateTimePicker;
use Filament\Schemas\Components\EmbeddedTable;
use Illuminate\Validation\ValidationException;
use App\Compliance\Breach\Enums\BreachDataType;
use App\Compliance\Breach\Enums\BreachSeverity;
use Illuminate\Pagination\LengthAwarePaginator;
use Filament\Tables\Concerns\InteractsWithTable;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Foundation\Auth\IO\Filament\Concerns\SubmitsAFormOnce;
use App\Compliance\Breach\UseCases\Commands\RecordBreachCommand;
use App\Compliance\Breach\UseCases\Commands\ReviewBreachQueueCommand;
use App\Compliance\Breach\UseCases\Interactors\RecordBreachInteractor;
use App\Foundation\Auth\IO\Filament\Concerns\ListsRecordsThroughAUseCase;
use App\Foundation\Auth\IO\Filament\Concerns\ActsAsTheSignedInStaffMember;
use App\Compliance\Breach\UseCases\Interactors\ReviewBreachQueueInteractor;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;

class ListBreachIncidents extends Page implements HasTable
{
    use ActsAsTheSignedInStaffMember;
    use InteractsWithTable;
    use ListsRecordsThroughAUseCase;
    use SubmitsAFormOnce;

    protected const int PAGE_SIZE = 15;

    protected static ?string $slug = 'breach-incidents';

    protected static ?string $title = 'Breach incidents';

    #[Url(as: 'company')]
    #[Locked]
    public ?string $companyId = null;

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('recordBreach')
                ->label('Record a breach')
                ->slideOver()
                ->schema([
                    Textarea::make('description')->label('What happened'),
                    Textarea::make('likelyConsequences')->label('Likely consequences'),
                    Textarea::make('measures')->label('Measures taken'),
                    DateTimePicker::make('dateDiscovered')->label('Discovered (UTC)')->seconds()->timezone('UTC'),
                    Select::make('severity')->label('Severity')
                        ->options(array_combine(
                            array_column(BreachSeverity::cases(), 'value'),
                            array_map(fn (BreachSeverity $breachSeverity): string => $breachSeverity->label(), BreachSeverity::cases()),
                        )),
                    Repeater::make('companies')->label('Affected companies')->defaultItems(0)->schema([
                        Select::make('companyId')->label('Company')->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => Company::namesMatching($search))
                            ->getOptionLabelUsing(fn (string $value): ?string => Company::namesOf([$value])[$value] ?? null),
                        Select::make('dataTypes')->label('Data types')->multiple()
                            ->options(array_column(BreachDataType::cases(), 'value', 'value')),
                        TextInput::make('estimatedCount')->label('People affected (estimate)')->integer(),
                    ]),
                ])
                ->action(fn (array $data) => $this->recordBreach($data)),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function recordBreach(array $data): void
    {
        if (! $this->claimFormToken()) {
            $this->notifyRefusal('This form was already submitted.');

            return;
        }

        try {
            $recordBreachCommand = RecordBreachCommand::validateAndCreate([
                'description' => $data['description'],
                'likelyConsequences' => $data['likelyConsequences'],
                'measures' => $data['measures'],
                'dateDiscovered' => $this->discoveredMomentOf($data['dateDiscovered']),
                'severity' => $data['severity'],
                'companies' => array_values($data['companies']),
            ]);
        } catch (ValidationException $validationException) {
            $this->releaseFormToken();

            throw $this->onTheActionForm($validationException);
        }

        try {
            $breachIncident = app(RecordBreachInteractor::class)
                ->execute($recordBreachCommand, $this->platformAdmin(), $this->requestOrigin());
        } catch (Throwable $throwable) {
            $this->releaseFormToken();

            throw $throwable;
        }
        $this->notifySuccess('The breach is recorded.');
        $this->redirect(ReviewBreachIncident::getUrl(['breachIncident' => $breachIncident->getKey()]));
    }

    protected function discoveredMomentOf(?string $enteredMoment): ?string
    {
        return $enteredMoment === null
            ? null
            : CarbonImmutable::parse($enteredMoment, 'UTC')->format(RecordBreachCommand::DATE_DISCOVERED_FORMAT);
    }

    protected function table(Table $table): Table
    {
        return $table
            ->records(fn (array $filters, int $page): LengthAwarePaginatorContract => $this->breachIncidents([
                'stage' => $filters['stage']['value'] ?? null,
                'company_id' => $this->companyId,
                'page' => $page,
                'per_page' => self::PAGE_SIZE,
            ]))
            ->paginated([self::PAGE_SIZE])
            ->emptyStateHeading('No breach incidents')
            ->recordUrl(fn (BreachIncidentRecord $breachIncident): string => ReviewBreachIncident::getUrl(['breachIncident' => $breachIncident->getKey()]))
            ->columns([
                TextColumn::make('stage')
                    ->formatStateUsing(fn (BreachIncidentRecord $breachIncident): string => $breachIncident->stage->label()),
                TextColumn::make('severity')
                    ->formatStateUsing(fn (BreachIncidentRecord $breachIncident): string => $breachIncident->severity->label()),
                TextColumn::make('description'),
                TextColumn::make('date_discovered')->label('Discovered')->date('Y-m-d'),
                TextColumn::make('deadline')->date('Y-m-d'),
                TextColumn::make('deadline_missed_at')->label('Deadline missed')->date('Y-m-d')->placeholder('—'),
                TextColumn::make('companies_notified_at')->label('Companies notified')->date('Y-m-d')->placeholder('—'),
                TextColumn::make('resolved_at')->label('Resolved')->date('Y-m-d')->placeholder('—'),
                TextColumn::make('false_alarm_at')->label('False alarm')->date('Y-m-d')->placeholder('—'),
                TextColumn::make('companies_count')->label('Companies'),
                TextColumn::make('companies_sum_estimated_count')->label('People')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('stage')->options($this->stageWords()),
            ]);
    }

    /**
     * @return array<string, string>
     */
    protected function stageWords(): array
    {
        return collect(BreachStage::cases())
            ->mapWithKeys(fn (BreachStage $breachStage): array => [$breachStage->value => $breachStage->label()])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return LengthAwarePaginatorContract<int, mixed>
     */
    protected function breachIncidents(array $input): LengthAwarePaginatorContract
    {
        $reviewBreachQueueCommand = $this->listCommandOrRefusal(ReviewBreachQueueCommand::class, $input);

        if ($reviewBreachQueueCommand === null) {
            return new LengthAwarePaginator([], 0, self::PAGE_SIZE);
        }

        return app(ReviewBreachQueueInteractor::class)
            ->execute($reviewBreachQueueCommand, $this->platformAdmin(), $this->requestOrigin());
    }
}
