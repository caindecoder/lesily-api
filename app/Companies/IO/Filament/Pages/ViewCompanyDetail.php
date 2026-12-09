<?php

namespace App\Companies\IO\Filament\Pages;

use App\Models\User;
use Filament\Pages\Page;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Filament\Facades\Filament;
use Livewire\Attributes\Locked;
use App\Companies\Entities\Company;
use App\Companies\Enums\CompanyStatus;
use App\Companies\Entities\CompanyUser;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\RepeatableEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Companies\UseCases\Commands\ViewCompanyDetailCommand;
use App\Companies\UseCases\Interactors\ViewCompanyDetailInteractor;
use App\Companies\UseCases\Commands\RevealOwnerEmergencyContactCommand;
use App\Companies\UseCases\Interactors\RevealOwnerEmergencyContactInteractor;

class ViewCompanyDetail extends Page
{
    protected static ?string $slug = 'companies/{company}';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $companyId;

    /** @var array{name: string, brNumber: string, epfNumber: string, country: string, createdOn: string} */
    public array $overview;

    /** @var array{name: string, email: string} */
    public array $owner;

    /** @var array<int, array{name: string, role: string}> */
    public array $members;

    public bool $ownerHasEmergencyContact;

    public string $status;

    public ?string $plan = null;

    public ?string $trialEndsOn = null;

    public ?string $emergencyContact = null;

    public function mount(string $company): void
    {
        $viewCompanyDetailCommand = ViewCompanyDetailCommand::validateAndCreate(['company' => $company]);
        $viewedCompany = app(ViewCompanyDetailInteractor::class)
            ->execute($viewCompanyDetailCommand, $this->platformAdmin(), RequestOrigin::fromRequest(request()));

        $this->companyId = $viewedCompany->getKey();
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
            ->map(fn (CompanyUser $companyUser): array => ['name' => $companyUser->user->name, 'role' => $companyUser->role->name])
            ->values()
            ->all();
        $this->status = $this->statusWords()[$viewedCompany->status->value];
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
            Action::make('showEmergencyContact')
                ->label('Show emergency contact')
                ->visible(fn (): bool => $this->ownerHasEmergencyContact)
                ->action(fn () => $this->showEmergencyContact()),
        ];
    }

    protected function showEmergencyContact(): void
    {
        $revealOwnerEmergencyContactCommand = RevealOwnerEmergencyContactCommand::validateAndCreate(['company' => $this->companyId]);

        try {
            $companyUser = app(RevealOwnerEmergencyContactInteractor::class)
                ->execute($revealOwnerEmergencyContactCommand, $this->platformAdmin(), RequestOrigin::fromRequest(request()));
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

    /**
     * @return array<string, string>
     */
    protected function statusWords(): array
    {
        return [CompanyStatus::Trial->value => 'On trial', CompanyStatus::TrialExpired->value => 'Trial ended'];
    }

    protected function ownerMembershipOf(Company $company): CompanyUser
    {
        return $company->memberships->where('user_id', $company->owner_id)->sole();
    }

    protected function platformAdmin(): User
    {
        /** @var User $platformAdmin */
        $platformAdmin = Filament::auth()->user();

        return $platformAdmin;
    }
}
