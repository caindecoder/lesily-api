<?php

namespace App\Companies\IO\Filament\Pages;

use Throwable;
use Filament\Pages\Page;
use Illuminate\Support\Str;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use App\Companies\Entities\Company;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Cache;
use App\Companies\Entities\CompanyUser;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Validation\ValidationException;
use Filament\Infolists\Components\RepeatableEntry;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Compliance\Dsar\IO\Filament\Pages\ListDsarRequests;
use App\Companies\UseCases\Commands\ViewCompanyDetailCommand;
use App\Billing\Invoices\IO\Filament\Pages\ListCompanyInvoices;
use App\Compliance\Breach\IO\Filament\Pages\ListBreachIncidents;
use App\Companies\UseCases\Interactors\ViewCompanyDetailInteractor;
use App\Companies\UseCases\Commands\OpenOwnershipTransferCaseCommand;
use App\Companies\UseCases\Commands\RevealOwnerEmergencyContactCommand;
use App\Foundation\Auth\IO\Filament\Concerns\ActsAsTheSignedInStaffMember;
use App\Companies\UseCases\Interactors\OpenOwnershipTransferCaseInteractor;
use App\Companies\UseCases\Interactors\RevealOwnerEmergencyContactInteractor;

class ViewCompanyDetail extends Page
{
    use ActsAsTheSignedInStaffMember;

    protected static ?string $slug = 'companies/{company}';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $companyId;

    /** @var array{name: string, brNumber: string, epfNumber: string, country: string, createdOn: string} */
    #[Locked]
    public array $overview;

    /** @var array{name: string, email: string} */
    #[Locked]
    public array $owner;

    /** @var array<int, array{id: string, name: string, role: string}> */
    #[Locked]
    public array $members;

    #[Locked]
    public bool $ownerHasEmergencyContact;

    #[Locked]
    public string $status;

    #[Locked]
    public ?string $plan = null;

    #[Locked]
    public ?string $trialEndsOn = null;

    #[Locked]
    public ?string $emergencyContact = null;

    #[Locked]
    public string $openCaseToken;

