<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function MedAsset\Data\connect_database;
use function MedAsset\Data\load_database_config;
use function MedAsset\Tests\Support\assert_test_database_config;
use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\Tests\Support\TEST_CONFIG_PATH;

/**
 * Infrastructure test: the shared PDO connection code reaches the
 * test database with the test user.
 *
 * It does not create, delete or change data. The session is set to
 * read-only, so PostgreSQL itself would reject any write.
 */
final class DatabaseConnectionTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->pdo->exec('SET default_transaction_read_only = on');
    }

    public function testSimpleQueryRuns(): void
    {
        $value = $this->pdo->query('SELECT 1 AS result')->fetchColumn();

        $this->assertSame(1, $value);
    }

    public function testConnectedToTestDatabase(): void
    {
        $database = $this->pdo->query('SELECT current_database()')->fetchColumn();

        $this->assertSame('medasset_test', $database);
    }

    public function testConnectedAsTestUser(): void
    {
        $user = $this->pdo->query('SELECT current_user')->fetchColumn();

        $this->assertSame('medasset_test_app', $user);
    }

    public function testSessionUsesUtcAndIsReadOnly(): void
    {
        $this->assertSame('UTC', $this->pdo->query('SHOW TimeZone')->fetchColumn());
        $this->assertSame('on', $this->pdo->query('SHOW default_transaction_read_only')->fetchColumn());
    }

    public function testFailedConnectionDoesNotExposeCredentials(): void
    {
        $wrongPassword = 'fictional-wrong-password';
        $db = ['password' => $wrongPassword] + load_database_config(TEST_CONFIG_PATH);
        assert_test_database_config($db);

        try {
            connect_database($db);
            $this->fail('A connection with a wrong password was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Could not connect to the database', $exception->getMessage());
            $this->assertStringNotContainsString($wrongPassword, $exception->getMessage());
            $this->assertStringNotContainsString($db['user'], $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }
}
