<?php

namespace App\Companies\IO\Filament\Pages;

use Closure;
use Filament\Pages\Page;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Section;
use App\Companies\Enums\RejectionReasonCode;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Validation\ValidationException;
use App\Companies\Entities\OwnershipTransferCase;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Companies\Exceptions\StaleOwnershipException;
use App\Companies\Exceptions\TargetNotMemberException;
use App\Companies\Exceptions\SelfTransferBlockedException;
use App\Companies\Exceptions\OwnershipTransferContentionException;
use App\Companies\Exceptions\OwnershipTransferCaseNotVerifiedException;
use App\Companies\UseCases\Commands\RejectOwnershipTransferCaseCommand;
use App\Companies\UseCases\Commands\ExecuteOwnershipTransferCaseCommand;
use App\Companies\Exceptions\OwnershipTransferCaseAlreadyClosedException;
use App\Foundation\Auth\IO\Filament\Concerns\ActsAsTheSignedInStaffMember;
use App\Companies\UseCases\Interactors\RejectOwnershipTransferCaseInteractor;
use App\Companies\UseCases\Commands\ReviewOwnershipTransferCaseAsAdminCommand;
use App\Companies\UseCases\Interactors\ExecuteOwnershipTransferCaseInteractor;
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

        $this->show($reviewedOwnershipTransferCase);
    }

    protected function refuseLockFight(OwnershipTransferContentionException $ownershipTransferContentionException): void
    {
        report($ownershipTransferContentionException);
        $this->notifyRefusal($ownershipTransferContentionException->getMessage());
    }

    protected function show(OwnershipTransferCase $ownershipTransferCase): void
    {
        $this->caseId = $ownershipTransferCase->getKey();
        $this->status = $ownershipTransferCase->status->value;
        $this->details = $this->detailsOf($ownershipTransferCase);
        $this->company = ['id' => $ownershipTransferCase->company->getKey(), 'name' => $ownershipTransferCase->company->name];
        $this->people = $this->peopleOf($ownershipTransferCase);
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
                ->visible(fn (): bool => $this->status === OwnershipTransferCaseStatus::Verified->value)
                ->requiresConfirmation()
                ->action(fn () => $this->carryOutTransfer()),
            Action::make('reject')
                ->label('Turn down')
                ->visible(fn (): bool => $this->status !== OwnershipTransferCaseStatus::Closed->value)
                ->requiresConfirmation()
                ->schema([
                    Select::make('reasonCode')->label('Reason')->options(collect(RejectionReasonCode::cases())->mapWithKeys(fn (RejectionReasonCode $rejectionReasonCode): array => [$rejectionReasonCode->value => $this->wordFor('rejection_reason_code', $rejectionReasonCode->value)])->all()),
                    Textarea::make('reason')->label('Why'),
                ])
                ->action(fn (array $data) => $this->reject($data)),
        ];
    }

    protected function carryOutTransfer(): void
    {
        $executeOwnershipTransferCaseCommand = ExecuteOwnershipTransferCaseCommand::validateAndCreate(['caseId' => $this->caseId]);

        try {
            $this->show(app(ExecuteOwnershipTransferCaseInteractor::class)
                ->execute($executeOwnershipTransferCaseCommand, $this->platformAdmin(), $this->requestOrigin()));
        } catch (OwnershipTransferCaseNotVerifiedException|TargetNotMemberException|StaleOwnershipException|SelfTransferBlockedException $refusal) {
            $this->notifyRefusal($refusal->getMessage());

            return;
        } catch (OwnershipTransferContentionException $ownershipTransferContentionException) {
            $this->refuseLockFight($ownershipTransferContentionException);

            return;
        }

        $this->notifySuccess('The transfer is carried out.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function reject(array $data): void
    {
        try {
            $rejectOwnershipTransferCaseCommand = RejectOwnershipTransferCaseCommand::validateAndCreate(['caseId' => $this->caseId, ...$data]);
        } catch (ValidationException $validationException) {
            throw $this->onTheActionForm($validationException);
        }

        try {
            $this->show(app(RejectOwnershipTransferCaseInteractor::class)
                ->execute($rejectOwnershipTransferCaseCommand, $this->platformAdmin(), $this->requestOrigin()));
        } catch (OwnershipTransferCaseAlreadyClosedException $ownershipTransferCaseAlreadyClosedException) {
            $this->notifyRefusal($ownershipTransferCaseAlreadyClosedException->getMessage());

            return;
        } catch (OwnershipTransferContentionException $ownershipTransferContentionException) {
            $this->refuseLockFight($ownershipTransferContentionException);

            return;
        }

        $this->notifySuccess('The case is turned down.');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->sectionOf('Case', fn (): array => $this->details, ['id' => 'Case', 'status' => 'Status', 'outcome' => 'Outcome', 'rejectionReason' => 'Reason it was turned down', 'requestedContext' => 'What was asked', 'openedOn' => 'Opened']),
            Section::make('Company')->schema([
                TextEntry::make('companyName')->label('Name')->state($this->company['name'])
                    ->url(ViewCompanyDetail::getUrl(['company' => $this->company['id']])),
            ]),
            $this->sectionOf('People', fn (): array => $this->people, ['newOwner' => 'New owner', 'verifiedBy' => 'Verified by', 'verifiedOn' => 'Verified', 'executedBy' => 'Carried out by', 'executedOn' => 'Carried out']),
        ]);
    }

    /**
     * @param  Closure(): array<string, string|null>  $values
     * @param  array<string, string>  $labels
     */
    protected function sectionOf(string $heading, Closure $values, array $labels): Section
    {
        return Section::make($heading)
            ->schema(collect($labels)
                ->map(fn (string $label, string $key): TextEntry => TextEntry::make($key)->label($label)->state(fn (): ?string => $values()[$key])->placeholder('—'))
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
