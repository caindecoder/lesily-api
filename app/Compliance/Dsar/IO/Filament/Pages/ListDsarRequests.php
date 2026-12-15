<?php

namespace App\Compliance\Dsar\IO\Filament\Pages;

use Filament\Pages\Page;
use Filament\Tables\Table;
use Filament\Schemas\Schema;
use Livewire\Attributes\Url;
use Livewire\Attributes\Locked;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Schemas\Components\EmbeddedTable;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Compliance\Dsar\Enums\DsarRequestStatus;
use Filament\Tables\Concerns\InteractsWithTable;
use App\Compliance\Dsar\Entities\DsarRequestRecord;
use App\Compliance\Dsar\UseCases\Commands\ReviewDsarRequestQueueCommand;
use App\Foundation\Auth\IO\Filament\Concerns\ListsRecordsThroughAUseCase;
use App\Foundation\Auth\IO\Filament\Concerns\ActsAsTheSignedInStaffMember;
use App\Compliance\Dsar\UseCases\Interactors\ReviewDsarRequestQueueInteractor;

class ListDsarRequests extends Page implements HasTable
{
    use ActsAsTheSignedInStaffMember;
    use InteractsWithTable;
    use ListsRecordsThroughAUseCase;

    protected const int PAGE_SIZE = 15;

    protected static ?string $slug = 'dsar-requests';

    protected static ?string $title = 'DSAR requests';

    #[Url(as: 'company')]
    #[Locked]
    public ?string $companyId = null;

    #[Locked]
    public int $open = 0;

    #[Locked]
    public int $overdue = 0;

    #[Locked]
    public int $dueInSevenDays = 0;

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function table(Table $table): Table
    {
        return $table
            ->records(fn (array $filters, int $page): LengthAwarePaginator => $this->dsarRequests([
                'status' => $filters['status']['value'] ?? null,
                'company_id' => $this->companyId,
                'overdue' => $this->onlyWhenSwitchedOn($filters['overdue'] ?? []),
                'sla_breached' => $this->onlyWhenSwitchedOn($filters['slaBreached'] ?? []),
                'page' => $page,
            ]))
            ->paginated([self::PAGE_SIZE])
            ->emptyStateHeading('No DSAR requests')
            ->recordUrl(fn (DsarRequestRecord $dsarRequest): string => ReviewDsarRequest::getUrl(['dsarRequest' => $dsarRequest->getKey()]))
            ->description(fn (): string => "Open: {$this->open} · Overdue: {$this->overdue} · Due within 7 days: {$this->dueInSevenDays}")
            ->columns([
                TextColumn::make('company.name')->label('Company'),
                TextColumn::make('subject.name')->label('Data subject'),
                TextColumn::make('requestedBy.name')->label('Requested by'),
                TextColumn::make('requested_at')->label('Requested')->date('Y-m-d'),
                TextColumn::make('sla_deadline')->label('Deadline')->date('Y-m-d'),
                TextColumn::make('daysRemaining')->label('Days left')
                    ->state(fn (DsarRequestRecord $dsarRequest): int => $dsarRequest->daysRemaining()),
                TextColumn::make('status')
                    ->formatStateUsing(fn (DsarRequestRecord $dsarRequest): string => $dsarRequest->status->label()),
                TextColumn::make('sla_breached_at')->label('SLA breached')->date('Y-m-d')->placeholder('—'),
                TextColumn::make('download_expired_at')->label('Download expired')->date('Y-m-d')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')->options($this->statusWords()),
                Filter::make('overdue')->label('Overdue only')->toggle(),
                Filter::make('slaBreached')->label('SLA breached only')->toggle(),
            ]);
    }

    /**
     * A switched-on filter narrows the queue; a switched-off one is left out,
     * which the queue reads as "not restricted".
     *
     * @param  array<string, mixed>  $filterState
     */
    protected function onlyWhenSwitchedOn(array $filterState): ?string
    {
        return ($filterState['isActive'] ?? false) ? 'true' : null;
    }

    /**
     * @return array<string, string>
     */
    protected function statusWords(): array
    {
        return collect(DsarRequestStatus::cases())
            ->mapWithKeys(fn (DsarRequestStatus $dsarRequestStatus): array => [$dsarRequestStatus->value => $dsarRequestStatus->label()])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return LengthAwarePaginator<int, mixed>
     */
    protected function dsarRequests(array $input): LengthAwarePaginator
    {
        $reviewDsarRequestQueueCommand = $this->listCommandOrRefusal(ReviewDsarRequestQueueCommand::class, $input);

        if ($reviewDsarRequestQueueCommand === null) {
            $this->showCounts(0, 0, 0);

            return new LengthAwarePaginator([], 0, self::PAGE_SIZE);
        }

        $dsarRequestQueue = app(ReviewDsarRequestQueueInteractor::class)
            ->execute($reviewDsarRequestQueueCommand, $this->platformAdmin(), $this->requestOrigin());
        $this->showCounts($dsarRequestQueue->open, $dsarRequestQueue->overdue, $dsarRequestQueue->dueInSevenDays);

        return $dsarRequestQueue->dsarRequests;
    }

    protected function showCounts(int $open, int $overdue, int $dueInSevenDays): void
    {
        $this->open = $open;
        $this->overdue = $overdue;
        $this->dueInSevenDays = $dueInSevenDays;
    }
}
