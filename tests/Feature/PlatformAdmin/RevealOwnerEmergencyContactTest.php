<?php

namespace Tests\Feature\PlatformAdmin;

use RuntimeException;
use Illuminate\Support\Str;
use Tests\Concerns\FreeTierCompany;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Entities\CompanyUser;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Companies\UseCases\Commands\RevealOwnerEmergencyContactCommand;
use App\Companies\UseCases\Interactors\RevealOwnerEmergencyContactInteractor;

class RevealOwnerEmergencyContactTest extends PlatformAdminTestCase
{
    use FreeTierCompany;

    protected const string NEW_OWNER_CONTACT_NAME = 'Nimal Jayasuriya';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
        $this->platformAdmin = $this->aPlatformAdmin();
    }

    // Sad
    #[Test]
    public function when_staff_reveal_the_contact_of_a_company_that_does_not_exist_then_it_is_not_found_and_nothing_is_recorded(): void
    {
        // Given an id no company has

        // When staff ask for its owner's emergency contact
        try {
            $this->revealOwnerEmergencyContact((string) Str::uuid7());
            $this->fail('A contact was revealed for an unknown company.');
        } catch (ModelNotFoundException) {
            // Then nothing is found, and nothing is recorded
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
        }
    }

    #[Test]
    public function when_the_owner_has_no_emergency_contact_then_nothing_is_revealed_or_recorded(): void
    {
        // Given Contoso's owner has no emergency contact, as an owner made by an ownership transfer
        $this->clearTheOwnersEmergencyContact();

        // When staff ask for it
        try {
            $this->revealOwnerEmergencyContact($this->company->getKey());
            $this->fail('A contact was revealed although none is set.');
        } catch (ModelNotFoundException) {
            // Then nothing is found, and nothing is recorded
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
        }
    }

    #[Test]
    public function when_the_reveal_cannot_be_recorded_then_the_contact_is_not_shown(): void
    {
        // Given the audit trail fails after its row is inserted — only the read's transaction can take it back
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When staff ask for Contoso's owner's emergency contact
        try {
            $this->revealOwnerEmergencyContact($this->company->getKey());
            $this->fail('The contact was shown although its showing could not be recorded.');
        } catch (RuntimeException $runtimeException) {
            // Then the failure surfaces and the showing's row is taken back
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
        }
    }

    // Edge
    #[Test]
    public function when_a_former_owner_still_holds_a_contact_then_only_the_owners_is_revealed(): void
    {
        // Given ownership has moved to Contoso's employee, who has set a contact; the former owner keeps theirs
        $this->moveOwnershipToTheMemberWithAContact();

        // When staff ask for Contoso's owner's emergency contact
        $companyUser = $this->revealOwnerEmergencyContact($this->company->getKey());

        // Then the new owner's contact is revealed
        $this->assertSame([$this->member->getKey(), self::NEW_OWNER_CONTACT_NAME], [$companyUser->user_id, $companyUser->emergency_contact_name]);
    }

    // Happy
    #[Test]
    public function when_staff_reveal_the_owners_emergency_contact_then_they_see_it_and_the_reveal_is_recorded(): void
    {
        // Given Contoso as built, its owner's contact set at signup

        // When staff ask for Contoso's owner's emergency contact
        $companyUser = $this->revealOwnerEmergencyContact($this->company->getKey());

        // Then the owner's contact is revealed, and the showing is recorded against the owner
        $this->assertSame(
            [self::READY_MADE_CONTACT_NAME, self::READY_MADE_CONTACT_EMAIL, self::READY_MADE_CONTACT_PHONE, self::READY_MADE_CONTACT_RELATIONSHIP],
            [$companyUser->emergency_contact_name, $companyUser->emergency_contact_email, $companyUser->emergency_contact_phone, $companyUser->emergency_contact_relationship],
        );
        $this->assertReadRecorded(AuditAction::EmergencyContactViewed, AuditSubjectType::User, $this->owner);
    }

    protected function revealOwnerEmergencyContact(string $companyId): CompanyUser
    {
        return app(RevealOwnerEmergencyContactInteractor::class)->execute(
            RevealOwnerEmergencyContactCommand::validateAndCreate(['company' => $companyId]),
            $this->platformAdmin,
            new RequestOrigin(self::ORIGIN_IP, self::ORIGIN_USER_AGENT, self::ORIGIN_REQUEST_ID),
        );
    }

    protected function clearTheOwnersEmergencyContact(): void
    {
        CompanyUser::query()
            ->where('company_id', $this->company->getKey())
            ->where('user_id', $this->owner->getKey())
            ->update(['emergency_contact_name' => null, 'emergency_contact_email' => null, 'emergency_contact_phone' => null, 'emergency_contact_relationship' => null]);
    }

    protected function moveOwnershipToTheMemberWithAContact(): void
    {
        $this->company->update(['owner_id' => $this->member->getKey()]);
        CompanyUser::query()
            ->where('company_id', $this->company->getKey())
            ->where('user_id', $this->member->getKey())
            ->sole()
            ->update(['emergency_contact_name' => self::NEW_OWNER_CONTACT_NAME, 'emergency_contact_email' => 'nimal@contoso.lk', 'emergency_contact_phone' => '+94771112222', 'emergency_contact_relationship' => 'brother']);
    }
}
