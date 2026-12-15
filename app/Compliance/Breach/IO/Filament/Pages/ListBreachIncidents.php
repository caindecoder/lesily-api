<?php

namespace App\Compliance\Breach\IO\Filament\Pages;

use Filament\Pages\Page;
use Filament\Tables\Table;
use Filament\Schemas\Schema;
use Livewire\Attributes\Url;
use Livewire\Attributes\Locked;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use App\Compliance\Breach\Enums\BreachStage;
use Filament\Schemas\Components\EmbeddedTable;
use Illuminate\Pagination\LengthAwarePaginator;
use Filament\Tables\Concerns\InteractsWithTable;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\UseCases\Commands\ReviewBreachQueueCommand;
use App\Foundation\Auth\IO\Filament\Concerns\ListsRecordsThroughAUseCase;
use App\Foundation\Auth\IO\Filament\Concerns\ActsAsTheSignedInStaffMember;
use App\Compliance\Breach\UseCases\Interactors\ReviewBreachQueueInteractor;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;

class ListBreachIncidents extends Page implements HasTable
{
    use ActsAsTheSignedInStaffMember;
    use InteractsWithTable;
    use ListsRecordsThroughAUseCase;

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
