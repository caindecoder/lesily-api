<?php

namespace App\Companies\IO\Filament\Pages;

use Closure;
use Filament\Pages\Page;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Filament\Forms\Components\Select;
use App\Companies\Entities\CompanyUser;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use App\Companies\Enums\RejectionReasonCode;
use Filament\Infolists\Components\TextEntry;
use Filament\Forms\Components\DateTimePicker;
use Illuminate\Validation\ValidationException;
use App\Companies\Entities\OwnershipTransferCase;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Companies\Exceptions\StaleOwnershipException;
use App\Companies\Exceptions\TargetNotMemberException;
use App\Companies\Exceptions\SelfTransferBlockedException;
use App\Companies\Exceptions\OwnershipTransferContentionException;
use App\Companies\Exceptions\OwnershipTransferCaseNotOpenException;
use App\Companies\Exceptions\OwnershipTransferCaseNotVerifiedException;
use App\Companies\UseCases\Commands\RejectOwnershipTransferCaseCommand;
use App\Companies\UseCases\Commands\VerifyOwnershipTransferCaseCommand;
use App\Companies\UseCases\Commands\ExecuteOwnershipTransferCaseCommand;
use App\Companies\Exceptions\OwnershipTransferCaseAlreadyClosedException;
use App\Foundation\Auth\IO\Filament\Concerns\ActsAsTheSignedInStaffMember;
use App\Companies\UseCases\Interactors\RejectOwnershipTransferCaseInteractor;
use App\Companies\UseCases\Interactors\VerifyOwnershipTransferCaseInteractor;
use App\Companies\UseCases\Commands\ReviewOwnershipTransferCaseAsAdminCommand;
use App\Companies\UseCases\Interactors\ExecuteOwnershipTransferCaseInteractor;
use App\Companies\UseCases\Interactors\ReviewOwnershipTransferCaseAsAdminInteractor;

class ReviewOwnershipTransferCase extends Page
{
    use ActsAsTheSignedInStaffMember;

    protected static ?string $slug = 'ownership-transfer-cases/{case}';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Ownership-transfer case';

    protected const array ARTEFACT_TYPES = [
        'email_confirmation' => 'Email confirmation',
        'id_document' => 'ID document',
        'video_call' => 'Video call',
        'death_certificate' => 'Death certificate',
        'poa' => 'Power of attorney',
        'court_order' => 'Court order',
        'other' => 'Other',
    ];

    #[Locked]
    public string $caseId;

    #[Locked]
    public string $status;

    /** @var array<string, string> */
    #[Locked]
    public array $memberChoices;

    #[Locked]
    public ?string $newOwnerId = null;

    /** @var array<string, string|null> */
    #[Locked]
    public array $details;

    /** @var array{id: string, name: string} */
    #[Locked]
    public array $company;

    /** @var array<string, string|null> */
    #[Locked]
    public array $people;

    public function mount(string $case): void
    {
        $reviewOwnershipTransferCaseAsAdminCommand = ReviewOwnershipTransferCaseAsAdminCommand::validateAndCreate(['case' => $case]);
        $reviewedOwnershipTransferCase = app(ReviewOwnershipTransferCaseAsAdminInteractor::class)
            ->execute($reviewOwnershipTransferCaseAsAdminCommand, $this->platformAdmin(), $this->requestOrigin());

        $this->show($reviewedOwnershipTransferCase);
        $this->memberChoices = $reviewedOwnershipTransferCase->company->memberships
            ->sortBy('user.name')
            ->mapWithKeys(fn (CompanyUser $companyUser): array => [$companyUser->user_id => $companyUser->user->name])
            ->all();
        $this->newOwnerId = $reviewedOwnershipTransferCase->new_owner_user_id;
    }

    protected function refuseLockFight(OwnershipTransferContentionException $ownershipTransferContentionException): void
    {
        report($ownershipTransferContentionException);
        $this->refuse($ownershipTransferContentionException->getMessage());
    }

