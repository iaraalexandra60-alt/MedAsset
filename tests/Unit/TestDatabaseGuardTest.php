<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;

use function MedAsset\Tests\Support\assert_test_database_config;

/**
 * Infrastructure test: the guard that keeps database tests away from
 * the development database. No connection is opened.
 */
final class TestDatabaseGuardTest extends TestCase
{
    private const FICTIONAL_PASSWORD = 'fictional-password';

    public function testAcceptsTestEnvironmentConfiguration(): void
    {
        assert_test_database_config($this->config('medasset_test', 'medasset_test_app'));

        $this->addToAssertionCount(1);
    }

    public function testRejectsDevelopmentDatabase(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('configured database is "medasset_dev"');

        assert_test_database_config($this->config('medasset_dev', 'medasset_app'));
    }

    public function testRejectsDevelopmentUserOnTestDatabase(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('configured user is "medasset_app"');

        assert_test_database_config($this->config('medasset_test', 'medasset_app'));
    }

    public function testRejectionMessageDoesNotContainPassword(): void
    {
        try {
            assert_test_database_config($this->config('medasset_dev', 'medasset_app'));
            $this->fail('The development configuration was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString(self::FICTIONAL_PASSWORD, $exception->getMessage());
        }
    }

    private function config(string $name, string $user): array
    {
        return [
            'host' => 'localhost',
            'port' => 5432,
            'name' => $name,
            'user' => $user,
            'password' => self::FICTIONAL_PASSWORD,
        ];
    }
}
