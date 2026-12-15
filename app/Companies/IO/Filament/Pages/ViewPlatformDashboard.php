<?php

namespace App\Companies\IO\Filament\Pages;

use Illuminate\Support\Str;
use Filament\Schemas\Schema;
use Filament\Pages\Dashboard;
use Livewire\Attributes\Locked;
use App\Companies\Enums\CompanyStatus;
use Filament\Schemas\Components\Section;
use Filament\Infolists\Components\TextEntry;
use App\Foundation\Billing\Enums\BillingPlan;
use App\Companies\UseCases\Interactors\ViewPlatformDashboardInteractor;

class ViewPlatformDashboard extends Dashboard
{
    /** @var array{signups: ?int, recentSignups: ?int, companiesByStatus: array<string, int>|null, companiesByPlan: array<string, int>|null, peopleInACompany: ?int, accounts: ?int, trialsEndingSoon: ?int} */
    #[Locked]
    public array $figures;

    public function mount(): void
    {
        $this->figures = app(ViewPlatformDashboardInteractor::class)->execute()->toArray();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Signups')->schema([
                $this->figure('All time', $this->figures['signups']),
                $this->figure('Last 30 days', $this->figures['recentSignups']),
            ]),
            Section::make('Companies')->schema([
                ...array_map(
                    fn (CompanyStatus $companyStatus): TextEntry => $this->figure($companyStatus->label(), $this->figures['companiesByStatus'][$companyStatus->value] ?? null),
                    CompanyStatus::cases(),
                ),
                $this->figure('No plan', $this->figures['companiesByPlan']['none'] ?? null),
                ...array_map(
                    fn (BillingPlan $billingPlan): TextEntry => $this->figure($billingPlan->label(), $this->figures['companiesByPlan'][$billingPlan->value] ?? null),
                    BillingPlan::cases(),
                ),
            ]),
            Section::make('People')->schema([
                $this->figure('People in a company', $this->figures['peopleInACompany']),
                $this->figure('All accounts', $this->figures['accounts']),
            ]),
            Section::make('Trials')->schema([
                $this->figure('Trials ending in the next 7 days', $this->figures['trialsEndingSoon']),
            ]),
        ]);
    }

    protected function figure(string $label, ?int $count): TextEntry
    {
        return TextEntry::make(Str::slug($label))
            ->label($label)
            ->state($count ?? "— couldn't load");
    }
}
