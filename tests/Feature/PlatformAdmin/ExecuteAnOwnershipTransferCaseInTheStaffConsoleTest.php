<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Filament\Actions\Action;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use App\Companies\IO\Filament\Pages\ReviewOwnershipTransferCase;
use App\Companies\Exceptions\OwnershipTransferContentionException;

class ExecuteAnOwnershipTransferCaseInTheStaffConsoleTest extends OwnershipTransferCasesTestCase
{
    protected const string TRANSFER_CARRIED_OUT = 'The transfer is carried out.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
    }

    // Sad
    /**
     * @param  list<class-string>  $reportedExceptions
     */
    #[Test]
    #[DataProvider('provideExecutionRefusals')]
    public function when_the_use_case_refuses_the_transfer_then_its_reason_is_shown_and_ownership_stays(string $refusal, string $message, array $reportedExceptions): void
    {
        // Given Contoso's verified case is on the page, and then the refusal's condition arises
        Exceptions::fake();
        $ownershipTransferCase = $this->aCaseVerifiedByStaffFor($this->member);
        $testable = $this->reviewTheCase($ownershipTransferCase);
        $ownershipTransferCase = $this->theTransferIsRefusedBy($refusal, $ownershipTransferCase);
        $ownerId = $this->company->refresh()->owner_id;

        // When staff confirm carrying out the transfer
        $testable->callAction('execute');

        // Then the use case's reason is shown, ownership stays, and only a lock fight is reported
        $this->assertCaseActionRefused($testable, $ownershipTransferCase, $message);
        $this->assertOwnershipStayed($ownershipTransferCase, $ownerId);
        $this->assertReportedExactly($reportedExceptions);
    }

    // Happy
    #[Test]
    public function when_staff_confirm_carrying_out_a_verified_case_then_ownership_moves_and_the_page_shows_it(): void
    {
        // Given Contoso's case, verified by staff, naming Contoso's member as the new owner, is on the page
        $ownershipTransferCase = $this->aCaseVerifiedByStaffFor($this->member);
        $testable = $this->reviewTheCase($ownershipTransferCase);

        // When staff confirm carrying out the transfer
        $testable->callAction('execute');

        // Then the success is shown, the member owns Contoso, and the page shows the case carried out
        $this->assertCaseActionSucceeded($testable, self::TRANSFER_CARRIED_OUT);
        $this->assertCarriedOutFromThePage($ownershipTransferCase, $testable);
    }

    #[Test]
    public function when_staff_carry_out_a_case_then_every_audit_row_records_where_the_request_came_from(): void
    {
        // Given Contoso's case, verified by staff, naming Contoso's member, on its page from a known device,
        // carrying it out waiting for confirmation
        $this->fromADevice();
        $ownershipTransferCase = $this->aCaseVerifiedByStaffFor($this->member);
        $snapshot = $this->mountedOnTheConsole($this->openTheCasePageAs($this->platformAdmin, $ownershipTransferCase->getKey()), ReviewOwnershipTransferCase::class, 'execute');

        // When staff confirm carrying it out
        $response = $this->submitToTheConsole($snapshot, [], 'callMountedAction');

        // Then every audit row of the request - the case's and both role changes - names the staff member, the device and
        // this request
        $this->assertEveryRowCameFrom($response, $this->platformAdmin, AuditEntry::STAFF_ROLE_CODE);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: list<class-string>}>
     */
    public static function provideExecutionRefusals(): array
    {
        return [
            'closed meanwhile' => ['closed meanwhile', 'Only a verified ownership-transfer case can be executed; this case is closed.', []],
            'the new owner left' => ['the new owner left', 'The transfer target must be an active member of this company.', []],
            'ownership moved meanwhile' => ['ownership moved meanwhile', 'Company ownership changed while this request was in flight.', []],
            'the new owner is the owner' => ['the new owner is the owner', 'Ownership cannot be transferred to the current Owner.', []],
            'a lock fight' => ['a lock fight', 'The transfer lost to a concurrent change. Please retry.', [OwnershipTransferContentionException::class]],
        ];
    }

    protected function aCaseVerifiedByStaffFor(User $newOwner): OwnershipTransferCase
    {
        return OwnershipTransferCase::factory()
            ->forCompany($this->company)
            ->proposedOwner($newOwner)
            ->verified()
            ->verifiedBy($this->platformAdmin, now())
            ->create();
    }

    protected function theTransferIsRefusedBy(string $refusal, OwnershipTransferCase $ownershipTransferCase): OwnershipTransferCase
    {
        match ($refusal) {
            'closed meanwhile' => $ownershipTransferCase->update(['status' => OwnershipTransferCaseStatus::Closed, 'closed_outcome' => OwnershipTransferCaseOutcome::Rejected]),
            'the new owner left' => $this->softDeleteMembership($this->company, $this->member),
            'ownership moved meanwhile' => $this->company->update(['owner_id' => $this->admin->getKey()]),
            'the new owner is the owner' => $ownershipTransferCase->update(['new_owner_user_id' => $this->owner->getKey()]),
            default => AuditEntry::created(fn () => throw $this->syntheticQueryException(self::contentionProvider()['a deadlock detected mid-transaction'][0])),
        };

        return $ownershipTransferCase->refresh();
    }

    protected function assertOwnershipStayed(OwnershipTransferCase $ownershipTransferCase, string $ownerId): void
    {
        $this->assertSame($ownerId, $this->company->refresh()->owner_id);
        $this->assertCaseUnchanged($ownershipTransferCase);
    }

    protected function assertCarriedOutFromThePage(OwnershipTransferCase $ownershipTransferCase, Testable $testable): void
    {
        $ownershipTransferCase->refresh();
        $this->assertSame([$this->member->getKey(), OwnershipTransferCaseStatus::Closed, OwnershipTransferCaseOutcome::Executed, $this->platformAdmin->getKey()], [$this->company->refresh()->owner_id, $ownershipTransferCase->status, $ownershipTransferCase->closed_outcome, $ownershipTransferCase->executed_by]);
        $testable->assertActionExists('execute', fn (Action $action): bool => $action->isConfirmationRequired());
        $testable->assertSeeTextInOrder(['Status', 'Closed', 'Outcome', 'Carried out']);
        $testable->assertActionHidden('execute');
    }
}
