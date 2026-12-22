<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use RuntimeException;
use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Entities\CompanyUser;
use App\Consent\Events\ConsentRecorded;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Companies\UseCases\Commands\OpenOwnershipTransferCaseCommand;
use App\Companies\UseCases\Interactors\OpenOwnershipTransferCaseInteractor;

class OpenOwnershipTransferCaseTest extends OwnershipTransferCasesTestCase
{
    // Sad
    #[Test]
    #[DataProvider('invalidCasePayloadProvider')]
    public function when_the_case_payload_is_invalid_then_the_case_is_refused(array $overrides, string $field, string $message): void
    {
        // Given Contoso, and a payload carrying this row's defect
        $payload = $this->validPayload($overrides);

        try {
            // When staff open the case
            $this->openCase($payload);
            $this->fail('The case was opened.');
        } catch (ValidationException $validationException) {
            // Then the case is refused on the offending field and nothing is written
            $this->assertFieldRefused($validationException, $field, $message);
            $this->assertNoCaseOpened();
        }
    }

    #[Test]
    public function when_the_proposed_incoming_owner_is_not_a_member_of_the_company_then_the_case_is_refused(): void
    {
        // Given a live member of another company, whom only the company check can refuse
        $newOwner = $this->aCompanyMember(Company::factory()->create());

        try {
            // When staff open Contoso's case proposing them
            $this->openCase($this->validPayload(['newOwnerUserId' => $newOwner->getKey()]));
            $this->fail('The case was opened.');
        } catch (ValidationException $validationException) {
            // Then the case is refused on the proposed owner and nothing is written
            $this->assertFieldRefused($validationException, 'newOwnerUserId', 'The selected new owner user id is invalid.');
            $this->assertNoCaseOpened();
        }
    }

    #[Test]
    public function when_the_proposed_incoming_owner_holds_only_a_removed_membership_then_the_case_is_refused(): void
    {
        // Given Contoso's member, whose membership was removed
        $this->softDeleteMembership($this->company, $this->member);

        try {
            // When staff open the case proposing them
            $this->openCase($this->validPayload(['newOwnerUserId' => $this->member->getKey()]));
            $this->fail('The case was opened.');
        } catch (ValidationException $validationException) {
            // Then the case is refused on the proposed owner and nothing is written
            $this->assertFieldRefused($validationException, 'newOwnerUserId', 'The selected new owner user id is invalid.');
            $this->assertNoCaseOpened();
        }
    }

    #[Test]
    public function when_the_audit_write_fails_then_no_case_row_survives(): void
    {
        // Given an audit write that fails after its row is inserted
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        try {
            // When staff open a case
            $this->openCase($this->validPayload());
            $this->fail('The case was opened.');
        } catch (RuntimeException $runtimeException) {
            // Then the case and its audit row are both rolled back
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
            $this->assertNoCaseOpened();
        }
    }

    // Edge
    #[Test]
    public function when_the_incoming_owner_is_not_yet_known_then_the_case_opens_without_one(): void
    {
        // Given nobody has been proposed as the incoming owner
        // When staff open the case with only the company and what was asked
        $ownershipTransferCase = $this->expectingNoRefusal(fn (): OwnershipTransferCase => $this->openCase($this->validPayload()));

        // Then the case is open with no incoming owner, and the opening is recorded
        $this->assertCaseOpened(['new_owner_user_id' => null]);
        $this->assertCaseOpenAudited($ownershipTransferCase);
    }

