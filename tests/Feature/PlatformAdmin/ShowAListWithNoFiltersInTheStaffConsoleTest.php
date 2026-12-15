<?php

namespace Tests\Feature\PlatformAdmin;

use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Livewire\Features\SupportTesting\Testable;

class ShowAListWithNoFiltersInTheStaffConsoleTest extends PlatformAdminTestCase
{
    // Edge
    #[Test]
    public function when_a_list_page_has_no_filters_then_its_records_are_shown_without_a_refusal(): void
    {
        // Given staff, and a list page whose table declares no filters
        $this->actingAs($this->aPlatformAdmin());

        // When they open it
        $testable = Livewire::test(ListWithNoFilters::class);

        // Then its record is shown and no refusal is
        $this->assertListShownWithoutRefusal($testable);
    }

    protected function assertListShownWithoutRefusal(Testable $testable): void
    {
        $testable->assertNotNotified();
        $testable->assertCountTableRecords(1);
        $testable->assertSee('Contoso');
    }
}
