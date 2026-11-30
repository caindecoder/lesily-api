<?php

namespace Tests\Feature\Foundation\AccessLog;

use RuntimeException;
use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use Tests\Concerns\AssertsAuditTrail;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\AssertionFailedError;
use App\Foundation\AuditTrail\Enums\AuditAction;
use Tests\Feature\Foundation\FoundationTestCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AccessLog\Entities\AccessLogEntry;

class PruneExpiredAccessLogRowsTest extends FoundationTestCase
{
    use AssertsAuditTrail, FreeTierCompany;

    protected Company $shortCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00'));
        $this->makeFreeTierCompany();
        $this->shortCompany = Company::factory()->keepingAccessLogFor(1)->create();
    }

    // Sad
    #[Test]
    public function when_the_date_is_not_a_date_then_the_run_fails_and_nothing_is_deleted(): void
    {
        // Given a row with no company, two years old
        $accessLogEntry = $this->anAccessRow(null, '2024-11-17 10:00:00');

        // When the purge runs with a date that is not a date
        $this->runPrune('not-a-date')->expectsOutput('The --date option must be a date, such as 2026-11-17.')->assertFailed();

        // Then the row is still there
        $this->assertRemaining([$accessLogEntry]);
    }

    #[Test]
    public function when_the_date_is_in_the_future_then_the_run_fails_and_nothing_is_deleted(): void
    {
        // Given a row with no company, two years old
        $accessLogEntry = $this->anAccessRow(null, '2024-11-17 10:00:00');

        // When the purge runs with a date later than now
        $this->runPrune('2026-11-18')->expectsOutput('The --date option cannot be later than now.')->assertFailed();

        // Then the row is still there
        $this->assertRemaining([$accessLogEntry]);
    }

    #[Test]
    public function when_the_audit_row_cannot_be_written_then_no_row_is_deleted(): void
    {
        // Given an expired company row, and an audit trail that cannot be written
        $accessLogEntry = $this->anAccessRow($this->company, '2018-01-01 00:00:00');
        $this->failTheAuditTrail();

        try {
            // When the purge runs
            $this->runPrune()->run();
            $this->fail('The purge should surface the audit failure.');
        } catch (AssertionFailedError $assertionFailedError) {
            throw $assertionFailedError;
        } catch (RuntimeException) {
            // Then the row is still there
            $this->assertRemaining([$accessLogEntry]);
        }
    }

    #[Test]
    public function when_the_second_company_s_audit_row_cannot_be_written_then_no_company_s_rows_are_deleted(): void
    {
        // Given expired rows in two companies, and an audit trail that fails after its first row
        $rows = [
            $this->anAccessRow($this->company, '2018-01-01 00:00:00'),
            $this->anAccessRow($this->shortCompany, '2024-01-01 00:00:00'),
        ];
        $this->failTheAuditTrailAfter(1);

        try {
            // When the purge runs
            $this->runPrune()->run();
            $this->fail('The purge should surface the audit failure.');
        } catch (AssertionFailedError $assertionFailedError) {
            throw $assertionFailedError;
        } catch (RuntimeException) {
            // Then both companies' rows are still there and neither is audited
            $this->assertRemaining($rows);
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
        }
    }

    // Edge
    #[Test]
    public function when_no_row_is_past_its_retention_then_nothing_is_deleted_or_audited(): void
    {
        // Given a row of Contoso (seven years) at its cutoff and a row with no company at its one-year cutoff
        $rows = [
            $this->anAccessRow($this->company, '2019-11-17 00:00:00'),
            $this->anAccessRow(null, '2025-11-17 00:00:00'),
        ];

        // When the purge runs
        $this->runPrune()->expectsOutput('0 expired access-log row(s) deleted.')->assertSuccessful();

        // Then both rows are still there and nothing is audited beyond the ready-made company's rows
        $this->assertRemaining($rows);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_a_company_row_was_last_seen_at_its_cutoff_then_only_the_row_just_before_is_deleted(): void
    {
        // Given Contoso, keeping seven years, with a row at its cutoff and one a second before it
        $accessLogEntry = $this->anAccessRow($this->company, '2019-11-17 00:00:00');
        $this->anAccessRow($this->company, '2019-11-16 23:59:59');

        // When the purge runs
        $this->runPrune()->assertSuccessful();

        // Then only the row at the cutoff is left
        $this->assertRemaining([$accessLogEntry]);
    }

    #[Test]
    public function when_a_row_with_no_company_reaches_one_year_then_only_the_row_just_before_the_cutoff_is_deleted(): void
    {
        // Given two rows with no company: one at the one-year cutoff, one a second before it
        $accessLogEntry = $this->anAccessRow(null, '2025-11-17 00:00:00');
        $this->anAccessRow(null, '2025-11-16 23:59:59');

        // When the purge runs
        $this->runPrune()->assertSuccessful();

        // Then only the row at the cutoff is left
        $this->assertRemaining([$accessLogEntry]);
    }

    #[Test]
    public function when_two_companies_hold_different_retentions_then_each_is_cut_at_its_own_years(): void
    {
        // Given a two-year-old row in a company keeping one year, and one in a company on the default seven
        $this->anAccessRow($this->shortCompany, '2024-11-17 10:00:00');
        $accessLogEntry = $this->anAccessRow($this->company, '2024-11-17 10:00:00');

        // When the purge runs
        $this->runPrune()->assertSuccessful();

        // Then only the seven-year company's row is left
        $this->assertRemaining([$accessLogEntry]);
    }

    #[Test]
    public function when_a_folded_row_was_first_seen_before_the_cutoff_and_last_seen_after_it_then_it_is_kept(): void
    {
        // Given a refusal first seen before the seven-year cutoff and repeated after it
        $accessLogEntry = AccessLogEntry::factory()
            ->forCompany($this->company)
            ->seenAt(CarbonImmutable::parse('2020-01-01 00:00:00'))
            ->foldedSince(CarbonImmutable::parse('2019-11-10 00:00:00'), 4)
            ->create();

        // When the purge runs
        $this->runPrune()->assertSuccessful();

        // Then the row is kept: its last sighting is inside the retention
        $this->assertRemaining([$accessLogEntry]);
    }

    #[Test]
    public function when_more_than_a_night_s_cap_has_expired_then_the_oldest_thousand_are_deleted(): void
    {
        // Given 1,001 expired rows: the newest, with no company, inserted first; then a company's thousand older ones
        $accessLogEntry = $this->anAccessRow(null, '2025-11-16 00:00:00');
        AccessLogEntry::factory()->count(1000)->forCompany($this->company)->seenAt(CarbonImmutable::parse('2018-01-01 00:00:00'))->create();

        // When the purge runs
        $this->runPrune()->expectsOutput('1000 expired access-log row(s) deleted.')->assertSuccessful();

        // Then the thousand oldest are gone and the newest expired row waits for the next night
        $this->assertRemaining([$accessLogEntry]);
    }

    #[Test]
    public function when_the_run_falls_on_29_february_then_the_cutoff_is_28_february(): void
    {
        // Given a run on 29 February, and rows with no company on 28 February a year back and a second before
        $this->travelTo(CarbonImmutable::parse('2028-02-29 10:00:00'));
        $accessLogEntry = $this->anAccessRow(null, '2027-02-28 00:00:00');
        $this->anAccessRow(null, '2027-02-27 23:59:59');

        // When the purge runs
        $this->runPrune()->assertSuccessful();

        // Then the row on the 28th is kept
        $this->assertRemaining([$accessLogEntry]);
    }

    #[Test]
    public function when_a_missed_night_is_replayed_then_the_cutoff_counts_back_from_the_given_date(): void
    {
        // Given rows with no company just inside and just outside a year before 10 November
        $accessLogEntry = $this->anAccessRow(null, '2025-11-10 00:00:00');
        $this->anAccessRow(null, '2025-11-09 23:59:59');

        // When the night of 10 November is replayed
        $this->runPrune('2026-11-10')->assertSuccessful();

        // Then the row inside that year is kept, though it is more than a year before today
        $this->assertRemaining([$accessLogEntry]);
    }

    #[Test]
    public function when_a_replayed_date_carries_an_offset_then_its_utc_day_sets_the_cutoff(): void
    {
        // Given rows with no company at the cutoff of 16 November UTC and a second before it
        $accessLogEntry = $this->anAccessRow(null, '2025-11-16 00:00:00');
        $this->anAccessRow(null, '2025-11-15 23:59:59');

        // When a date of 17 November in Colombo, still 16 November in UTC, is replayed
        $this->runPrune('2026-11-17T03:00:00+05:30')->assertSuccessful();

        // Then the cutoff is the UTC day's, so the row on 16 November is kept
        $this->assertRemaining([$accessLogEntry]);
    }

    #[Test]
    public function when_the_purge_runs_twice_then_the_second_run_deletes_and_audits_nothing(): void
    {
        // Given an expired company row, already purged once
        $this->anAccessRow($this->company, '2018-01-01 00:00:00');
        $this->runPrune()->assertSuccessful();

        // When the purge runs again
        $this->runPrune()->expectsOutput('0 expired access-log row(s) deleted.')->assertSuccessful();

        // Then the company still has its one audit row
        $this->assertSame(1, $this->purgeRowsOf($this->company));
    }

    #[Test]
    public function when_only_rows_with_no_company_are_deleted_then_no_audit_row_is_written(): void
    {
        // Given an expired row with no company
        $this->anAccessRow(null, '2024-01-01 00:00:00');

        // When the purge runs
        $this->runPrune()->expectsOutput('1 expired access-log row(s) deleted.')->assertSuccessful();

        // Then nothing is audited beyond the ready-made company's rows
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_rows_are_purged_then_no_audit_trail_row_is_deleted(): void
    {
        // Given an audit-trail row eight years old, and an expired access-log row of its company
        $auditEntry = AuditEntry::factory()->forCompany($this->company)->recordedAt(CarbonImmutable::parse('2018-01-01 00:00:00'))->create();
        $this->anAccessRow($this->company, '2018-01-01 00:00:00');

        // When the purge runs
        $this->runPrune()->assertSuccessful();

        // Then the old audit-trail row is still there
        $this->assertModelExists($auditEntry);
    }

    // Happy
    #[Test]
    public function when_old_rows_are_purged_then_each_affected_company_gets_one_info_audit_row_with_its_count(): void
    {
        // Given two expired rows in a seven-year company, three in a one-year company, and one with no company
        AccessLogEntry::factory()->count(2)->forCompany($this->company)->seenAt(CarbonImmutable::parse('2018-01-01 00:00:00'))->create();
        AccessLogEntry::factory()->count(3)->forCompany($this->shortCompany)->seenAt(CarbonImmutable::parse('2024-01-01 00:00:00'))->create();
        $this->anAccessRow(null, '2024-01-01 00:00:00');

        // When the purge runs
        $this->runPrune()->expectsOutput('6 expired access-log row(s) deleted.')->assertSuccessful();

        // Then each company has one system audit row with its own count
        $this->assertPurgeAudited($this->company, 2);
        $this->assertPurgeAudited($this->shortCompany, 3);
    }

    protected function anAccessRow(?Company $company, string $lastSeenAt): AccessLogEntry
    {
        $accessLogEntryFactory = AccessLogEntry::factory()->seenAt(CarbonImmutable::parse($lastSeenAt));

        return ($company === null ? $accessLogEntryFactory : $accessLogEntryFactory->forCompany($company))->create();
    }

    protected function runPrune(?string $date = null): PendingCommand
    {
        $command = $this->artisan('access-log:prune', $date !== null ? ['--date' => $date] : []);
        assert($command instanceof PendingCommand);

        return $command;
    }

    /**
     * @param  list<AccessLogEntry>  $rows
     */
    protected function assertRemaining(array $rows): void
    {
        $expected = array_map(fn (AccessLogEntry $accessLogEntry): string => $accessLogEntry->getKey(), $rows);
        sort($expected);

        $this->assertSame($expected, AccessLogEntry::query()->orderBy('id')->pluck('id')->all());
    }

    protected function purgeRowsOf(Company $company): int
    {
        return AuditEntry::query()->where(['action' => AuditAction::AccessLogPurged, 'company_id' => $company->getKey()])->count();
    }

    protected function assertPurgeAudited(Company $company, int $count): void
    {
        $auditEntry = AuditEntry::query()->where(['action' => AuditAction::AccessLogPurged, 'company_id' => $company->getKey()])->sole();

        $this->assertSame([
            'row' => [null, 'AccessLogPurged', 'company', $company->getKey(), null, 'Old sign-in records deleted'],
            'actor_and_origin' => [null, null, null, null, null, null],
            'severity_and_count' => ['info', ['count' => $count]],
        ], [
            'row' => [$auditEntry->stored_event_id, $auditEntry->event_class, $auditEntry->subject_type->value, $auditEntry->subject_id, $auditEntry->subject_label, $auditEntry->description],
            'actor_and_origin' => [$auditEntry->actor_user_id, $auditEntry->actor_role_code, $auditEntry->actor_label, $auditEntry->ip_address, $auditEntry->user_agent, $auditEntry->request_id],
            'severity_and_count' => [$auditEntry->severity, $auditEntry->metadata],
        ]);
    }
}
