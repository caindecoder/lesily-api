<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use RuntimeException;
use Illuminate\Support\Str;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Entities\CompanyUser;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Companies\UseCases\Commands\ViewCompanyDetailCommand;
use App\Companies\UseCases\Interactors\ViewCompanyDetailInteractor;

class ViewCompanyDetailTest extends PlatformAdminTestCase
{
    use FreeTierCompany;

    protected const string OWNER_NAME = 'Zara Perera';

    protected const string ADMIN_NAME = 'Mala Silva';

    protected const string MEMBER_NAME = 'Amal Fernando';

    protected const string SHARED_NAME = 'Nimal Perera';

    protected const string EARLIER_EMAIL = 'nimal.a@contoso.lk';

    protected const string LATER_EMAIL = 'nimal.b@contoso.lk';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
        $this->platformAdmin = $this->aPlatformAdmin();
    }

    // Sad
    #[Test]
    public function when_staff_open_a_company_that_does_not_exist_then_it_is_not_found_and_no_view_is_recorded(): void
    {
        // Given an id no company has

        // When staff open it
        try {
            $this->viewCompanyDetail((string) Str::uuid7());
            $this->fail('An unknown company was shown.');
        } catch (ModelNotFoundException) {
            // Then nothing is found, and no view is recorded
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
        }
    }

    #[Test]
    public function when_the_view_cannot_be_recorded_then_the_company_is_not_shown(): void
    {
        // Given the audit trail fails after its row is inserted — only the read's transaction can take it back
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When staff open Contoso
        try {
            $this->viewCompanyDetail($this->company->getKey());
            $this->fail('The company was shown although its view could not be recorded.');
        } catch (RuntimeException $runtimeException) {
            // Then the failure surfaces and the view's row is taken back
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
        }
    }

    // Edge
    #[Test]
    public function when_a_member_has_been_removed_then_they_are_not_listed(): void
    {
        // Given Contoso's people named so that name order reverses the order they joined, and its admin removed
        $this->namePeopleAgainstJoinOrder();
        $this->softDeleteMembership($this->company, $this->admin);

        // When staff open Contoso
        $company = $this->viewCompanyDetail($this->company->getKey());

        // Then the employee and the owner are listed by name, and not the removed admin
        $this->assertMembersShown($company, [[$this->member, 'employee'], [$this->owner, 'owner']]);
    }

    #[Test]
    public function when_another_company_has_members_then_only_this_companys_members_are_listed(): void
    {
        // Given Contoso's admin also owns a second company
        $this->namePeopleAgainstJoinOrder();
        $this->aCompanyOwnedByTheAdmin();

        // When staff open Contoso
        $company = $this->viewCompanyDetail($this->company->getKey());

        // Then Contoso's three members are listed, the admin once, as admin
        $this->assertMembersShown($company, [[$this->member, 'employee'], [$this->admin, 'admin'], [$this->owner, 'owner']]);
    }

    #[Test]
    public function when_two_members_share_a_name_then_they_are_listed_by_email(): void
    {
        // Given Contoso's admin and employee share one name, and the employee, who joined after the admin, has the email that sorts first
        $this->shareOneNameAgainstJoinOrder();

        // When staff open Contoso
        $company = $this->viewCompanyDetail($this->company->getKey());

        // Then the two who share a name are listed by email, the employee first
        $this->assertMembersShown($company, [[$this->member, 'employee'], [$this->admin, 'admin'], [$this->owner, 'owner']]);
    }

    // Happy
    #[Test]
    public function when_staff_open_a_company_then_they_see_its_members_and_the_view_is_recorded(): void
    {
        // Given Contoso's people named so that name order reverses the order they joined
        $this->namePeopleAgainstJoinOrder();

        // When staff open Contoso
        $company = $this->viewCompanyDetail($this->company->getKey());

        // Then its three members are listed by name with their roles, and the view is recorded against Contoso
        $this->assertMembersShown($company, [[$this->member, 'employee'], [$this->admin, 'admin'], [$this->owner, 'owner']]);
        $this->assertReadRecorded(AuditAction::CompanyViewed, AuditSubjectType::Company, $this->company);
        $this->assertDatabaseHas('audit_trail', ['event_class' => 'CompanyViewed', 'description' => 'Platform admin viewed a company.']);
    }

    protected function viewCompanyDetail(string $companyId): Company
    {
        return app(ViewCompanyDetailInteractor::class)->execute(
            ViewCompanyDetailCommand::validateAndCreate(['company' => $companyId]),
            $this->platformAdmin,
            new RequestOrigin(self::ORIGIN_IP, self::ORIGIN_USER_AGENT, self::ORIGIN_REQUEST_ID),
        );
    }

    protected function namePeopleAgainstJoinOrder(): void
    {
        $this->owner->update(['name' => self::OWNER_NAME]);
        $this->admin->update(['name' => self::ADMIN_NAME]);
        $this->member->update(['name' => self::MEMBER_NAME]);
    }

    /**
     * @param  list<array{User, string}>  $expected
     */
    protected function assertMembersShown(Company $company, array $expected): void
    {
        $this->assertSame(
            array_map(fn (array $memberAndRole): mixed => $memberAndRole[0]->getKey(), $expected),
            $company->memberships->map(fn (CompanyUser $companyUser): mixed => $companyUser->user->getKey())->all(),
        );
        $this->assertSame(
            array_column($expected, 1),
            $company->memberships->map(fn (CompanyUser $companyUser): string => $companyUser->role->code)->all(),
        );
    }

    protected function shareOneNameAgainstJoinOrder(): void
    {
        $this->owner->update(['name' => self::OWNER_NAME]);
        $this->admin->update(['name' => self::SHARED_NAME, 'email' => self::LATER_EMAIL]);
        $this->member->update(['name' => self::SHARED_NAME, 'email' => self::EARLIER_EMAIL]);
    }
}
