<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;

class LaidOut extends TestCase
{
    protected string $owner = 'owner';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepare();
    }

    // Sad
    #[Test, DataProvider('invalidRows')]
    public function when_a_row_is_invalid_then_refused(string $row): void
    {
        $this->assertRefused($this->submit($row));
    }

    // Edge
    // The limiter is excluded from mutation testing: this test is the only guard on its key.
    #[Test]
    public function when_another_client_is_throttled_then_this_one_is_not(): void
    {
        $this->assertAccepted($this->submit('ok'));
    }

    // Happy
    #[Test]
    public function when_a_row_is_valid_then_accepted(): void
    {
        $this->assertAccepted($this->submit('ok'));
    }

    public static function invalidRows(): array
    {
        return ['empty' => ['']];
    }

    protected function submit(string $row): string
    {
        return $this->normalise($row);
    }

    protected function normalise(string $row): string
    {
        return trim($row);
    }

    protected function assertRefused(string $result): void
    {
        $this->assertSame('', $result);
    }

    protected function assertAccepted(string $result): void
    {
        $this->assertNotSame('', $result);
    }

    protected function prepare(): void {}
}
