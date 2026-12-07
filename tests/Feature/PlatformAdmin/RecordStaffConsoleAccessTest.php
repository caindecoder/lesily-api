<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Tests\Concerns\FreeTierCompany;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\AccessLog\Enums\AccessEvent;
use App\Foundation\AccessLog\Entities\AccessLogEntry;

class RecordStaffConsoleAccessTest extends PlatformAdminTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
        config(['app.debug' => false]);
    }

    // Sad
    #[Test]
    public function when_a_signed_in_person_not_on_the_staff_list_opens_the_console_a_third_time_then_one_refusal_counts_three(): void
    {
        // Given Contoso's owner, not on the staff list, has opened the console twice
        $this->aPlatformAdmin();
        $this->openTheConsoleAs($this->owner);
        $this->openTheConsoleAs($this->owner);

        // When they open it a third time
        $this->openTheConsoleAs($this->owner);

        // Then one refusal row is recorded for them, counted three times, with no company
        $this->assertOneRefusalCounting($this->owner, 3);
    }

    protected function assertOneRefusalCounting(User $user, int $occurrences): void
    {
        $this->assertDatabaseCount('access_log', 1);
        $accessLogEntry = AccessLogEntry::query()->sole();
        $this->assertSame(AccessEvent::NotFound, $accessLogEntry->event);
        $this->assertSame($user->getKey(), $accessLogEntry->user_id);
        $this->assertNull($accessLogEntry->company_id);
        $this->assertSame($occurrences, $accessLogEntry->occurrences);
    }
}
