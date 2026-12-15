<?php

namespace Tests\Feature\Compliance\Dsar\StaffConsole;

use App\Models\User;
use Livewire\Livewire;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Dsar\Entities\DsarRequestRecord;
use App\Companies\IO\Filament\Pages\ViewCompanyDetail;
use App\Compliance\Dsar\IO\Filament\Pages\ReviewDsarRequest;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

class ReviewADsarRequestInTheStaffConsoleTest extends DsarStaffConsoleTestCase
{
    protected const string RECENTLY_FULFILLED_ON = '2026-12-10 09:00:00';

    protected const string FULFILLED_ON = '2026-12-01 09:00:00';

    // Sad
    #[Test]
    public function when_a_signed_in_person_who_is_not_staff_opens_a_dsar_request_then_nothing_is_found(): void
    {
        // Given a request on Contoso, and Contoso's owner, who is not on the staff list
        $dsarRequest = $this->aRequestOnContoso()->createOne();

        // When they open the request's page
        $response = $this->openTheDsarRequestAs($this->owner, $dsarRequest->getKey());

        // Then nothing is found, and no view is recorded
        $this->assertDsarRequestRefused($response);
    }

    #[Test]
    public function when_staff_open_an_unknown_dsar_request_then_nothing_is_found_and_no_view_is_recorded(): void
    {
        // Given no request with this id
        // When staff open its page
        $response = $this->openTheDsarRequestAs($this->platformAdmin, (string) Str::uuid7());

        // Then nothing is found, and no view is recorded
        $this->assertDsarRequestRefused($response);
    }

    #[Test]
    #[DataProvider('provideDsarRequestFields')]
    public function when_the_page_is_sent_back_what_it_shows_then_the_change_is_refused(string $field): void
    {
        // Given a request on Contoso open on its page, and what the page shows in the field
        $testable = $this->reviewTheDsarRequest($this->aRequestOnContoso()->createOne());
        $shownValue = $testable->get($field);
        $auditRows = AuditEntry::query()->count();

        // When a request sends that value back to the page
        try {
            $testable->set($field, $shownValue);
            $this->fail("The page let {$field} be rewritten.");
        } catch (CannotUpdateLockedPropertyException) {
            // Then the change is refused, the field keeps its value and nothing more is recorded
            $testable->assertSet($field, $shownValue);
            $this->assertDatabaseCount('audit_trail', $auditRows);
        }
    }

    // Edge
    /**
     * @param  'breached'|'fulfilled'|'rejected'|'withdrawn'  $state
     */
    #[Test]
    #[DataProvider('provideRequestStates')]
    public function when_the_request_is_in_a_given_state_then_the_page_shows_that_states_fields_and_moments(string $state): void
    {
        // Given a request on Contoso in that state
        $dsarRequest = $this->aRequestIn($state);

        // When staff open the request's page
        $testable = $this->reviewTheDsarRequest($dsarRequest);

        // Then the page shows that state's fields and moments, and a dash for each moment not reached
        $this->assertDsarRequestStateShown($testable, $state);
    }

    // Happy
    #[Test]
    public function when_staff_click_the_company_then_its_page_opens(): void
    {
        // Given a request on Contoso
        $dsarRequest = $this->aRequestOnContoso()->createOne();

        // When staff open the request's page
        $testable = $this->reviewTheDsarRequest($dsarRequest);

        // Then the company's name leads to its company page
        $testable->assertSeeHtml('href="'.ViewCompanyDetail::getUrl(['company' => $this->company->getKey()]).'"');
    }

    #[Test]
    public function when_staff_open_a_dsar_request_then_its_details_are_shown_and_the_view_is_recorded(): void
    {
        // Given Contoso's owner asked for the member's data, fulfilled and its download expired, each on its own day
        $dsarRequest = $this->aFulfilledRequestWhoseDownloadExpired();

        // When staff open the request's page
        $response = $this->openTheDsarRequestAs($this->platformAdmin, $dsarRequest->getKey());

        // Then every detail of the request is shown, and the view is recorded
        $this->assertDsarRequestShown($response, $dsarRequest);
        $this->assertDsarRequestReadAudited($this->platformAdmin, $dsarRequest, $response);
    }

