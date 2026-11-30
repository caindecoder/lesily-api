<?php

namespace Tests\Feature\Compliance\Dsar;

use App\Models\User;
use RuntimeException;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Compliance\Dsar\Aggregates\DsarRequest;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Dsar\Entities\DsarRequestRecord;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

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
    public function when_no_token_is_presented_then_the_detail_request_is_rejected_as_unauthenticated(): void
    {
        // Given a submitted request
        $dsarRequest = $this->aSubmittedRequest($this->company, $this->member);

        // When a guest asks for it on the admin surface
        $response = $this->viewAsAdmin(null, $dsarRequest->getKey());

        // Then the guest is refused and no read is recorded
        $this->assertUnauthenticated($response);
        $this->assertNoAdminReadRecorded();
    }

    #[Test]
    #[DataProvider('provideTenantRolesDeniedTheAdminSurface')]
    public function when_a_tenant_member_requests_a_dsar_detail_then_the_admin_surface_is_not_acknowledged(string $roleCode): void
    {
        // Given a member of the company in this role, not a platform admin, and another member's request in that company
        $member = $this->memberWithRole($roleCode);
        $dsarRequest = $this->aSubmittedRequest($this->company, $this->aCompanyMember($this->company));

        // When they ask for it on the admin surface
        $response = $this->viewAsAdmin($member, $dsarRequest->getKey());

        // Then the admin surface is not acknowledged and no read is recorded
        $this->assertHiddenAsNotFound($response, $dsarRequest->getKey());
        $this->assertNoAdminReadRecorded();
    }

    #[Test]
    #[DataProvider('provideUnknownRequestIds')]
    public function when_the_request_id_is_unknown_then_nothing_is_found_and_no_read_is_recorded(string $unknownId): void
    {
        // Given a platform admin and a request that is not the one asked for
        $this->aSubmittedRequest($this->company, $this->member);

        // When the admin asks for an id no request has
        $response = $this->viewAsAdmin($this->platformAdmin, $unknownId);

        // Then nothing is found and no read is recorded
        $this->assertHiddenAsNotFound($response, $unknownId);
        $this->assertNoAdminReadRecorded();
    }

    #[Test]
    public function when_the_audit_write_fails_then_the_detail_returns_no_request_data(): void
    {
        // Given a submitted request and an audit write that fails after its row is inserted
        $dsarRequest = $this->aSubmittedRequest($this->company, $this->member);
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When the admin opens it
        $response = $this->viewAsAdmin($this->platformAdmin, $dsarRequest->getKey());

        // Then the read fails closed and the inserted row is rolled back with it
        $this->assertFailedClosed($response);
        $this->assertNoAdminReadRecorded();
    }

    // Edge
    #[Test]
    #[DataProvider('provideDaysAroundTheDeadline')]
    public function when_the_deadline_is_near_then_days_remaining_counts_calendar_days(string $viewedAt, int $daysRemaining): void
    {
        // Given a request whose deadline is 31 Oct 09:00 UTC, viewed at this row's moment
        $dsarRequest = $this->aSubmittedRequest($this->company, $this->member);
        $this->travelTo($viewedAt);

        // When the admin opens it
        $response = $this->viewAsAdmin($this->platformAdmin, $dsarRequest->getKey());

        // Then the days remaining count calendar days on UTC dates
        $response->assertOk();
        $response->assertJsonPath('data.days_remaining', $daysRemaining);
    }

    #[Test]
    public function when_a_breached_request_is_fulfilled_late_then_its_timeline_shows_the_breach_first(): void
    {
        // Given a request flagged at its 31 Oct deadline and fulfilled on 2 Nov
        $dsarRequest = $this->aSubmittedRequest($this->company, $this->member);
        $this->flagTheBreachAt($dsarRequest, '2026-10-31 09:00:00');
        $this->travelTo('2026-11-02 09:00:00');
        $this->runTheExportFor($dsarRequest);

        // When the admin opens it on 3 Nov, while its download window is open
        $this->travelTo('2026-11-03 09:00:00');
        $response = $this->viewAsAdmin($this->platformAdmin, $dsarRequest->getKey());

        // Then the breach precedes the fulfilment on its timeline and the download shows as available
        $this->assertShown($response, [
            'status' => 'fulfilled',
            'download_available' => true,
        ], [
            ['event' => 'requested', 'at' => '2026-10-01T09:00:00.000000Z'],
            ['event' => 'sla_breached', 'at' => '2026-10-31T09:00:00.000000Z'],
            ['event' => 'fulfilled', 'at' => '2026-11-02T09:00:00.000000Z'],
        ]);
    }

    #[Test]
    public function when_the_admin_opens_a_breached_request_then_it_shows_negative_days_and_the_breach(): void
    {
        // Given a request the Owner made for a member on 1 Oct, flagged by the daily sweep at its 31 Oct deadline, still in progress
        $dsarRequest = $this->aSubmittedRequest($this->company, $this->member, $this->owner);
        $this->flagTheBreachAt($dsarRequest, '2026-10-31 09:00:00');
        $this->travelTo('2026-11-15 09:00:00');

        // When the admin opens it on 15 Nov
        $response = $this->viewAsAdmin($this->platformAdmin, $dsarRequest->getKey());

        // Then it shows who it is about and who asked, fifteen days past the deadline, and the breach on its timeline
        $this->assertShown($response, [
            'subject.id' => $this->member->getKey(),
            'requested_by.id' => $this->owner->getKey(),
            'status' => 'in_progress',
            'days_remaining' => -15,
            'sla_breached_at' => '2026-10-31T09:00:00.000000Z',
        ], [
            ['event' => 'requested', 'at' => '2026-10-01T09:00:00.000000Z'],
            ['event' => 'sla_breached', 'at' => '2026-10-31T09:00:00.000000Z'],
        ]);
        $this->assertAdminReadAudited($dsarRequest, $response);
    }

    #[Test]
    public function when_the_admin_opens_a_rejected_request_then_it_shows_the_rejection_reason(): void
    {
        // Given a request rejected after its export failed
        $dsarRequest = $this->aClosedRequest($this->company, $this->member, 'rejected');

        // When the admin opens it
        $response = $this->viewAsAdmin($this->platformAdmin, $dsarRequest->getKey());

        // Then it shows the rejection and its reason
        $this->assertShown($response, [
            'status' => 'rejected',
            'rejection_reason' => 'The export could not be built. Please submit a new request.',
        ], [
            ['event' => 'requested', 'at' => '2026-10-01T09:00:00.000000Z'],
            ['event' => 'rejected', 'at' => '2026-10-01T09:00:00.000000Z'],
        ]);
        $this->assertAdminReadAudited($dsarRequest, $response);
    }

    #[Test]
    public function when_the_admin_opens_a_withdrawn_request_then_it_shows_the_cancellation(): void
    {
        // Given a request its requester withdrew before it was fulfilled
        $dsarRequest = $this->aClosedRequest($this->company, $this->member, 'withdrawn');

        // When the admin opens it
        $response = $this->viewAsAdmin($this->platformAdmin, $dsarRequest->getKey());

        // Then it shows the withdrawal
        $this->assertShown($response, [
            'status' => 'cancelled',
            'cancelled_at' => '2026-10-01T09:00:00.000000Z',
        ], [
            ['event' => 'requested', 'at' => '2026-10-01T09:00:00.000000Z'],
            ['event' => 'cancelled', 'at' => '2026-10-01T09:00:00.000000Z'],
        ]);
        $this->assertAdminReadAudited($dsarRequest, $response);
    }

    // Happy
    #[Test]
    public function when_the_admin_opens_a_fulfilled_request_then_its_timeline_shows_the_download_expiry(): void
    {
        // Given a request made on 1 Oct, fulfilled on 8 Oct, its download expired on 15 Oct
        $dsarRequest = $this->aSubmittedRequest($this->company, $this->member);
        $this->travelTo('2026-10-08 09:00:00');
        $this->runTheExportFor($dsarRequest);
        $this->expireTheDownloadAt($dsarRequest, '2026-10-15 09:00:00');

        // When the admin opens it on 15 Oct
        $response = $this->viewAsAdmin($this->platformAdmin, $dsarRequest->getKey());

        // Then the whole admin view is shown, the read is recorded and the request is unchanged
        $response->assertOk();
        $response->assertExactJson(['data' => [
            'id' => $dsarRequest->getKey(),
            'status' => 'fulfilled',
            'request_type' => 'access',
            'subject' => ['id' => $this->member->getKey(), 'name' => $this->member->name],
            'requested_by' => ['id' => $this->member->getKey(), 'name' => $this->member->name],
            'requested_at' => '2026-10-01T09:00:00.000000Z',
            'sla_deadline' => '2026-10-31T09:00:00.000000Z',
            'completed_at' => '2026-10-08T09:00:00.000000Z',
            'download_available' => false,
            'download_expires_at' => '2026-10-15T09:00:00.000000Z',
            'cancelled_at' => null,
            'rejection_reason' => null,
            'company' => ['id' => $this->company->getKey(), 'name' => $this->company->name],
            'days_remaining' => 16,
            'sla_breached_at' => null,
            'download_expired_at' => '2026-10-15T09:00:00.000000Z',
            'timeline' => [
                ['event' => 'requested', 'at' => '2026-10-01T09:00:00.000000Z'],
                ['event' => 'fulfilled', 'at' => '2026-10-08T09:00:00.000000Z'],
                ['event' => 'download_expired', 'at' => '2026-10-15T09:00:00.000000Z'],
            ],
        ]]);
        $this->assertAdminReadAudited($dsarRequest, $response);
        $this->assertStreamUnchanged($dsarRequest, 3);
    }

    /**
     * Ask for one DSAR request on the platform-admin surface as $actor, or as
     * a guest when null — no company header, the admin family is cross-tenant.
     */
    protected function viewAsAdmin(?User $actor, string $requestId): TestResponse
    {
        if ($actor !== null) {
            Sanctum::actingAs($actor);
        }

        return $this->getJson("/api/v1/admin/dsar-requests/{$requestId}");
    }

    /**
     * No platform-admin read was recorded — the fixtures' own outcome rows
     * (fulfilled, rejected) are not reads.
     */
    protected function assertNoAdminReadRecorded(): void
    {
        $this->assertDatabaseMissing('audit_trail', ['action' => 'dsar_admin_viewed']);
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
     * The admin view shows each of $fields, and exactly $timeline as its timeline.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{event: string, at: string}>  $timeline
     */
    protected function assertShown(TestResponse $response, array $fields, array $timeline): void
    {
        $response->assertOk();
        $this->assertNotEmpty($fields);

        foreach ($fields as $key => $value) {
            $response->assertJsonPath("data.{$key}", $value);
        }

        $this->assertSame($timeline, $response->json('data.timeline'));
    }

    /**
     * Exactly one platform-admin read of $dsarRequest is recorded — against the
     * request and its company, by the admin, with the request's context.
     */
    protected function assertAdminReadAudited(DsarRequestRecord $dsarRequest, TestResponse $response): void
    {
        $this->assertSame(1, AuditEntry::query()->where('action', 'dsar_admin_viewed')->count());
        $this->assertDatabaseHas('audit_trail', [
            'company_id' => $dsarRequest->company_id,
            'stored_event_id' => null,
            'event_class' => 'DsarRequestViewedByAdmin',
            'subject_type' => 'dsar_request',
            'subject_id' => $dsarRequest->getKey(),
            'subject_label' => null,
            'action' => 'dsar_admin_viewed',
            'description' => 'DSAR request viewed by a platform admin.',
            'actor_user_id' => $this->platformAdmin->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $this->platformAdmin->name,
            'ip_address' => '127.0.0.1',
            'metadata' => null,
        ]);

        $correlationId = $response->headers->get('Correlation-Id');
        $this->assertIsString($correlationId);
        $auditEntry = AuditEntry::query()->where('action', 'dsar_admin_viewed')->sole();
        $this->assertSame($correlationId, $auditEntry->request_id);
        $this->assertSame('Symfony', $auditEntry->user_agent);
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
     * Viewing recorded nothing on $dsarRequest's stream — it still holds $events.
     */
    protected function assertStreamUnchanged(DsarRequestRecord $dsarRequest, int $events): void
    {
        $this->assertSame($events, LesilyStoredEvent::query()->where('aggregate_uuid', $dsarRequest->getKey())->count());
    }
}