    protected function refuse(string $message): void
    {
        $this->notifyRefusal($message);
        $this->redirect(static::getUrl(['case' => $this->caseId]));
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
                ->visible(fn (): bool => $this->status === OwnershipTransferCaseStatus::Open->value)
                ->mountUsing(fn (Schema $schema) => $schema->fill(['newOwnerUserId' => $this->newOwnerId]))
                ->schema([
                    Select::make('newOwnerUserId')->label('Incoming owner')->options(fn (): array => $this->memberChoices),
                    Textarea::make('notes')->label('Notes'),
                    Repeater::make('artefacts')->label('Proof')->schema([
                        Select::make('type')->options(self::ARTEFACT_TYPES),
                        TextInput::make('reference'),
                        DateTimePicker::make('capturedAt')->label('Captured'),
                    ]),
                ])
                ->action(fn (array $data) => $this->verify($data)),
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
                    Select::make('reasonCode')->label('Reason')->options($this->rejectionReasonChoices()),
                    Textarea::make('reason')->label('Why'),
                ])
                ->action(fn (array $data) => $this->reject($data)),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function rejectionReasonChoices(): array
    {
        return collect(RejectionReasonCode::cases())
            ->mapWithKeys(fn (RejectionReasonCode $rejectionReasonCode): array => [
                $rejectionReasonCode->value => $this->wordFor('rejection_reason_code', $rejectionReasonCode->value),
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function verify(array $data): void
    {
        try {
            $verifyOwnershipTransferCaseCommand = VerifyOwnershipTransferCaseCommand::validateAndCreate([
                ...$data,
                'caseId' => $this->caseId,
                'artefacts' => $this->artefactsFrom($data),
            ]);
        } catch (ValidationException $validationException) {
            throw $this->onTheActionForm($validationException);
        }

        try {
            $this->show(app(VerifyOwnershipTransferCaseInteractor::class)
                ->execute($verifyOwnershipTransferCaseCommand, $this->platformAdmin(), $this->requestOrigin()));
            $this->notifySuccess('The case is verified.');
        } catch (OwnershipTransferCaseNotOpenException|TargetNotMemberException $refusal) {
            $this->refuse($refusal->getMessage());
        } catch (OwnershipTransferContentionException $ownershipTransferContentionException) {
            $this->refuseLockFight($ownershipTransferContentionException);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<array-key, array<string, mixed>>
     */
    protected function artefactsFrom(array $data): array
    {
        /** @var array<array-key, array<string, mixed>> $artefacts */
        $artefacts = $data['artefacts'];

        return array_map(fn (array $artefact): array => [
            ...$artefact,
            'capturedAt' => is_string($artefact['capturedAt'] ?? null)
                ? CarbonImmutable::parse($artefact['capturedAt'])->format(VerifyOwnershipTransferCaseCommand::CAPTURED_AT_FORMAT)
                : null,
        ], $artefacts);
    }

    protected function carryOutTransfer(): void
    {
        $executeOwnershipTransferCaseCommand = ExecuteOwnershipTransferCaseCommand::validateAndCreate(['caseId' => $this->caseId]);

        try {
            $this->show(app(ExecuteOwnershipTransferCaseInteractor::class)
                ->execute($executeOwnershipTransferCaseCommand, $this->platformAdmin(), $this->requestOrigin()));
            $this->notifySuccess('The transfer is carried out.');
        } catch (OwnershipTransferCaseNotVerifiedException|TargetNotMemberException|StaleOwnershipException|SelfTransferBlockedException $refusal) {
            $this->refuse($refusal->getMessage());
        } catch (OwnershipTransferContentionException $ownershipTransferContentionException) {
            $this->refuseLockFight($ownershipTransferContentionException);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function reject(array $data): void
    {
        try {
            $rejectOwnershipTransferCaseCommand = RejectOwnershipTransferCaseCommand::validateAndCreate([...$data, 'caseId' => $this->caseId]);
        } catch (ValidationException $validationException) {
            throw $this->onTheActionForm($validationException);
        }

        try {
            $this->show(app(RejectOwnershipTransferCaseInteractor::class)
                ->execute($rejectOwnershipTransferCaseCommand, $this->platformAdmin(), $this->requestOrigin()));
            $this->notifySuccess('The case is turned down.');
        } catch (OwnershipTransferCaseAlreadyClosedException $ownershipTransferCaseAlreadyClosedException) {
            $this->refuse($ownershipTransferCaseAlreadyClosedException->getMessage());
        } catch (OwnershipTransferContentionException $ownershipTransferContentionException) {
            $this->refuseLockFight($ownershipTransferContentionException);
        }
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
