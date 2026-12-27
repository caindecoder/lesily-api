<?php

namespace Tests\Feature\PlatformAdmin;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\URL;
use Filament\Forms\Components\Select;
use PHPUnit\Framework\Attributes\Test;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Companies\Entities\OwnershipTransferCase;
use App\Companies\Enums\VerificationArtefactType;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Companies\IO\Filament\Pages\ReviewOwnershipTransferCase;
use App\Companies\Exceptions\OwnershipTransferContentionException;

class VerifyAnOwnershipTransferCaseInTheStaffConsoleTest extends OwnershipTransferCasesTestCase
{
    protected const string ID_DOCUMENT_REFERENCE = 'DC-2026-114208';

    protected const string CALL_REFERENCE = 'call-2026-11-05-daughter';

    protected const string CASE_VERIFIED = 'The case is verified.';

    protected const string NOTES = 'Video call with the late owner\'s daughter; the death certificate checked against the registry.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
    }

    // Sad
    #[Test]
    public function when_staff_verify_without_any_proof_then_the_field_shows_why_and_nothing_is_recorded(): void
    {
        // Given Contoso's open case naming the member is on the page
        $ownershipTransferCase = $this->anOpenCaseFor($this->company, $this->member);
        $testable = $this->reviewTheCase($ownershipTransferCase);

        // When staff verify it with no proof items
        $testable->callAction('verify', data: ['notes' => self::NOTES, 'artefacts' => []]);

        // Then the field shows why, and the case is unchanged
        $testable->assertHasActionErrors(['artefacts' => 'The artefacts field is required.']);
        $this->assertCaseUnchanged($ownershipTransferCase);
    }

    #[Test]
    public function when_staff_leave_a_proof_items_date_empty_then_the_item_shows_why_and_nothing_is_recorded(): void
    {
        // Given Contoso's open case naming the member is on the page
        $ownershipTransferCase = $this->anOpenCaseFor($this->company, $this->member);
        $testable = $this->reviewTheCase($ownershipTransferCase);

        // When staff verify it with a proof item that has no date, keyed as the form keys it
        $testable->callAction('verify', data: ['notes' => self::NOTES, 'artefacts' => [
            'c9a15e0b-only-item' => ['type' => 'video_call', 'reference' => self::CALL_REFERENCE, 'capturedAt' => null],
        ]]);

        // Then the item's own date field shows why, and the case is unchanged
        $testable->assertHasActionErrors(['artefacts.c9a15e0b-only-item.capturedAt' => 'The artefacts.0.capturedAt field is required.']);
        $this->assertCaseUnchanged($ownershipTransferCase);
    }

    /**
     * @param  list<class-string>  $reportedExceptions
     */
    #[Test]
    #[DataProvider('provideVerificationRefusals')]
    public function when_the_use_case_refuses_the_verification_then_its_reason_is_shown_and_the_case_is_unchanged(string $refusal, string $message, array $reportedExceptions): void
    {
        // Given the clock on 20 November 2026, Contoso's open case naming the member on the page, and then the refusal's condition arises
        Exceptions::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00:00'));
        $ownershipTransferCase = $this->anOpenCaseFor($this->company, $this->member);
        $testable = $this->reviewTheCase($ownershipTransferCase);
        $ownershipTransferCase = $this->theVerificationIsRefusedBy($refusal, $ownershipTransferCase);

        // When staff verify it
        $testable->callAction('verify', data: ['newOwnerUserId' => $this->member->getKey(), 'notes' => self::NOTES, 'artefacts' => [
            ['type' => 'video_call', 'reference' => self::CALL_REFERENCE, 'capturedAt' => '2026-11-05 16:45:00'],
        ]]);

        // Then the use case's reason is shown, the case is unchanged, and only a lock fight is reported
        $this->assertCaseActionRefused($testable, $ownershipTransferCase, $message);
        $this->assertCaseUnchanged($ownershipTransferCase);
        $this->assertReportedExactly($reportedExceptions);
    }

    // Edge
    #[Test]
    public function when_staff_open_verify_then_the_incoming_owner_choices_are_the_companys_members_with_the_recorded_one_chosen(): void
    {
        // Given Contoso's people named in order, a member who has left, and an open case naming the admin
        $this->owner->update(['name' => 'Ann Owner']);
        $this->member->update(['name' => 'Ben Member']);
        $this->admin->update(['name' => 'Cleo Admin']);
        $this->softDeleteMembership($this->company, $this->aCompanyMember($this->company));
        $testable = $this->reviewTheCase($this->anOpenCaseFor($this->company, $this->admin));

        // When staff open the verify form
        $testable->mountAction('verify');

        // Then the choices are Contoso's current people by name, and the admin is chosen
        $testable->assertFormFieldExists('newOwnerUserId', fn (Select $select): bool => $select->getOptions() === [
            $this->owner->getKey() => 'Ann Owner',
            $this->member->getKey() => 'Ben Member',
            $this->admin->getKey() => 'Cleo Admin',
        ]);
        $testable->assertActionDataSet(['newOwnerUserId' => $this->admin->getKey()]);
    }

    #[Test]
    public function when_staff_verify_with_spaces_around_each_proof_reference_then_the_references_are_stored_without_them(): void
    {
        // Given the clock on 20 November 2026, and Contoso's open case naming the member on the page
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00:00'));
        $ownershipTransferCase = $this->anOpenCaseFor($this->company, $this->member);
        $testable = $this->reviewTheCase($ownershipTransferCase);

        // When staff verify it with two proof items, typing spaces around each reference
        $testable->callAction('verify', data: ['newOwnerUserId' => $this->member->getKey(), 'notes' => self::NOTES, 'artefacts' => $this->proofItemsReferencing(
            $this->withSpacesAround(self::ID_DOCUMENT_REFERENCE),
            $this->withSpacesAround(self::CALL_REFERENCE),
        )]);

        // Then the success is shown, and the case is verified with each reference as typed between the spaces
        $this->assertCaseActionSucceeded($testable, self::CASE_VERIFIED);
        $this->assertVerifiedFromThePage($ownershipTransferCase, $testable);
    }

    // Happy
    #[Test]
    public function when_staff_open_verify_then_every_kind_of_proof_is_offered_in_words(): void
    {
        // Given Contoso's open case is on the page
        $testable = $this->reviewTheCase($this->anOpenCaseFor($this->company));

        // When staff open the verify form
        $testable->mountAction('verify');

        // Then every kind of proof is offered, each in its words
        $this->assertProofKindsOffered($testable);
    }

    #[Test]
    public function when_staff_verify_a_case_then_it_is_verified_and_the_page_shows_it(): void
    {
        // Given the clock on 20 November 2026, and Contoso's open case naming the member on the page
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00:00'));
        $ownershipTransferCase = $this->anOpenCaseFor($this->company, $this->member);
        $testable = $this->reviewTheCase($ownershipTransferCase);

        // When staff verify it with two proof items, keyed as the form keys them
        $testable->callAction('verify', data: ['newOwnerUserId' => $this->member->getKey(), 'notes' => self::NOTES, 'artefacts' => $this->proofItemsReferencing(self::ID_DOCUMENT_REFERENCE, self::CALL_REFERENCE)]);

        // Then the success is shown, the case is verified with its proof, and the page offers carrying it out
        $this->assertCaseActionSucceeded($testable, self::CASE_VERIFIED);
        $this->assertVerifiedFromThePage($ownershipTransferCase, $testable);
    }

    #[Test]
    public function when_staff_verify_then_its_audit_row_records_where_the_request_came_from(): void
    {
        // Given Contoso's open case naming the member, on its page from a known device, its verify form open
        $this->fromADevice();
        $ownershipTransferCase = $this->anOpenCaseFor($this->company, $this->member);
        $snapshot = $this->mountedOnTheConsole($this->openTheCasePageAs($this->platformAdmin, $ownershipTransferCase->getKey()), ReviewOwnershipTransferCase::class, 'verify');

        // When staff submit the form with two proof items, keyed as the form keys them
        $response = $this->submitTheMountedForm($snapshot, ['newOwnerUserId' => $this->member->getKey(), 'notes' => self::NOTES, 'artefacts' => [
            'a4f0c1de-first-item' => ['type' => 'death_certificate', 'reference' => self::ID_DOCUMENT_REFERENCE, 'capturedAt' => '2026-11-04 10:30:00'],
            'b7e2d3fa-second-item' => ['type' => 'video_call', 'reference' => self::CALL_REFERENCE, 'capturedAt' => '2026-11-05 16:45:00'],
        ]]);

        // Then the verification's audit row names the staff member, the device and this request
        $this->assertEveryRowCameFrom($response, $this->platformAdmin, AuditEntry::STAFF_ROLE_CODE);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: list<class-string>}>
     */
    public static function provideVerificationRefusals(): array
    {
        return [
            'verified meanwhile' => ['verified meanwhile', 'Only an open ownership-transfer case can be verified; this case is verified.', []],
            'the member left' => ['the member left', 'The transfer target must be an active member of this company.', []],
            'a lock fight' => ['a lock fight', 'The transfer lost to a concurrent change. Please retry.', [OwnershipTransferContentionException::class]],
        ];
    }

    protected function theVerificationIsRefusedBy(string $refusal, OwnershipTransferCase $ownershipTransferCase): OwnershipTransferCase
    {
        match ($refusal) {
            'verified meanwhile' => $ownershipTransferCase->update(['status' => OwnershipTransferCaseStatus::Verified]),
            'the member left' => $this->softDeleteMembership($this->company, $this->member),
            default => AuditEntry::created(fn () => throw $this->syntheticQueryException(self::contentionProvider()['a deadlock detected mid-transaction'][0])),
        };

        return $ownershipTransferCase->refresh();
    }

    protected function proofItemsReferencing(string $idDocumentReference, string $callReference): array
    {
        return [
            'a4f0c1de-first-item' => ['type' => 'death_certificate', 'reference' => $idDocumentReference, 'capturedAt' => '2026-11-04 10:30:00'],
            'b7e2d3fa-second-item' => ['type' => 'video_call', 'reference' => $callReference, 'capturedAt' => '2026-11-05 16:45:00'],
        ];
    }

    protected function assertVerifiedFromThePage(OwnershipTransferCase $ownershipTransferCase, Testable $testable): void
    {
        $ownershipTransferCase->refresh();
        $this->assertSame([OwnershipTransferCaseStatus::Verified, $this->platformAdmin->getKey(), $this->member->getKey(), self::NOTES], [$ownershipTransferCase->status, $ownershipTransferCase->verified_by, $ownershipTransferCase->new_owner_user_id, $ownershipTransferCase->verification_notes]);
        $this->assertSame([
            ['type' => 'death_certificate', 'reference' => self::ID_DOCUMENT_REFERENCE, 'capturedAt' => '2026-11-04T10:30:00Z'],
            ['type' => 'video_call', 'reference' => self::CALL_REFERENCE, 'capturedAt' => '2026-11-05T16:45:00Z'],
        ], $ownershipTransferCase->verification_artefacts);
        $testable->assertSeeText($this->platformAdmin->name);
        $testable->assertActionVisible('execute');
    }

    protected function assertProofKindsOffered(Testable $testable): void
    {
        $offeredKinds = [];
        $testable->assertFormFieldExists('artefacts', function (Repeater $repeater) use (&$offeredKinds): bool {
            $kindField = collect($repeater->getChildComponents())->first(fn (object $component): bool => $component instanceof Select && $component->getName() === 'type');
            $offeredKinds = $kindField instanceof Select ? $kindField->getOptions() : [];

            return true;
        });

        $this->assertSame([
            'email_confirmation' => 'Email confirmation',
            'id_document' => 'ID document',
            'video_call' => 'Video call',
            'death_certificate' => 'Death certificate',
            'poa' => 'Power of attorney',
            'court_order' => 'Court order',
            'other' => 'Other',
        ], $offeredKinds);
        $this->assertSame(array_column(VerificationArtefactType::cases(), 'value'), array_keys($offeredKinds));
    }
}
