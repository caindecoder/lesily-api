<?php

namespace App\Billing\Invoices\IO\Filament\Pages;

use Filament\Pages\Page;
use Filament\Tables\Table;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\EmbeddedTable;
use Illuminate\Validation\ValidationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Filament\Tables\Concerns\InteractsWithTable;
use App\Foundation\Auth\IO\Filament\Concerns\ActsAsTheSignedInStaffMember;
use App\Billing\Invoices\UseCases\Commands\ListCompanyInvoicesAsAdminCommand;
use App\Billing\Invoices\UseCases\Interactors\ListCompanyInvoicesAsAdminInteractor;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;

class ListCompanyInvoices extends Page implements HasTable
{
    use ActsAsTheSignedInStaffMember;
    use InteractsWithTable;

    protected const int PAGE_SIZE = 15;

    protected static ?string $slug = 'companies/{company}/invoices';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $companyId;

    public function mount(string $company): void
    {
        $this->companyId = $company;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function table(Table $table): Table
    {
        return $table
            ->records(fn (array $filters, int $page, ?string $sortColumn, ?string $sortDirection): LengthAwarePaginatorContract => $this->invoices([
                'min_amount' => $this->centsFrom($filters['amount']['min'] ?? null),
                'sort' => $this->sortTokenFor($sortColumn, $sortDirection),
                'page' => $page,
            ]))
            ->paginated([self::PAGE_SIZE])
            ->emptyStateHeading('No invoices')
            ->columns([
                TextColumn::make('invoice_number')->label('Number'),
                TextColumn::make('issued_at')->label('Issued')->date('Y-m-d')->sortable(),
                TextColumn::make('amount_cents')->label('Amount')->sortable(),
            ])
            ->filters([
                Filter::make('amount')->schema([
                    TextInput::make('min')->numeric(),
                ]),
            ]);
    }

    protected function sortTokenFor(?string $sortColumn, ?string $sortDirection): ?string
    {
        if ($sortColumn === null) {
            return null;
        }

        $token = $sortColumn === 'amount_cents' ? 'amount' : 'issued_at';

        return $sortDirection === 'desc' ? '-'.$token : $token;
    }

    protected function centsFrom(mixed $rupees): ?int
    {
        return is_numeric($rupees) ? (int) round((float) $rupees * 100) : null;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return LengthAwarePaginatorContract<int, mixed>
     */
    protected function invoices(array $input): LengthAwarePaginatorContract
    {
        try {
            $listCompanyInvoicesAsAdminCommand = ListCompanyInvoicesAsAdminCommand::validateAndCreate([
                'company' => $this->companyId,
                ...array_filter($input, fn (mixed $value): bool => $value !== null),
            ]);
        } catch (ValidationException $validationException) {
            Notification::make()->title($validationException->getMessage())->danger()->send();

            return new LengthAwarePaginator([], 0, self::PAGE_SIZE);
        }

        return app(ListCompanyInvoicesAsAdminInteractor::class)->execute($listCompanyInvoicesAsAdminCommand, $this->platformAdmin(), $this->requestOrigin());
    }
}
