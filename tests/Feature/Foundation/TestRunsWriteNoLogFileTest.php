<?php

namespace Tests\Feature\Foundation;

use RuntimeException;
use PHPUnit\Framework\Attributes\Test;

class TestRunsWriteNoLogFileTest extends FoundationTestCase
{
    // Happy
    #[Test]
    public function when_a_failure_is_reported_during_a_test_run_then_no_log_file_grows(): void
    {
        // Given the size of the log files before the report
        $logFilesSize = $this->logFilesSize();

        // When a failure is reported
        report(new RuntimeException('Induced failure.'));

        // Then no log file has grown
        $this->assertSame($logFilesSize, $this->logFilesSize());
    }

    protected function logFilesSize(): int
    {
        clearstatcache();

        return array_sum(array_map(filesize(...), glob(storage_path('logs/*.log')) ?: []));
    }
}
