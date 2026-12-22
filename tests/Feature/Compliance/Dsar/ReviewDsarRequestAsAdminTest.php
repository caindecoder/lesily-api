<?php

namespace Tests\Feature\Compliance\Dsar;

use Throwable;
use BackedEnum;
use App\Models\User;
use RuntimeException;
use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Compliance\Dsar\Aggregates\DsarRequest;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Dsar\Entities\DsarRequestRecord;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Compliance\Dsar\UseCases\Commands\ReviewDsarRequestAsAdminCommand;
use App\Compliance\Dsar\UseCases\Interactors\ReviewDsarRequestAsAdminInteractor;

class ReviewDsarRequestAsAdminTest extends DsarTestCase
{
    protected User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->platformAdmin = $this->aPlatformAdmin();
    }

    // Sad
    #[Test]
    #[DataProvider('provideUnknownRequestIds')]
    public function when_the_request_id_is_unknown_then_it_is_refused_and_no_read_is_recorded(string $unknownId): void
    {
        // Given a request that is not the one asked for
        $this->aSubmittedRequest($this->company, $this->member);

        try {
            // When staff review an id no request has
            $this->reviewDsarRequest($unknownId);
            $this->fail('An unknown request was reviewed.');
        } catch (ModelNotFoundException $modelNotFoundException) {
            // Then the request is not found and no read is recorded
            $this->assertRefusedAsUnknownRequest($modelNotFoundException);
        }
    }

    #[Test]
    public function when_the_audit_write_fails_then_the_detail_read_is_refused_and_nothing_is_recorded(): void
    {
        // Given a submitted request and an audit write that fails after its row is inserted
        $dsarRequest = $this->aSubmittedRequest($this->company, $this->member);
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        try {
            // When staff review it
            $this->reviewDsarRequest($dsarRequest->getKey());
            $this->fail('The read was not refused.');
        } catch (RuntimeException $runtimeException) {
            // Then the read is refused and the inserted row is rolled back with it
            $this->assertDetailReadRefusedAndRolledBack($runtimeException);
        }
    }

    // Edge
    #[Test]
    public function when_requests_exist_in_two_companies_then_the_one_asked_for_is_returned_and_recorded_against_its_company(): void
    {
        // Given Contoso's member's request, and a request a member of another company made for themselves
        $this->aSubmittedRequest($this->company, $this->member);
        $otherCompany = Company::factory()->create();
        $otherDsarRequest = $this->aSubmittedRequest($otherCompany, $this->aCompanyMember($otherCompany));

        // When staff review the other company's request
        $reviewedDsarRequest = $this->reviewDsarRequestExpectingNoRefusal($otherDsarRequest->getKey());

        // Then that request is the one returned, and its read is recorded against its own company
        $this->assertTrue($reviewedDsarRequest->is($otherDsarRequest));
        $this->assertDsarRequestReadAudited($this->platformAdmin, $otherDsarRequest, $this->staffOrigin());
    }

    #[Test]
    #[DataProvider('provideDaysAroundTheDeadline')]
    public function when_the_deadline_is_near_then_days_remaining_counts_calendar_days(string $viewedAt, int $daysRemaining): void
    {
        // Given a request whose deadline is 31 Oct 09:00 UTC, reviewed at this row's moment
        $dsarRequest = $this->aSubmittedRequest($this->company, $this->member);
        $this->travelTo($viewedAt);

        // When staff review it
        $reviewedDsarRequest = $this->reviewDsarRequest($dsarRequest->getKey());

        // Then the days remaining count calendar days on UTC dates
        $this->assertSame($daysRemaining, $reviewedDsarRequest->daysRemaining());
    }

    #[Test]
    public function when_staff_review_a_breached_request_then_it_shows_negative_days_and_the_breach(): void
    {
        // Given a request the Owner made for a member on 1 Oct, flagged by the daily sweep at its 31 Oct deadline, still in progress
        $dsarRequest = $this->aSubmittedRequest($this->company, $this->member, $this->owner);
        $this->flagTheBreachAt($dsarRequest, '2026-10-31 09:00:00');
        $this->travelTo('2026-11-15 09:00:00');

        // When staff review it on 15 Nov
        $reviewedDsarRequest = $this->reviewDsarRequestExpectingNoRefusal($dsarRequest->getKey());

        // Then it shows who it is about and who asked, the breach, fifteen days past the deadline, and the read is recorded
        $this->assertReviewedRequestShows($reviewedDsarRequest, $dsarRequest, [
            'subject_user_id' => $this->member->getKey(),
            'requested_by' => $this->owner->getKey(),
            'status' => 'in_progress',
            'sla_breached_at' => '2026-10-31T09:00:00.000000Z',
        ]);
        $this->assertSame(-15, $reviewedDsarRequest->daysRemaining());
        $this->assertDsarRequestReadAudited($this->platformAdmin, $dsarRequest, $this->staffOrigin());
    }

    #[Test]
    public function when_staff_review_a_rejected_request_then_it_shows_the_rejection_reason(): void
    {
        // Given a request rejected after its export failed
        $dsarRequest = $this->aClosedRequest($this->company, $this->member, 'rejected');

        // When staff review it
        $reviewedDsarRequest = $this->reviewDsarRequestExpectingNoRefusal($dsarRequest->getKey());

        // Then it shows the rejection and its reason, and the read is recorded
        $this->assertReviewedRequestShows($reviewedDsarRequest, $dsarRequest, [
            'status' => 'rejected',
            'rejection_reason' => 'The export could not be built. Please submit a new request.',
        ]);
        $this->assertDsarRequestReadAudited($this->platformAdmin, $dsarRequest, $this->staffOrigin());
    }

    #[Test]
    public function when_staff_review_a_withdrawn_request_then_it_shows_the_cancellation(): void
    {
        // Given a request its requester withdrew before it was fulfilled
        $dsarRequest = $this->aClosedRequest($this->company, $this->member, 'withdrawn');

        // When staff review it
        $reviewedDsarRequest = $this->reviewDsarRequestExpectingNoRefusal($dsarRequest->getKey());

        // Then it shows the withdrawal, and the read is recorded
        $this->assertReviewedRequestShows($reviewedDsarRequest, $dsarRequest, [
            'status' => 'cancelled',
            'cancelled_at' => '2026-10-01T09:00:00.000000Z',
        ]);
        $this->assertDsarRequestReadAudited($this->platformAdmin, $dsarRequest, $this->staffOrigin());
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_detail_read_keeps_them_cut_to_size(): void
    {
        // Given a submitted request, and a staff request whose browser and request id are 300 characters each
        $dsarRequest = $this->aSubmittedRequest($this->company, $this->member);

        // When staff review it from that request
        $this->reviewDsarRequest($dsarRequest->getKey(), $this->oversizedStaffOrigin());

        // Then the read is recorded with both cut to the column's size
        $this->assertStaffRowKeptCutToSize(AuditAction::DsarAdminViewed);
    }

    // Happy
    #[Test]
    public function when_staff_review_a_fulfilled_request_then_its_download_expiry_shows_and_nothing_changes(): void
    {
        // Given a request made on 1 Oct, fulfilled on 8 Oct, its download expired on 15 Oct
        $dsarRequest = $this->aSubmittedRequest($this->company, $this->member);
        $this->travelTo('2026-10-08 09:00:00');
        $this->runTheExportFor($dsarRequest);
        $this->expireTheDownloadAt($dsarRequest, '2026-10-15 09:00:00');
        $dsarRequestBefore = DsarRequestRecord::query()->whereKey($dsarRequest->getKey())->firstOrFail()->toArray();

        // When staff review it on 15 Oct
        $reviewedDsarRequest = $this->reviewDsarRequest($dsarRequest->getKey());

        // Then it shows its fulfilment and expired download, the read is recorded, and the request is unchanged
        $this->assertReviewedRequestShows($reviewedDsarRequest, $dsarRequest, [
            'status' => 'fulfilled',
            'completed_at' => '2026-10-08T09:00:00.000000Z',
            'download_expires_at' => '2026-10-15T09:00:00.000000Z',
            'download_expired_at' => '2026-10-15T09:00:00.000000Z',
        ]);
        $this->assertDsarRequestReadAudited($this->platformAdmin, $dsarRequest, $this->staffOrigin());
        $this->assertRequestReadChangedNothing($dsarRequest, $dsarRequestBefore, 3);
    }

    /**
     * Staff review one request as the panel page does — the command validated
     * from its id, the staff person, and the origin the request recorded.
     */
    protected function reviewDsarRequest(string $dsarRequestId, ?RequestOrigin $requestOrigin = null): DsarRequestRecord
    {
        return app(ReviewDsarRequestAsAdminInteractor::class)
            ->execute(ReviewDsarRequestAsAdminCommand::validateAndCreate(['dsarRequest' => $dsarRequestId]), $this->platformAdmin, $requestOrigin ?? $this->staffOrigin());
    }

    protected function assertRefusedAsUnknownRequest(ModelNotFoundException $modelNotFoundException): void
    {
        $this->assertSame(DsarRequestRecord::class, $modelNotFoundException->getModel());
        $this->assertNoAdminReadRecorded();
    }

    /**
     * No staff read was recorded — the fixtures' own outcome rows (fulfilled,
     * rejected) are not reads.
     */
    protected function assertNoAdminReadRecorded(): void
    {
        $this->assertDatabaseMissing('audit_trail', ['action' => 'dsar_admin_viewed']);
    }

    protected function assertDetailReadRefusedAndRolledBack(RuntimeException $runtimeException): void
    {
        $this->assertSame('induced audit failure', $runtimeException->getMessage());
        $this->assertNoAdminReadRecorded();
    }

    /**
     * A served review — any refusal fails the test as an assertion.
     */
    protected function reviewDsarRequestExpectingNoRefusal(string $dsarRequestId): DsarRequestRecord
    {
        try {
            return $this->reviewDsarRequest($dsarRequestId);
        } catch (Throwable $throwable) {
            $this->fail('The request was refused: '.$throwable->getMessage());
        }
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function provideDaysAroundTheDeadline(): array
    {
        return [
            'the evening before' => ['2026-10-30 23:59:59', 1],
            'the deadline day begins' => ['2026-10-31 00:00:00', 0],
            'the deadline day ends' => ['2026-10-31 23:59:59', 0],
            'the day after' => ['2026-11-01 00:00:00', -1],
        ];
    }

    /**
     * $dsarRequest's missed deadline is flagged at $breachedAt, recorded by the aggregate itself.
     */
    protected function flagTheBreachAt(DsarRequestRecord $dsarRequest, string $breachedAt): void
    {
        $this->travelTo($breachedAt);
        DsarRequest::retrieve($dsarRequest->getKey())->flagSlaBreach(CarbonImmutable::now())->persist();
    }

    /**
     * The review returned $dsarRequest, holding each of $fields — enums by value, dates as ISO strings.
     *
     * @param  array<string, mixed>  $fields
     */
    protected function assertReviewedRequestShows(DsarRequestRecord $reviewedDsarRequest, DsarRequestRecord $dsarRequest, array $fields): void
    {
        $this->assertTrue($reviewedDsarRequest->is($dsarRequest));
        $this->assertSame($fields, collect($fields)
            ->map(fn (mixed $value, string $column): mixed => $this->shownValueOf($reviewedDsarRequest->getAttribute($column)))
            ->all());
    }

    protected function shownValueOf(mixed $value): mixed
    {
        return match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof CarbonImmutable => $value->toISOString(),
            default => $value,
        };
    }

    /**
     * $dsarRequest's download expires at $expiredAt, recorded by the aggregate itself.
     */
    protected function expireTheDownloadAt(DsarRequestRecord $dsarRequest, string $expiredAt): void
    {
        $this->travelTo($expiredAt);
        DsarRequest::retrieve($dsarRequest->getKey())->expireDownload(CarbonImmutable::now())->persist();
    }

    /**
     * The read changed nothing on $dsarRequest — its row as before, its stream still holding $events.
     *
     * @param  array<string, mixed>  $dsarRequestBefore
     */
    protected function assertRequestReadChangedNothing(DsarRequestRecord $dsarRequest, array $dsarRequestBefore, int $events): void
    {
        $this->assertSame($dsarRequestBefore, DsarRequestRecord::query()->whereKey($dsarRequest->getKey())->firstOrFail()->toArray());
        $this->assertSame($events, LesilyStoredEvent::query()->where('aggregate_uuid', $dsarRequest->getKey())->count());
    }
}
