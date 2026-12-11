<?php

namespace App\Companies\IO\Filament\Pages;

use Filament\Pages\Page;
use Filament\Tables\Table;
use Filament\Schemas\Schema;
use Livewire\Attributes\Url;
use Livewire\Attributes\Locked;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Notifications\Notification;
use Filament\Tables\Filters\SelectFilter;
use Filament\Schemas\Components\EmbeddedTable;
use Illuminate\Validation\ValidationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Filament\Tables\Concerns\InteractsWithTable;
use App\Companies\Entities\OwnershipTransferCase;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Foundation\Auth\IO\Filament\Concerns\ActsAsTheSignedInStaffMember;
use App\Companies\UseCases\Commands\ReviewOwnershipTransferCaseQueueCommand;
use App\Companies\UseCases\Interactors\ReviewOwnershipTransferCaseQueueInteractor;

class ListOwnershipTransferCases extends Page implements HasTable
{
    use ActsAsTheSignedInStaffMember;
    use InteractsWithTable;

    protected const int PAGE_SIZE = 15;

    protected static ?string $slug = 'ownership-transfer-cases';

    protected static ?string $title = 'Ownership-transfer cases';

    protected static ?string $navigationLabel = 'Ownership transfers';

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
            ->records(fn (array $filters, int $page): LengthAwarePaginator => $this->ownershipTransferCases([
                'status' => $filters['status']['value'] ?? null,
                'company_id' => $this->companyId,
                'page' => $page,
            ]))
            ->paginated([self::PAGE_SIZE])
            ->emptyStateHeading('No ownership-transfer cases')
            ->recordUrl(fn (OwnershipTransferCase $ownershipTransferCase): string => ReviewOwnershipTransferCase::getUrl(['case' => $ownershipTransferCase->getKey()]))
            ->columns([
                TextColumn::make('company.name')->label('Company'),
                TextColumn::make('status')
                    ->formatStateUsing(fn (OwnershipTransferCase $ownershipTransferCase): string => $this->wordFor('status', $ownershipTransferCase->status->value)),
                TextColumn::make('outcome')
                    ->state(fn (OwnershipTransferCase $ownershipTransferCase): ?string => $ownershipTransferCase->closed_outcome === null ? null : $this->wordFor('outcome', $ownershipTransferCase->closed_outcome->value))
                    ->placeholder('—'),
                TextColumn::make('created_at')->label('Opened')->date('Y-m-d'),
            ])
            ->filters([
                SelectFilter::make('status')->options($this->statusWords()),
            ]);
    }

    /**
     * @return array<string, string>
     */
    protected function statusWords(): array
    {
        return collect(OwnershipTransferCaseStatus::cases())
            ->mapWithKeys(fn (OwnershipTransferCaseStatus $ownershipTransferCaseStatus): array => [$ownershipTransferCaseStatus->value => $this->wordFor('status', $ownershipTransferCaseStatus->value)])
            ->all();
    }

    protected function wordFor(string $field, string $code): string
    {
        return __('dsar.codes.'.$field.'.'.$code);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return LengthAwarePaginator<int, mixed>
     */
    protected function ownershipTransferCases(array $input): LengthAwarePaginator
    {
        try {
            $reviewOwnershipTransferCaseQueueCommand = ReviewOwnershipTransferCaseQueueCommand::validateAndCreate(array_filter($input, fn (mixed $value): bool => $value !== null));
        } catch (ValidationException $validationException) {
            Notification::make()->title($validationException->getMessage())->danger()->send();

            return new LengthAwarePaginator([], 0, self::PAGE_SIZE);
        }

        return app(ReviewOwnershipTransferCaseQueueInteractor::class)
            ->execute($reviewOwnershipTransferCaseQueueCommand, $this->platformAdmin(), $this->requestOrigin());
    }
}
