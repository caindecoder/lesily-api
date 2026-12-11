<?php

namespace App\Companies\IO\Filament\Pages;

use Filament\Pages\Page;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Filament\Schemas\Components\Section;
use Filament\Infolists\Components\TextEntry;
use App\Companies\Entities\OwnershipTransferCase;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Foundation\Auth\IO\Filament\Concerns\ActsAsTheSignedInStaffMember;
use App\Companies\UseCases\Commands\ReviewOwnershipTransferCaseAsAdminCommand;
use App\Companies\UseCases\Interactors\ReviewOwnershipTransferCaseAsAdminInteractor;

class ReviewOwnershipTransferCase extends Page
{
    use ActsAsTheSignedInStaffMember;

    protected static ?string $slug = 'ownership-transfer-cases/{case}';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Ownership-transfer case';

    #[Locked]
    public string $caseId;

    #[Locked]
    public string $status;

    /** @var array<string, string|null> */
    public array $details;

    /** @var array{id: string, name: string} */
    public array $company;

    /** @var array<string, string|null> */
    public array $people;

    public function mount(string $case): void
    {
        $reviewOwnershipTransferCaseAsAdminCommand = ReviewOwnershipTransferCaseAsAdminCommand::validateAndCreate(['case' => $case]);
        $reviewedOwnershipTransferCase = app(ReviewOwnershipTransferCaseAsAdminInteractor::class)
            ->execute($reviewOwnershipTransferCaseAsAdminCommand, $this->platformAdmin(), $this->requestOrigin());

        $this->caseId = $reviewedOwnershipTransferCase->getKey();
        $this->status = $reviewedOwnershipTransferCase->status->value;
        $this->details = $this->detailsOf($reviewedOwnershipTransferCase);
        $this->company = ['id' => $reviewedOwnershipTransferCase->company->getKey(), 'name' => $reviewedOwnershipTransferCase->company->name];
        $this->people = $this->peopleOf($reviewedOwnershipTransferCase);
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('verify')
                ->visible(fn (): bool => $this->status === OwnershipTransferCaseStatus::Open->value),
            Action::make('execute')
                ->label('Carry out transfer')
                ->visible(fn (): bool => $this->status === OwnershipTransferCaseStatus::Verified->value),
            Action::make('reject')
                ->label('Turn down')
                ->visible(fn (): bool => $this->status !== OwnershipTransferCaseStatus::Closed->value),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->sectionOf('Case', $this->details, ['id' => 'Case', 'status' => 'Status', 'outcome' => 'Outcome', 'rejectionReason' => 'Reason it was turned down', 'requestedContext' => 'What was asked', 'openedOn' => 'Opened']),
            Section::make('Company')->schema([
                TextEntry::make('companyName')->label('Name')->state($this->company['name'])
                    ->url(ViewCompanyDetail::getUrl(['company' => $this->company['id']])),
            ]),
            $this->sectionOf('People', $this->people, ['newOwner' => 'New owner', 'verifiedBy' => 'Verified by', 'verifiedOn' => 'Verified', 'executedBy' => 'Carried out by', 'executedOn' => 'Carried out']),
        ]);
    }

    /**
     * @param  array<string, string|null>  $values
     * @param  array<string, string>  $labels
     */
    protected function sectionOf(string $heading, array $values, array $labels): Section
    {
        return Section::make($heading)
            ->schema(collect($labels)
                ->map(fn (string $label, string $key): TextEntry => TextEntry::make($key)->label($label)->state($values[$key])->placeholder('—'))
                ->values()
                ->all());
    }

    /**
     * @return array<string, string|null>
     */
    protected function detailsOf(OwnershipTransferCase $ownershipTransferCase): array
    {
        return [
            'id' => $ownershipTransferCase->getKey(),
            'status' => $this->wordFor('status', $ownershipTransferCase->status->value),
            'outcome' => $ownershipTransferCase->closed_outcome === null ? null : $this->wordFor('outcome', $ownershipTransferCase->closed_outcome->value),
            'rejectionReason' => $ownershipTransferCase->rejection_reason_code === null ? null : $this->wordFor('rejection_reason_code', $ownershipTransferCase->rejection_reason_code->value),
            'requestedContext' => $ownershipTransferCase->requested_context,
            'openedOn' => $ownershipTransferCase->created_at->format('Y-m-d'),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    protected function peopleOf(OwnershipTransferCase $ownershipTransferCase): array
    {
        return [
            'newOwner' => $ownershipTransferCase->newOwner?->name,
            'verifiedBy' => $ownershipTransferCase->verifier?->name,
            'verifiedOn' => $ownershipTransferCase->verified_at?->format('Y-m-d'),
            'executedBy' => $ownershipTransferCase->executor?->name,
            'executedOn' => $ownershipTransferCase->executed_at?->format('Y-m-d'),
        ];
    }

    protected function wordFor(string $field, string $code): string
    {
        return __('dsar.codes.'.$field.'.'.$code);
    }
}
