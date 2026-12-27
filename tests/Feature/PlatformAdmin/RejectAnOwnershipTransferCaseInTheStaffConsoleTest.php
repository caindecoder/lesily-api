<?php

namespace Tests\Feature\PlatformAdmin;

use Filament\Actions\Action;
use Illuminate\Support\Facades\URL;
use Filament\Forms\Components\Select;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Exceptions;
use App\Companies\Enums\RejectionReasonCode;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use App\Companies\IO\Filament\Pages\ReviewOwnershipTransferCase;
use App\Companies\Exceptions\OwnershipTransferContentionException;

class RejectAnOwnershipTransferCaseInTheStaffConsoleTest extends OwnershipTransferCasesTestCase
{
    protected const string REASON = 'The documents the family sent do not match the registry.';

    protected const string REASON_CODE = 'policy_violation';

    protected const string CASE_TURNED_DOWN = 'The case is turned down.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
    }

    // Sad
    #[Test]
    public function when_staff_turn_down_a_case_without_a_reason_then_the_field_shows_why_and_the_case_stays_open(): void
    {
        // Given Contoso's open case is on the page
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $testable = $this->reviewTheCase($ownershipTransferCase);

        // When staff turn it down without saying why
        $testable->callAction('reject', data: ['reasonCode' => self::REASON_CODE, 'reason' => '']);

        // Then the field shows why, and the case is unchanged
        $testable->assertHasActionErrors(['reason' => 'The reason field is required.']);
        $this->assertCaseUnchanged($ownershipTransferCase);
    }

    /**
     * @param  list<class-string>  $reportedExceptions
     */
    #[Test]
    #[DataProvider('provideRejectionRefusals')]
    public function when_the_use_case_refuses_the_rejection_then_its_reason_is_shown_and_the_case_is_unchanged(string $refusal, string $message, array $reportedExceptions): void
    {
        // Given Contoso's open case is on the page, and then the refusal's condition arises
        Exceptions::fake();
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $testable = $this->reviewTheCase($ownershipTransferCase);
        $ownershipTransferCase = $this->theRejectionIsRefusedBy($refusal, $ownershipTransferCase);

        // When staff turn the case down
        $testable->callAction('reject', data: ['reasonCode' => self::REASON_CODE, 'reason' => self::REASON]);

        // Then the use case's reason is shown, the case is unchanged, and only a lock fight is reported
        $this->assertCaseActionRefused($testable, $ownershipTransferCase, $message);
        $this->assertCaseUnchanged($ownershipTransferCase);
        $this->assertReportedExactly($reportedExceptions);
    }

    // Edge
    #[Test]
    public function when_staff_turn_down_a_case_with_spaces_around_the_reason_then_the_reason_is_stored_without_them(): void
    {
        // Given Contoso's verified case is on the page
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);
        $testable = $this->reviewTheCase($ownershipTransferCase);

        // When staff turn it down, typing spaces around the reason
        $testable->callAction('reject', data: ['reasonCode' => self::REASON_CODE, 'reason' => $this->withSpacesAround(self::REASON)]);

        // Then the success is shown, and the case closes with the reason as typed between the spaces
        $this->assertCaseActionSucceeded($testable, self::CASE_TURNED_DOWN);
        $this->assertTurnedDownFromThePage($ownershipTransferCase, $testable);
    }

    // Happy
    #[Test]
    public function when_staff_open_turn_down_then_the_reasons_are_offered_in_words(): void
    {
        // Given Contoso's open case is on the page
        $testable = $this->reviewTheCase($this->anOpenCaseFor($this->company));

        // When staff open the turn-down form
        $testable->mountAction('reject');

        // Then the four reasons are offered in their words
        $testable->assertFormFieldExists('reasonCode', fn (Select $select): bool => $select->getOptions() === [
            'identity_failed' => 'Identity could not be confirmed',
            'target_ineligible' => 'The new owner could not take the company',
            'policy_violation' => 'Against Lesily policy',
            'other' => 'Another reason',
        ]);
    }

    #[Test]
    public function when_staff_confirm_turning_down_a_verified_case_then_it_closes_with_the_reason_and_the_page_shows_it(): void
    {
        // Given Contoso's verified case is on the page
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);
        $testable = $this->reviewTheCase($ownershipTransferCase);

        // When staff confirm turning it down as against Lesily policy
        $testable->callAction('reject', data: ['reasonCode' => self::REASON_CODE, 'reason' => self::REASON]);

        // Then the success is shown, the case closes with the reason, and the page shows it turned down
        $this->assertCaseActionSucceeded($testable, self::CASE_TURNED_DOWN);
        $this->assertTurnedDownFromThePage($ownershipTransferCase, $testable);
    }

    #[Test]
    public function when_staff_turn_down_a_case_then_its_audit_row_records_where_the_request_came_from(): void
    {
        // Given Contoso's verified case on its page from a known device, its turn-down form open
        $this->fromADevice();
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);
        $snapshot = $this->mountedOnTheConsole($this->openTheCasePageAs($this->platformAdmin, $ownershipTransferCase->getKey()), ReviewOwnershipTransferCase::class, 'reject');

        // When staff submit the form with its reason
        $response = $this->submitTheMountedForm($snapshot, ['reasonCode' => self::REASON_CODE, 'reason' => self::REASON]);

        // Then the turn-down's audit row names the staff member, the device and this request
        $this->assertEveryRowCameFrom($response, $this->platformAdmin, AuditEntry::STAFF_ROLE_CODE);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: list<class-string>}>
     */
    public static function provideRejectionRefusals(): array
    {
        return [
            'closed meanwhile' => ['closed meanwhile', 'Only an open or verified ownership-transfer case can be rejected; this case is closed.', []],
            'a lock fight' => ['a lock fight', 'The transfer lost to a concurrent change. Please retry.', [OwnershipTransferContentionException::class]],
        ];
    }

    protected function theRejectionIsRefusedBy(string $refusal, OwnershipTransferCase $ownershipTransferCase): OwnershipTransferCase
    {
        if ($refusal === 'closed meanwhile') {
            $ownershipTransferCase->update(['status' => OwnershipTransferCaseStatus::Closed, 'closed_outcome' => OwnershipTransferCaseOutcome::Rejected]);
        } else {
            AuditEntry::created(fn () => throw $this->syntheticQueryException(self::contentionProvider()['a deadlock detected mid-transaction'][0]));
        }

        return $ownershipTransferCase->refresh();
    }

    protected function assertTurnedDownFromThePage(OwnershipTransferCase $ownershipTransferCase, Testable $testable): void
    {
        $ownershipTransferCase->refresh();
        $this->assertSame([OwnershipTransferCaseStatus::Closed, OwnershipTransferCaseOutcome::Rejected, RejectionReasonCode::PolicyViolation, self::REASON], [$ownershipTransferCase->status, $ownershipTransferCase->closed_outcome, $ownershipTransferCase->rejection_reason_code, $ownershipTransferCase->rejection_reason]);
        $testable->assertActionExists('reject', fn (Action $action): bool => $action->isConfirmationRequired());
        $testable->assertSeeText('Turned down');
        $testable->assertActionHidden('reject');
    }
}
