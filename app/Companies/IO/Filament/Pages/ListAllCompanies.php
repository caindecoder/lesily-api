<?php

namespace App\Companies\IO\Filament\Pages;

use App\Models\User;
use Filament\Pages\Page;
use Filament\Tables\Table;
use Filament\Schemas\Schema;
use Filament\Facades\Filament;
use App\Companies\Entities\Company;
use App\Companies\Enums\CompanyStatus;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Notifications\Notification;
use Filament\Tables\Filters\SelectFilter;
use App\Foundation\Billing\Enums\BillingPlan;
use Filament\Schemas\Components\EmbeddedTable;
use Illuminate\Validation\ValidationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Filament\Tables\Concerns\InteractsWithTable;
use App\Foundation\CountryConfig\Entities\Country;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\UseCases\Commands\ListAllCompaniesCommand;
use App\Companies\UseCases\Interactors\ListAllCompaniesInteractor;

class ListAllCompanies extends Page implements HasTable
{
    use InteractsWithTable;

    protected const int PAGE_SIZE = 15;

    protected static ?string $slug = 'companies';

    protected static ?string $title = 'Companies';

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, array $filters, int $page, int $recordsPerPage): LengthAwarePaginator => $this->companies([
                'search' => $search,
                'plan' => $filters['plan']['value'] ?? null,
                'status' => $filters['status']['value'] ?? null,
                'country' => $filters['country']['value'] ?? null,
                'page' => $page,
                'per_page' => $recordsPerPage,
            ]))
            ->paginated([self::PAGE_SIZE, 25, 50])
            ->defaultPaginationPageOption(self::PAGE_SIZE)
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('country'),
                TextColumn::make('current_billing_plan')
                    ->label('Plan')
                    ->formatStateUsing(fn (Company $company): ?string => $company->current_billing_plan?->label())
                    ->placeholder('—'),
                TextColumn::make('status')
                    ->formatStateUsing(fn (Company $company): string => $this->statusWords()[$company->status->value]),
                TextColumn::make('ownerAccount.name')->label('Owner'),
                TextColumn::make('ownerAccount.email')->label('Owner email'),
                TextColumn::make('created_at')->label('Created')->date('Y-m-d'),
            ])
            ->filters([
                SelectFilter::make('plan')->options($this->planWords()),
                SelectFilter::make('status')->options($this->statusWords()),
                SelectFilter::make('country')->options(fn (): array => Country::namesByCode()),
            ]);
    }

    /**
     * @return array<string, string>
     */
    protected function planWords(): array
    {
        return collect(BillingPlan::cases())
            ->mapWithKeys(fn (BillingPlan $billingPlan): array => [$billingPlan->value => $billingPlan->label()])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    protected function statusWords(): array
    {
        return [CompanyStatus::Trial->value => 'On trial', CompanyStatus::TrialExpired->value => 'Trial ended'];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return LengthAwarePaginator<int, Company>
     */
    protected function companies(array $input): LengthAwarePaginator
    {
        /** @var User $platformAdmin */
        $platformAdmin = Filament::auth()->user();

        try {
            $listAllCompaniesCommand = ListAllCompaniesCommand::validateAndCreate(array_filter($input, fn (mixed $value): bool => $value !== null));
        } catch (ValidationException $validationException) {
            Notification::make()->title($validationException->getMessage())->danger()->send();

            return new LengthAwarePaginator([], 0, self::PAGE_SIZE);
        }

        return app(ListAllCompaniesInteractor::class)->execute($listAllCompaniesCommand, $platformAdmin, RequestOrigin::fromRequest(request()));
    }
}
