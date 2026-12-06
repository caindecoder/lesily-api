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
        // Given the log file's size before the report
        $logFileSize = $this->logFileSize();

        // When a failure is reported
        report(new RuntimeException('Induced failure.'));

        // Then the log file has not grown
        $this->assertSame($logFileSize, $this->logFileSize());
    }

    protected function logFileSize(): int
    {
        $logFile = storage_path('logs/laravel.log');
        clearstatcache(true, $logFile);

        return is_file($logFile) ? (int) filesize($logFile) : 0;
    }
}
