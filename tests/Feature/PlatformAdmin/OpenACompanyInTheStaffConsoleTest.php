<?php

namespace Tests\Feature\PlatformAdmin;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use App\Companies\Enums\CompanyStatus;
use PHPUnit\Framework\Attributes\Test;
use Filament\Notifications\Notification;
use App\Foundation\Billing\Enums\BillingPlan;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Companies\IO\Filament\Pages\ViewCompanyDetail;
use App\Compliance\Dsar\IO\Filament\Pages\ListDsarRequests;
use App\Billing\Invoices\IO\Filament\Pages\ListCompanyInvoices;
use App\Companies\IO\Filament\Pages\ListOwnershipTransferCases;
use App\Foundation\AuditTrail\IO\Filament\Pages\ListAuditTrail;
use App\Compliance\Breach\IO\Filament\Pages\ListBreachIncidents;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

class OpenACompanyInTheStaffConsoleTest extends PlatformAdminTestCase
{
    protected const string TRIAL_ENDS_ON = '2026-12-30';

    protected const string OWNER_NAME = 'Zara Perera';

    protected const string ADMIN_NAME = 'Mala Silva';

    protected const string MEMBER_NAME = 'Amal Fernando';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
        config(['app.debug' => false]);
        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
    }

    // Sad
    #[Test]
    public function when_a_signed_in_person_who_is_not_staff_opens_a_company_page_then_nothing_is_found(): void
    {
        // Given Contoso's owner, who is not on the staff list

        // When they open Contoso's page
        $response = $this->openTheCompanyDetailAs($this->owner, $this->company->getKey());

        // Then nothing is found, and no view is recorded
        $response->assertNotFound();
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_staff_open_the_page_of_an_unknown_company_then_nothing_is_found_and_no_view_is_recorded(): void
    {
        // Given an id no company has

        // When staff open its page
        $response = $this->openTheCompanyDetailAs($this->platformAdmin, (string) Str::uuid7());

        // Then nothing is found, and no view is recorded
        $response->assertNotFound();
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_the_contact_is_gone_by_the_time_staff_click_show_then_the_refusal_is_shown(): void
    {
        // Given Contoso's page is open, and then its owner no longer has an emergency contact
        $testable = $this->openTheCompanyDetail();
        $this->clearTheOwnersEmergencyContact();

        // When staff choose "Show emergency contact"
        $testable->callAction('showEmergencyContact');

        // Then the refusal is shown, and only the page's view is recorded
        $testable->assertNotified(Notification::make()->title('No emergency contact is set.')->danger());
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
    }

    #[Test]
    public function when_the_page_is_tampered_to_hold_another_company_then_the_change_is_refused(): void
    {
        // Given Contoso's page is open, and another company the ready-made admin owns
        $testable = $this->openTheCompanyDetail();
        $otherCompany = $this->aCompanyOwnedByTheAdmin();

        // When a request rewrites the company the page holds
        try {
            $testable->set('companyId', $otherCompany->getKey());
            $this->fail('The page let its company be rewritten.');
        } catch (CannotUpdateLockedPropertyException) {
            // Then the change is refused, and only Contoso's view is recorded
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        }
    }

    #[Test]
    #[DataProvider('provideCompanyPageFields')]
    public function when_the_page_is_sent_back_what_it_shows_then_the_change_is_refused(string $field): void
    {
        // Given Contoso's page is open, and what the page shows in the field
        $testable = $this->openTheCompanyDetail();
        $shownValue = $testable->get($field);

        // When a request sends that value back to the page
        try {
            $testable->set($field, $shownValue);
            $this->fail("The page let {$field} be rewritten.");
        } catch (CannotUpdateLockedPropertyException $cannotUpdateLockedPropertyException) {
            // Then the change is refused, naming the locked property
            $this->assertSame($field, $cannotUpdateLockedPropertyException->property);
        }
    }

    // Edge
    #[Test]
    public function when_the_owner_has_no_emergency_contact_then_no_show_action_is_offered(): void
    {
        // Given Contoso's owner has no emergency contact, as an owner made by an ownership transfer
        $this->clearTheOwnersEmergencyContact();

        // When staff open Contoso's page
        $testable = $this->openTheCompanyDetail();

        // Then the Owner section says none is set, and "Show emergency contact" is not offered
        $this->assertNoContactOffered($testable);
    }

    #[Test]
    public function when_the_company_is_on_its_trial_then_its_page_shows_no_plan_and_the_date_its_trial_ends(): void
    {
        // Given Contoso as signup leaves it, on its trial with no plan
        $this->putOnTrial($this->company, CarbonImmutable::parse(self::TRIAL_ENDS_ON));

        // When staff open Contoso's page
        $testable = $this->openTheCompanyDetail();

        // Then its status is on trial, it holds no plan, and its trial's end date is shown
        $testable->assertSeeTextInOrder(['On trial', '—', self::TRIAL_ENDS_ON]);
    }

    #[Test]
    public function when_the_company_trial_has_ended_then_its_page_shows_trial_ended(): void
    {
        // Given Contoso's trial has ended
        $this->company->update(['status' => CompanyStatus::TrialExpired]);

        // When staff open Contoso's page
        $testable = $this->openTheCompanyDetail();

        // Then its status is trial ended
        $testable->assertSee('Trial ended');
    }

    #[Test]
    public function when_the_company_holds_a_plan_then_its_page_shows_the_plan(): void
    {
        // Given Contoso holds the Enterprise plan
        $this->company->update(['current_billing_plan' => BillingPlan::Enterprise]);

        // When staff open Contoso's page
        $testable = $this->openTheCompanyDetail();

        // Then its plan is shown
        $testable->assertSee(BillingPlan::Enterprise->label());
    }

    // Happy
    #[Test]
    public function when_staff_click_show_emergency_contact_then_the_contact_is_shown_and_the_reveal_is_recorded(): void
    {
        // Given Contoso's page is open
        $testable = $this->openTheCompanyDetail();

        // When staff choose "Show emergency contact"
        $testable->callAction('showEmergencyContact');

        // Then the owner's contact is shown in the Owner section, and the showing is recorded
        $this->assertContactShown($testable);
        $this->assertDatabaseHas('audit_trail', ['action' => 'emergency_contact_viewed', 'actor_user_id' => $this->platformAdmin->getKey(), 'subject_id' => $this->owner->getKey(), 'company_id' => $this->company->getKey()]);
    }

    #[Test]
    public function when_staff_click_invoices_then_the_companys_invoice_list_opens(): void
    {
        // Given Contoso

        // When staff open its page in the console
        $testable = $this->openTheCompanyDetail();

        // Then its Invoices button opens Contoso's invoice list
        $testable->assertActionHasUrl('invoices', ListCompanyInvoices::getUrl(['company' => $this->company->getKey()]));
    }

    #[Test]
    public function when_staff_click_ownership_transfer_cases_then_the_companys_cases_open(): void
    {
        // Given Contoso

        // When staff open its page in the console
        $testable = $this->openTheCompanyDetail();

        // Then its Ownership-transfer cases button opens the case queue for Contoso alone
        $testable->assertActionHasUrl('ownershipTransferCases', ListOwnershipTransferCases::getUrl(['company' => $this->company->getKey()]));
    }

    #[Test]
    public function when_staff_click_dsar_requests_then_the_companys_requests_open(): void
    {
        // Given Contoso

        // When staff open its page in the console
        $testable = $this->openTheCompanyDetail();

        // Then its DSAR requests button opens the DSAR queue for Contoso alone
        $testable->assertActionHasUrl('dsarRequests', ListDsarRequests::getUrl(['company' => $this->company->getKey()]));
    }

    #[Test]
    public function when_staff_click_breach_incidents_then_the_queue_opens_for_that_company(): void
    {
        // Given Contoso

        // When staff open its page in the console
        $testable = $this->openTheCompanyDetail();

        // Then its Breach incidents button opens the breach queue for Contoso alone
        $testable->assertActionHasUrl('breachIncidents', ListBreachIncidents::getUrl(['company' => $this->company->getKey()]));
    }

    #[Test]
    public function when_staff_click_audit_trail_then_the_companys_audit_trail_opens(): void
    {
        // Given Contoso

        // When staff open its page in the console
        $testable = $this->openTheCompanyDetail();

        // Then its Audit trail button opens the audit trail filtered to Contoso
        $testable->assertActionHasUrl('auditTrail', ListAuditTrail::getUrl(['filters' => ['who' => ['company' => $this->company->getKey()]]]));
    }

    #[Test]
    public function when_staff_open_a_company_page_then_its_details_are_shown_with_the_contact_hidden_and_the_view_is_recorded(): void
    {
        // Given Contoso's owner named to sort after its other members
        $this->owner->update(['name' => self::OWNER_NAME]);
        $this->admin->update(['name' => self::ADMIN_NAME]);
        $this->member->update(['name' => self::MEMBER_NAME]);

        // And staff are on a known device
        $this->fromADevice();

        // When staff open Contoso's page
        $response = $this->openTheCompanyDetailAs($this->platformAdmin, $this->company->getKey());

        // Then its details, owner and members are shown, the contact stays hidden, and the view is recorded as theirs
        $this->assertCompanyPageShown($response);
        $this->assertDatabaseHas('audit_trail', ['action' => 'company_viewed', 'actor_user_id' => $this->platformAdmin->getKey(), 'company_id' => $this->company->getKey()]);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertEveryRowCameFrom($response, $this->platformAdmin, AuditEntry::STAFF_ROLE_CODE);
    }

    #[Test]
    public function when_staff_show_the_emergency_contact_then_its_audit_row_records_where_the_request_came_from(): void
    {
        // Given Contoso's page open from a known device
        $this->fromADevice();
        $snapshot = $this->pageSnapshotFrom($this->openTheCompanyDetailAs($this->platformAdmin, $this->company->getKey()), ViewCompanyDetail::class);

        // When staff click show emergency contact, an action with no confirmation that runs as it is clicked
        $response = $this->mountOnTheConsole($snapshot, 'showEmergencyContact');

        // Then the showing's audit row names the staff member, the device and this request
        $this->assertEveryRowCameFrom($response, $this->platformAdmin, AuditEntry::STAFF_ROLE_CODE);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideCompanyPageFields(): array
    {
        return [
            'the overview' => ['overview'],
            'the owner' => ['owner'],
            'the members' => ['members'],
            'whether the owner has an emergency contact' => ['ownerHasEmergencyContact'],
            'the status' => ['status'],
            'the plan' => ['plan'],
            'the date the trial ends' => ['trialEndsOn'],
            'the emergency contact' => ['emergencyContact'],
        ];
    }

    protected function assertNoContactOffered(Testable $testable): void
    {
        $testable->assertSee('None set');
        $testable->assertActionHidden('showEmergencyContact');
    }

    protected function assertContactShown(Testable $testable): void
    {
        $testable->assertSeeText([self::READY_MADE_CONTACT_NAME, self::READY_MADE_CONTACT_RELATIONSHIP, self::READY_MADE_CONTACT_PHONE, self::READY_MADE_CONTACT_EMAIL]);
        $testable->assertDontSeeText('Hidden');
    }

    protected function assertCompanyPageShown(TestResponse $response): void
    {
        $response->assertOk();
        $response->assertSeeTextInOrder(['Contoso', $this->company->br_number, $this->company->epf_number, 'LK', $this->company->created_at->format('Y-m-d')]);
        $response->assertSeeTextInOrder([self::OWNER_NAME, $this->owner->email, 'Hidden']);
        $response->assertSeeTextInOrder([self::MEMBER_NAME, 'Employee', self::ADMIN_NAME, 'Admin', self::OWNER_NAME, 'Owner']);
        $response->assertDontSee(self::READY_MADE_CONTACT_NAME);
    }
}