    #[Test]
    public function when_another_company_stands_beside_then_the_case_records_the_named_company_and_its_owner(): void
    {
        // Given Contoso, and another company with an owner of its own
        $otherCompany = $this->aCompanyOwnedByAMember(Company::factory());

        // When staff open a case for the other company
        $ownershipTransferCase = $this->expectingNoRefusal(fn (): OwnershipTransferCase => $this->openCase($this->validPayload(['companyId' => $otherCompany->getKey()])));

        // Then the case is that company's, and expects that company's owner
        $this->assertOpenedForCompanyAndItsOwner($ownershipTransferCase, $otherCompany);
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_opening_keeps_them_cut_to_size(): void
    {
        // Given a browser whose name and request id are 300 characters each
        $requestOrigin = $this->oversizedStaffOrigin();

        // When staff open a case from it
        $this->openCase($this->validPayload(), $requestOrigin);

        // Then the opening is recorded with both cut to the column's size
        $this->assertStaffRowKeptCutToSize(AuditAction::CaseOpened);
    }

    // Happy
    #[Test]
    public function when_a_case_is_opened_then_the_companys_live_owner_is_recorded_as_its_expected_owner(): void
    {
        // Given Contoso and its live owner
        // When staff open a case for it
        $ownershipTransferCase = $this->openCase($this->validPayload());

        // Then the case expects that owner
        $this->assertOpenedForCompanyAndItsOwner($ownershipTransferCase, $this->company);
    }

    #[Test]
    public function when_staff_open_a_case_for_a_company_then_the_case_is_on_the_record(): void
    {
        // Given Contoso, and its member proposed as the incoming owner
        // When staff open the case naming them
        $ownershipTransferCase = $this->openCase($this->validPayload(['newOwnerUserId' => $this->member->getKey()]));

        // Then the case is on the record, the opening is recorded, and nothing about Contoso changed
        $this->assertCaseOpened(['new_owner_user_id' => $this->member->getKey()]);
        $this->assertCaseOpenAudited($ownershipTransferCase);
        $this->assertCompanyUntouched($this->member);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidCasePayloadProvider(): array
    {
        return [
            'null companyId' => [['companyId' => null], 'companyId', 'The company id field is required.'],
            'malformed companyId' => [['companyId' => 'not-a-uuid'], 'companyId', 'The company id field must be a valid UUID.'],
            'unknown companyId' => [['companyId' => '01980000-0000-7000-8000-000000000000'], 'companyId', 'The selected company id is invalid.'],
            'empty requestedContext' => [['requestedContext' => ''], 'requestedContext', 'The requested context field is required.'],
            'overlong requestedContext' => [['requestedContext' => str_repeat('a', 1001)], 'requestedContext', 'The requested context field must not be greater than 1000 characters.'],
            'malformed newOwnerUserId' => [['newOwnerUserId' => 'not-a-uuid'], 'newOwnerUserId', 'The new owner user id field must be a valid UUID.'],
        ];
    }

    protected function validPayload(array $overrides = []): array
    {
        return [
            'companyId' => $this->company->getKey(),
            'requestedContext' => 'Owner deceased; brother called support claiming next-of-kin, death certificate offered.',
            ...$overrides,
        ];
    }

    protected function openCase(array $input, ?RequestOrigin $requestOrigin = null): OwnershipTransferCase
    {
        return app(OpenOwnershipTransferCaseInteractor::class)->execute(
            OpenOwnershipTransferCaseCommand::validateAndCreate($input),
            $this->platformAdmin,
            $requestOrigin ?? $this->staffOrigin(),
        );
    }

    protected function assertNoCaseOpened(): void
    {
        $this->assertDatabaseCount('ownership_transfer_cases', 0);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    /**
     * One open case for Contoso holds what was asked word for word, plus $expected.
     */
    protected function assertCaseOpened(array $expected): void
    {
        $this->assertDatabaseCount('ownership_transfer_cases', 1);
        $this->assertDatabaseHas('ownership_transfer_cases', [
            'company_id' => $this->company->getKey(),
            'status' => 'open',
            'closed_outcome' => null,
            'requested_context' => $this->validPayload()['requestedContext'],
            ...$expected,
        ]);
    }

    protected function assertCaseOpenAudited(OwnershipTransferCase $ownershipTransferCase): void
    {
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertCaseActionAudited($ownershipTransferCase, $this->staffOrigin(), [
            'event_class' => 'OwnershipTransferCaseOpened',
            'action' => 'case_opened',
            'description' => 'Platform admin opened an ownership-transfer case.',
            'stored_event_id' => null,
            'severity' => 'critical',
        ]);
    }

    /**
     * The stored case names $company and the owner it had when the case was opened.
     */
    protected function assertOpenedForCompanyAndItsOwner(OwnershipTransferCase $ownershipTransferCase, Company $company): void
    {
        $this->assertDatabaseHas('ownership_transfer_cases', [
            'id' => $ownershipTransferCase->getKey(),
            'company_id' => $company->getKey(),
            'expected_owner_user_id' => $company->owner_id,
        ]);
    }

    /**
     * Contoso keeps its owner, its history gains no event, and $newOwner keeps their role.
     */
    protected function assertCompanyUntouched(User $newOwner): void
    {
        $this->assertSame($this->owner->getKey(), $this->company->refresh()->owner_id);

        $this->assertSame(self::READY_MADE_NON_CONSENT_EVENTS, LesilyStoredEvent::query()
            ->whereForCompany($this->company->getKey())
            ->where('event_class', '!=', ConsentRecorded::class)
            ->count());

        $this->assertSame(
            $this->seededRole('employee')->getKey(),
            CompanyUser::query()
                ->where('company_id', $this->company->getKey())
                ->where('user_id', $newOwner->getKey())
                ->sole()
                ->role_id,
        );
    }
}