    protected function openTheDsarRequestAs(User $user, string $dsarRequestId): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/dsar-requests/'.$dsarRequestId));
    }

    protected function assertDsarRequestRefused(TestResponse $response): void
    {
        $response->assertNotFound();
        $this->assertDatabaseMissing('audit_trail', ['action' => 'dsar_admin_viewed']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideDsarRequestFields(): array
    {
        return [
            'the details' => ['details'],
            'the company' => ['company'],
            'the people' => ['people'],
            'the moments' => ['moments'],
        ];
    }

    protected function reviewTheDsarRequest(DsarRequestRecord $dsarRequest): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::test(ReviewDsarRequest::class, ['dsarRequest' => $dsarRequest->getKey()]);
    }

    /**
     * @return array<string, array{'breached'|'fulfilled'|'rejected'|'withdrawn'}>
     */
    public static function provideRequestStates(): array
    {
        return [
            'breached, still in progress' => ['breached'],
            'fulfilled, the download open' => ['fulfilled'],
            'rejected' => ['rejected'],
            'withdrawn' => ['withdrawn'],
        ];
    }

    /**
     * @param  'breached'|'fulfilled'|'rejected'|'withdrawn'  $state
     */
    protected function aRequestIn(string $state): DsarRequestRecord
    {
        if ($state === 'breached') {
            $this->travelTo(self::BREACH_FLAGGED_ON);
            $dsarRequest = $this->aRequestOnContoso()->dueAt(self::OVERDUE_ON)->slaBreached()->createOne();
            $this->travelTo(self::TODAY);

            return $dsarRequest;
        }

        if ($state === 'fulfilled') {
            $this->travelTo(self::RECENTLY_FULFILLED_ON);
            $dsarRequest = $this->aRequestOnContoso()->dueAt(self::DUE_IN_SIX_DAYS_ON)->fulfilled()->createOne();
            $this->travelTo(self::TODAY);

            return $dsarRequest;
        }

        $dsarRequestRecordFactory = $this->aRequestOnContoso()->dueAt(self::DUE_IN_SIX_DAYS_ON);

        return (match ($state) {
            'rejected' => $dsarRequestRecordFactory->rejected(),
            'withdrawn' => $dsarRequestRecordFactory->cancelled(),
        })->createOne();
    }

    /**
     * @param  'breached'|'fulfilled'|'rejected'|'withdrawn'  $state
     */
    protected function assertDsarRequestStateShown(Testable $testable, string $state): void
    {
        $testable->assertSeeTextInOrder(match ($state) {
            'breached' => ['In progress', 'Deadline', '2026-12-11', 'Days left', '-3', 'Download open', 'No', 'Download expires', '—',
                'Requested', '2026-11-11', 'SLA breached', '2026-12-12', 'Fulfilled', '—', 'Rejected', '—', 'Withdrawn', '—', 'Download expired', '—'],
            'fulfilled' => ['Fulfilled', 'Deadline', '2026-12-20', 'Days left', '6', 'Download open', 'Yes', 'Download expires', '2026-12-17',
                'Requested', '2026-11-20', 'SLA breached', '—', 'Fulfilled', '2026-12-10', 'Rejected', '—'],
            'rejected' => ['Rejected', 'Reason it was rejected', 'The export could not be built. Please submit a new request.',
                'Fulfilled', '—', 'Rejected', '2026-12-14', 'Withdrawn', '—'],
            'withdrawn' => ['Withdrawn', 'Reason it was rejected', '—',
                'Fulfilled', '—', 'Rejected', '—', 'Withdrawn', '2026-12-14', 'Download expired', '—'],
        });
    }

    protected function aFulfilledRequestWhoseDownloadExpired(): DsarRequestRecord
    {
        $dsarRequestRecordFactory = $this->aRequestOnContoso()->dueAt(self::DUE_IN_SIX_DAYS_ON);
        $this->travelTo(self::FULFILLED_ON);
        $dsarRequestRecordFactory = $dsarRequestRecordFactory->fulfilled();
        $this->travelTo(self::DOWNLOAD_EXPIRED_ON);
        $dsarRequest = $dsarRequestRecordFactory->downloadExpired()->createOne();
        $this->travelTo(self::TODAY);

        return $dsarRequest;
    }

    protected function assertDsarRequestShown(TestResponse $response, DsarRequestRecord $dsarRequest): void
    {
        $response->assertOk();
        $response->assertSeeTextInOrder([
            $dsarRequest->getKey(), 'Access', 'Fulfilled', 'Deadline', '2026-12-20', 'Days left', '6', 'Reason it was rejected', '—',
            'Download open', 'No', 'Download expires', '2026-12-08',
            $this->company->name,
            $this->member->name, $this->owner->name,
            'Requested', '2026-11-20', 'SLA breached', '—', 'Fulfilled', '2026-12-01', 'Rejected', '—', 'Withdrawn', '—', 'Download expired', '2026-12-08',
        ]);
    }
}
