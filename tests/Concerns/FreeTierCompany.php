<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Companies\Entities\Company;
use Tests\Feature\Billing\HasSubscription;
use App\Foundation\Billing\Enums\BillingPlan;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Billing\Subscriptions\Aggregates\Subscription;
use App\Companies\UseCases\Commands\CreateCompanyCommand;
use Tests\Feature\Companies\Memberships\CreatesMemberships;
use App\Companies\UseCases\Interactors\CreateCompanyInteractor;

trait FreeTierCompany
{
    use CreatesMemberships, HasSubscription;

    protected const int SIGNUP_AUDIT_ROWS = 4;

    protected const int READY_MADE_AUDIT_ROWS = self::SIGNUP_AUDIT_ROWS;

    protected const int READY_MADE_NON_CONSENT_EVENTS = 5;

    protected const int READY_MADE_EVENTS = 11;

    protected const int READY_MADE_CONTACT_EVENTS = 1;

    protected const int READY_MADE_PEOPLE = 3;

    protected const string READY_MADE_COMPANY_NAME = 'Contoso';

    protected const string READY_MADE_CONTACT_NAME = 'Kamala Perera';

    protected const string READY_MADE_CONTACT_EMAIL = 'kamala@contoso.lk';

    protected const string READY_MADE_CONTACT_PHONE = '+94771234567';

    protected const string READY_MADE_CONTACT_RELATIONSHIP = 'spouse';

    protected Company $company;

    protected User $owner;

    protected User $admin;

    protected User $member;

    protected function makeFreeTierCompany(): void
    {
        $this->seedRbacCatalog();
        $this->owner = User::factory()->create();
        $this->company = $this->createFreeCompanyFor($this->owner);
        $this->admin = $this->aCompanyMember($this->company, 'admin');
        $this->member = $this->aCompanyMember($this->company);
    }

    protected function createFreeCompanyFor(User $owner): Company
    {
        $company = $this->createCompanyOnTrialFor($owner);

        Subscription::retrieve($this->subscriptionOf($company)->getKey())
            ->endTrial('trial-expired')
            ->persist();
        $company->update(['current_billing_plan' => BillingPlan::Free, 'trial_ends_at' => null]);

        return $company;
    }

    /**
     * Contoso as signup leaves it: created through the real interactor, on its one live trial.
     */
    protected function createCompanyOnTrialFor(User $owner): Company
    {
        return app(CreateCompanyInteractor::class)->execute(CreateCompanyCommand::from([
            'name' => self::READY_MADE_COMPANY_NAME,
            'brNumber' => fake()->unique()->numerify('PV-########'),
            'epfNumber' => fake()->unique()->numerify('EPF-#######'),
            'country' => 'LK',
            'owner' => $owner,
            'emergencyContactName' => self::READY_MADE_CONTACT_NAME,
            'emergencyContactEmail' => self::READY_MADE_CONTACT_EMAIL,
            'emergencyContactPhone' => self::READY_MADE_CONTACT_PHONE,
            'emergencyContactRelationship' => self::READY_MADE_CONTACT_RELATIONSHIP,
        ]), new RequestOrigin('198.51.100.4', null, null));
    }

    protected function memberWithRole(string $roleCode): User
    {
        return match ($roleCode) {
            'owner' => $this->owner,
            'admin' => $this->admin,
            'employee' => $this->member,
            default => $this->aCompanyMember($this->company, $roleCode),
        };
    }
}
