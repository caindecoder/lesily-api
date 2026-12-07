<?php

namespace Tests\Feature\PlatformAdmin;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;

class ReadTheStaffConsoleDomainTest extends PlatformAdminTestCase
{
    protected const string SETTING = 'PLATFORM_PANEL_DOMAIN';

    // Edge
    #[Test]
    #[DataProvider('provideMangledSettings')]
    public function when_the_console_domain_setting_is_mangled_then_it_reads_as_one_lower_case_domain(string $setting, string $expectedDomain): void
    {
        // Given the environment sets the staff console's domain as written in the row

        // When the platform settings are read
        $domain = $this->readTheConsoleDomainFrom($setting);

        // Then the console's domain is the expected lower-case one, never blank
        $this->assertSame($expectedDomain, $domain);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideMangledSettings(): array
    {
        return [
            'left blank' => ['', 'admin.lesily.test'],
            'written in capitals' => ['ADMIN.LESILY.COM', 'admin.lesily.com'],
        ];
    }

    protected function readTheConsoleDomainFrom(string $setting): string
    {
        $_SERVER[self::SETTING] = $_ENV[self::SETTING] = $setting;

        try {
            /** @var array{panel_domain: string} $platformSettings */
            $platformSettings = require config_path('platform.php');
        } finally {
            unset($_SERVER[self::SETTING], $_ENV[self::SETTING]);
        }

        return $platformSettings['panel_domain'];
    }
}
