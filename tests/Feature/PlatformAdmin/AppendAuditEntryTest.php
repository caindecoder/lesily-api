<?php

namespace Tests\Feature\PlatformAdmin;

use ValueError;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Entities\AuditEntry;

/**
 * Slice-plans-billing T6 — the audit_trail foundation (erd-audit-trail /
 * ERD-1-11): append-only table + AuditEntry model + factory, written first by
 * UC-1-122's read path at T7 (direct insert, NULL stored_event_id). Immutable
 * by convention — no update/delete paths are built; no write route answers
 * (ViewAuditTrailTest).
 *
 * @testclass-carveout: infra-primitive — the write is covered at the use case by
 * Billing\StaffConsole\ReviewInvoiceAsAdminTest (via
 * ReviewInvoiceAsAdminInteractor::recordAdminReview); these pins prove the
 * append-only schema/model/factory primitive beneath it.
 */
class AppendAuditEntryTest extends PlatformAdminTestCase
{
    // Sad
    // action stands for every required column; naming the column stops another failure passing
    #[Test]
    public function when_appending_an_entry_missing_a_required_field_then_insert_is_rejected(): void
    {
        // Given an otherwise-valid entry with no action (setAttribute pushes
        // null past the property type on purpose — the DB constraint is the
        // thing under test)
        $auditEntry = AuditEntry::factory()->make();
        $auditEntry->setAttribute('action', null);

        // When it is appended
        try {
            $auditEntry->save();
            $this->fail('Expected the NOT NULL constraint on action to reject the insert.');
        } catch (QueryException $queryException) {
            // Then the insert is rejected by the integrity constraint on that column
            $this->assertNotNullViolationOn($queryException, 'action');
        }
    }

    #[Test, DataProvider('provideUnknownCodes')]
    public function when_an_entry_names_an_unknown_code_then_it_is_refused(string $field): void
    {
        // Given an entry naming a code that is not an audit code
        $attributes = [$field => 'not_a_code'];

        try {
            // When it is appended
            AuditEntry::factory()->create($attributes);
            $this->fail("Expected the unknown {$field} to be refused.");
        } catch (ValueError) {
            // Then it is refused, and nothing is stored
            $this->assertDatabaseCount('audit_trail', 0);
        }
    }

    // Edge
    // No tenant, no human actor and no source event must all stay allowed for platform system rows
    #[Test]
    public function when_appending_a_platform_level_system_entry_then_nullable_scopes_hold(): void
    {
        // Given a platform-level, system-driven entry outside the event flow
        $auditEntry = AuditEntry::factory()->platformLevel()->system()->create();

        // Then the row persists with the full nullable trio
        $this->assertDatabaseHas('audit_trail', [
            'id' => $auditEntry->getKey(),
            'company_id' => null,
            'actor_user_id' => null,
            'stored_event_id' => null,
        ]);
    }

    // stored_event_id is a soft reference by design; a hard foreign key would break tooling-written rows
    #[Test]
    public function when_appending_an_entry_with_an_unmatched_stored_event_id_then_insert_succeeds(): void
    {
        // Given an entry referencing a stored event that does not exist
        $auditEntry = AuditEntry::factory()->fromStoredEvent(999999)->create();

        // Then the row persists carrying the unmatched reference
        $this->assertDatabaseHas('audit_trail', [
            'id' => $auditEntry->getKey(),
            'stored_event_id' => 999999,
        ]);
    }

    // The metadata and recorded_at casts are behaviour other code relies on, not decoration
    #[Test]
    public function when_an_entry_carries_metadata_then_casts_round_trip(): void
    {
        // Given an entry carrying an event-class-specific metadata shape
        $metadata = ['reason' => 'dispute triage', 'evidence_ref' => 'TICKET-4821'];
        $auditEntry = AuditEntry::factory()->withMetadata($metadata)->create();

        // When it is read back from the table
        $auditEntry = $auditEntry->refresh();

        // Then both declared casts hydrate the stored values
        $this->assertSame($metadata, $auditEntry->metadata);
        $this->assertInstanceOf(CarbonInterface::class, $auditEntry->recorded_at);
    }

    // Happy
    // The table is append-only: no update columns, and severity falls to the database default
    #[Test]
    public function when_appending_a_tenant_scoped_entry_then_row_persists_append_only(): void
    {
        // Given a tenant-scoped admin-review entry
        $auditEntry = AuditEntry::factory()->create();

        // Then the row persists append-only with the DB-default severity
        $this->assertAppendOnlyPersistence($auditEntry);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideUnknownCodes(): array
    {
        return [
            'an unknown action' => ['action'],
            'an unknown subject type' => ['subject_type'],
        ];
    }

    /**
     * The row persisted append-only — created_at stamped, severity defaulted
     * to 'info' by the DATABASE (the factory omits the column, so the default
     * is the live path), and the table carries neither updated_at nor
     * deleted_at (the ERD-1-11 append-only deviation).
     */
    protected function assertAppendOnlyPersistence(AuditEntry $auditEntry): void
    {
        $this->assertDatabaseHas('audit_trail', [
            'id' => $auditEntry->getKey(),
            'severity' => 'info',
        ]);
        $this->assertNotNull($auditEntry->fresh()?->created_at);
        $this->assertFalse(Schema::hasColumn('audit_trail', 'updated_at'));
        $this->assertFalse(Schema::hasColumn('audit_trail', 'deleted_at'));
    }
}
