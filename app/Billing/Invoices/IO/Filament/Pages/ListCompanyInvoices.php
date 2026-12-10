<?php

namespace App\Billing\Invoices\IO\Filament\Pages;

use Filament\Pages\Page;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Filters\SelectFilter;
use App\Billing\Invoices\Entities\Invoice;
use Filament\Schemas\Components\EmbeddedTable;
use Illuminate\Validation\ValidationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Filament\Tables\Concerns\InteractsWithTable;
use App\Billing\Invoices\Enums\InvoiceStatusFilter;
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

    #[Locked]
    public string $companyName;

    public function mount(string $company): void
    {
        $listedCompany = ListCompanyInvoicesAsAdminCommand::validateAndCreate(['company' => $company])->company;
        $this->companyId = $listedCompany->getKey();
        $this->companyName = $listedCompany->name;
    }

    public function getHeading(): string
    {
        return $this->companyName.' — Invoices';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function table(Table $table): Table
    {
        return $table
            ->records(fn (array $filters, int $page, ?string $sortColumn, ?string $sortDirection): LengthAwarePaginatorContract => $this->invoices([
                'status' => $filters['status']['value'] ?? null,
                'within' => $this->issuedWithin($filters['issued'] ?? []),
                'min_amount' => $this->centsFrom($filters['amount']['min'] ?? null),
                'max_amount' => $this->centsFrom($filters['amount']['max'] ?? null),
                'sort' => $this->sortTokenFor($sortColumn, $sortDirection),
                'page' => $page,
            ]))
            ->paginated([self::PAGE_SIZE])
            ->emptyStateHeading('No invoices')
            ->recordUrl(fn (Invoice $invoice): string => ReviewInvoice::getUrl(['invoice' => $invoice->getKey()]))
            ->columns([
                TextColumn::make('invoice_number')->label('Number'),
                TextColumn::make('issued_at')->label('Issued')->date('Y-m-d')->sortable(),
                TextColumn::make('due_date')->label('Due')->date('Y-m-d'),
                TextColumn::make('status')->formatStateUsing(fn (Invoice $invoice): string => Str::ucfirst($invoice->status->value)),
                TextColumn::make('amount_cents')
                    ->label('Amount')
                    ->formatStateUsing(fn (Invoice $invoice): string => $invoice->amountInCurrency($invoice->amount_cents))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options($this->statusWords()),
                Filter::make('issued')->schema([
                    DatePicker::make('from'),
                    DatePicker::make('until'),
                ]),
                Filter::make('amount')->schema([
                    TextInput::make('min')->label('Min amount (LKR)')->integer(),
                    TextInput::make('max')->label('Max amount (LKR)')->integer(),
                ]),
            ]);
    }

    /**
     * @return array<string, string>
     */
    protected function statusWords(): array
    {
        return collect(InvoiceStatusFilter::cases())
            ->mapWithKeys(fn (InvoiceStatusFilter $invoiceStatusFilter): array => [$invoiceStatusFilter->value => Str::ucfirst($invoiceStatusFilter->value)])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $issued
     */
    protected function issuedWithin(array $issued): ?string
    {
        $from = $issued['from'] ?? null;
        $until = $issued['until'] ?? null;

        return $from === null && $until === null ? null : $from.','.$until;
    }

    protected function sortTokenFor(?string $sortColumn, ?string $sortDirection): ?string
    {
        if ($sortColumn === null) {
            return null;
        }

        $token = $sortColumn === 'amount_cents' ? 'amount' : 'issued_at';

        return $sortDirection === 'desc' ? '-'.$token : $token;
    }

    protected function centsFrom(mixed $rupees): mixed
    {
        if (blank($rupees)) {
            return null;
        }

        return is_scalar($rupees) && ctype_digit((string) $rupees) ? intval($rupees) * 100 : $rupees;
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
