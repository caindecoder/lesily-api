<?php

namespace Tests\Feature\Foundation;

use Closure;
use RuntimeException;
use Illuminate\Support\Arr;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\IncomingEntry;
use PHPUnit\Framework\Attributes\Test;
use App\Providers\TelescopeServiceProvider;
use Laravel\Telescope\IncomingExceptionEntry;
use PHPUnit\Framework\Attributes\DataProvider;

class TelescopeKeepsOnlyFailuresOutsideLocalTest extends FoundationTestCase
{
    /** @var array<int, Closure> */
    protected array $registeredFilters;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registeredFilters = Telescope::$filterUsing;
    }

    protected function tearDown(): void
    {
        Telescope::$filterUsing = $this->registeredFilters;

        parent::tearDown();
    }

    // Sad
    #[Test]
    public function when_a_successful_request_is_seen_outside_local_then_it_is_not_recorded(): void
    {
        // Given a request that succeeded, in production
        $incomingEntry = IncomingEntry::make(['response_status' => 200])->type(EntryType::REQUEST);

        // When Telescope's filter judges it
        $recorded = $this->filterRecords($incomingEntry, 'production');

        // Then it is dropped
        $this->assertFalse($recorded);
    }

    // Edge
    #[Test]
    public function when_running_locally_then_a_successful_request_is_recorded(): void
    {
        // Given a request that succeeded, on a developer's machine
        $incomingEntry = IncomingEntry::make(['response_status' => 200])->type(EntryType::REQUEST);

        // When Telescope's filter judges it
        $recorded = $this->filterRecords($incomingEntry, 'local');

        // Then it is kept
        $this->assertTrue($recorded);
    }

    // Happy
    /**
     * @param  array<string, mixed>  $content
     */
    #[Test]
    #[DataProvider('provideFailures')]
    public function when_a_failure_is_seen_outside_local_then_it_is_recorded(string $type, array $content): void
    {
        // Given a failed request, a failed job or a scheduled task, in production
        $incomingEntry = IncomingEntry::make($content)->type($type);

        // When Telescope's filter judges it
        $recorded = $this->filterRecords($incomingEntry, 'production');

        // Then it is kept
        $this->assertTrue($recorded);
    }

    #[Test]
    public function when_a_reportable_exception_is_seen_outside_local_then_it_is_recorded(): void
    {
        // Given an exception the handler reports, in production
        $incomingExceptionEntry = IncomingExceptionEntry::make(new RuntimeException('Receipt engine down.'), [])
            ->type(EntryType::EXCEPTION);

        // When Telescope's filter judges it
        $recorded = $this->filterRecords($incomingExceptionEntry, 'production');

        // Then it is kept
        $this->assertTrue($recorded);
    }

    protected function filterRecords(IncomingEntry $incomingEntry, string $environment): bool
    {
        $this->app->detectEnvironment(fn (): string => $environment);
        (new TelescopeServiceProvider($this->app))->register();

        $filter = Arr::last(Telescope::$filterUsing);
        assert($filter instanceof Closure);

        return $filter($incomingEntry) === true;
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function provideFailures(): array
    {
        return [
            'a failed request' => [EntryType::REQUEST, ['response_status' => 500]],
            'a failed job' => [EntryType::JOB, ['status' => 'failed']],
            'a scheduled task' => [EntryType::SCHEDULED_TASK, []],
        ];
    }
}