    public function mount(string $company): void
    {
        $viewCompanyDetailCommand = ViewCompanyDetailCommand::validateAndCreate(['company' => $company]);
        $viewedCompany = app(ViewCompanyDetailInteractor::class)
            ->execute($viewCompanyDetailCommand, $this->platformAdmin(), $this->requestOrigin());

        $this->companyId = $viewedCompany->getKey();
        $this->openCaseToken = Str::uuid()->toString();
        $this->overview = [
            'name' => $viewedCompany->name,
            'brNumber' => $viewedCompany->br_number,
            'epfNumber' => $viewedCompany->epf_number,
            'country' => $viewedCompany->country,
            'createdOn' => $viewedCompany->created_at->format('Y-m-d'),
        ];
        $companyUser = $this->ownerMembershipOf($viewedCompany);
        $this->owner = ['name' => $companyUser->user->name, 'email' => $companyUser->user->email];
        $this->members = $viewedCompany->memberships
            ->map(fn (CompanyUser $companyUser): array => ['id' => $companyUser->user_id, 'name' => $companyUser->user->name, 'role' => $companyUser->role->name])
            ->values()
            ->all();
        $this->status = $viewedCompany->status->label();
        $this->plan = $viewedCompany->current_billing_plan?->label();
        $this->trialEndsOn = $viewedCompany->trial_ends_at?->format('Y-m-d');
        $this->ownerHasEmergencyContact = $companyUser->emergency_contact_name !== null;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Overview')->schema([
                TextEntry::make('name')->state(fn (): string => $this->overview['name']),
                TextEntry::make('brNumber')->label('BR number')->state(fn (): string => $this->overview['brNumber']),
                TextEntry::make('epfNumber')->label('EPF number')->state(fn (): string => $this->overview['epfNumber']),
                TextEntry::make('country')->state(fn (): string => $this->overview['country']),
                TextEntry::make('status')->state(fn (): string => $this->status),
                TextEntry::make('plan')->state(fn (): ?string => $this->plan)->placeholder('—'),
                TextEntry::make('trialEndsOn')->label('Trial ends')->state(fn (): ?string => $this->trialEndsOn)->placeholder('—'),
                TextEntry::make('createdOn')->label('Created')->state(fn (): string => $this->overview['createdOn']),
            ]),
            Section::make('Owner')->schema([
                TextEntry::make('ownerName')->label('Name')->state(fn (): string => $this->owner['name']),
                TextEntry::make('ownerEmail')->label('Email')->state(fn (): string => $this->owner['email']),
                TextEntry::make('emergencyContact')
                    ->label('Emergency contact')
                    ->state(fn (): string => $this->emergencyContact ?? ($this->ownerHasEmergencyContact ? 'Hidden' : 'None set')),
            ]),
            Section::make('Members')->schema([
                RepeatableEntry::make('members')
                    ->hiddenLabel()
                    ->state(fn (): array => $this->members)
                    ->schema([TextEntry::make('name'), TextEntry::make('role')]),
            ]),
        ]);
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('invoices')
                ->url(fn (): string => ListCompanyInvoices::getUrl(['company' => $this->companyId])),
            Action::make('ownershipTransferCases')
                ->label('Ownership-transfer cases')
                ->url(fn (): string => ListOwnershipTransferCases::getUrl(['company' => $this->companyId])),
            Action::make('dsarRequests')
                ->label('DSAR requests')
                ->url(fn (): string => ListDsarRequests::getUrl(['company' => $this->companyId])),
            Action::make('breachIncidents')
                ->label('Breach incidents')
                ->url(fn (): string => ListBreachIncidents::getUrl(['company' => $this->companyId])),
            Action::make('showEmergencyContact')
                ->label('Show emergency contact')
                ->visible(fn (): bool => $this->ownerHasEmergencyContact)
                ->action(fn () => $this->showEmergencyContact()),
            Action::make('openOwnershipTransferCase')
                ->label('Open ownership-transfer case')
                ->schema([
                    Textarea::make('requestedContext')->label('What was asked'),
                    Select::make('newOwnerUserId')->label('Incoming owner')->options(fn (): array => array_column($this->members, 'name', 'id')),
                ])
                ->action(fn (array $data) => $this->openOwnershipTransferCase($data)),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function openOwnershipTransferCase(array $data): void
    {
        if (! $this->claimOpenCaseToken()) {
            $this->notifyRefusal('This form was already submitted.');

            return;
        }

        try {
            $openOwnershipTransferCaseCommand = OpenOwnershipTransferCaseCommand::validateAndCreate([...$data, 'companyId' => $this->companyId]);
            $ownershipTransferCase = app(OpenOwnershipTransferCaseInteractor::class)
                ->execute($openOwnershipTransferCaseCommand, $this->platformAdmin(), $this->requestOrigin());
            $this->notifySuccess('The ownership-transfer case is open.');
            $this->redirect(ReviewOwnershipTransferCase::getUrl(['case' => $ownershipTransferCase->getKey()]));
        } catch (ValidationException $validationException) {
            $this->releaseOpenCaseToken();

            throw $this->onTheActionForm($validationException);
        } catch (Throwable $throwable) {
            $this->releaseOpenCaseToken();

            throw $throwable;
        }
    }

    protected function showEmergencyContact(): void
    {
        $revealOwnerEmergencyContactCommand = RevealOwnerEmergencyContactCommand::validateAndCreate(['company' => $this->companyId]);

        try {
            $companyUser = app(RevealOwnerEmergencyContactInteractor::class)
                ->execute($revealOwnerEmergencyContactCommand, $this->platformAdmin(), $this->requestOrigin());
            $this->emergencyContact = implode(' · ', [
                $companyUser->emergency_contact_name,
                $companyUser->emergency_contact_relationship,
                $companyUser->emergency_contact_phone,
                $companyUser->emergency_contact_email,
            ]);
        } catch (ModelNotFoundException) {
            Notification::make()->title('No emergency contact is set.')->danger()->send();
        }
    }

    protected function claimOpenCaseToken(): bool
    {
        return Cache::add($this->openCaseToken, true, now()->addHour());
    }

    protected function releaseOpenCaseToken(): void
    {
        Cache::forget($this->openCaseToken);
    }

    protected function ownerMembershipOf(Company $company): CompanyUser
    {
        return $company->memberships->where('user_id', $company->owner_id)->sole();
    }
}
