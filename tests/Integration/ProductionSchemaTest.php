<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function MedAsset\Data\connect_database;
use function MedAsset\Data\load_database_config;
use function MedAsset\Tests\Support\assert_test_database_config;
use function MedAsset\Tests\Support\open_test_database;
use function MedAsset\Tests\Support\test_database_row_counts;

use const MedAsset\Tests\Support\TEST_CONFIG_PATH;

require_once __DIR__ . '/../../database/setup/schema_setup.php';
require_once __DIR__ . '/../../database/setup/demo_data.php';

/**
 * D019: in production the application keeps its tables in its own schema
 * and never falls back to tables with the same names in "public".
 *
 * Each test uses a new schema with a random name in medasset_test. The
 * tables of "public" in medasset_test play the role of the tables of other
 * accounts: their row counts must not change. tearDown drops only the
 * schema created by the test.
 */
final class ProductionSchemaTest extends TestCase
{
    private const SCHEMA_PREFIX = 'medasset_schema_test_';

    private PDO $pdo;
    private string $schema;
    /** @var array<string, int> */
    private array $publicCountsBefore;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->schema = self::SCHEMA_PREFIX . bin2hex(random_bytes(4));
        $this->publicCountsBefore = test_database_row_counts($this->pdo);
    }

    protected function tearDown(): void
    {
        $cleanup = open_test_database();
        // Only the random schema created by this test is ever dropped.
        if (str_starts_with($this->schema, self::SCHEMA_PREFIX)) {
            $cleanup->exec('DROP SCHEMA IF EXISTS "' . $this->schema . '" CASCADE');
        }
        $this->assertSame(
            $this->publicCountsBefore,
            test_database_row_counts($cleanup),
            'The tables of "public" are never changed.'
        );
    }

    public function testCreatesTheSchemaOwnedByTheCurrentAccountWithoutAccessForOtherRoles(): void
    {
        $this->assertSame('created', ensure_owned_schema($this->pdo, $this->schema));

        $state = describe_owned_schema($this->pdo, $this->schema);
        $this->assertTrue($state['exists']);
        $this->assertTrue($state['owned_by_current_user']);
        $this->assertFalse($state['public_has_privileges']);

        $this->assertSame('already_owned', ensure_owned_schema($this->pdo, $this->schema), 'A second run changes nothing.');
    }

    public function testRevokesPrivilegesThatPublicHadOnAnExistingOwnedSchema(): void
    {
        $this->pdo->exec('CREATE SCHEMA "' . $this->schema . '"');
        $this->pdo->exec('GRANT USAGE ON SCHEMA "' . $this->schema . '" TO PUBLIC');
        $this->assertTrue(describe_owned_schema($this->pdo, $this->schema)['public_has_privileges']);

        $this->assertSame('already_owned', ensure_owned_schema($this->pdo, $this->schema));
        $this->assertFalse(describe_owned_schema($this->pdo, $this->schema)['public_has_privileges']);
    }

    public function testRefusesThePublicSchema(): void
    {
        $this->expectException(RuntimeException::class);
        ensure_owned_schema($this->pdo, 'public');
    }

    public function testChecksLookOnlyInTheConfiguredSchema(): void
    {
        $this->assertSame(
            array_keys(SCHEMA_EXPECTED_COLUMNS),
            find_existing_schema_tables($this->pdo, 'public'),
            'Precondition: "public" of medasset_test has the MedAsset tables.'
        );

        ensure_owned_schema($this->pdo, $this->schema);

        $this->assertSame([], find_existing_schema_tables($this->pdo, $this->schema));
    }

    public function testAppliesTheTablesInTheConfiguredSchemaOnly(): void
    {
        ensure_owned_schema($this->pdo, $this->schema);

        $this->assertSame('applied', ensure_schema($this->pdo, $this->schema));
        $this->assertSame(array_keys(SCHEMA_EXPECTED_COLUMNS), find_existing_schema_tables($this->pdo, $this->schema));
        $this->assertSame([], find_schema_differences($this->pdo, $this->schema));
        $this->assertSame('already_present', ensure_schema($this->pdo, $this->schema), 'A second run changes nothing.');

        $owners = $this->pdo->prepare(
            'SELECT count(*) FROM pg_tables WHERE schemaname = :schema AND tableowner <> current_user'
        );
        $owners->execute(['schema' => $this->schema]);
        $this->assertSame(0, $owners->fetchColumn(), 'Every table belongs to the current account.');
    }

    public function testStopsWithoutChangesWhenTheSchemaHasOnlySomeTables(): void
    {
        ensure_owned_schema($this->pdo, $this->schema);
        $this->pdo->exec('CREATE TABLE "' . $this->schema . '".users (id integer)');

        try {
            ensure_schema($this->pdo, $this->schema);
            $this->fail('A partial schema must stop the setup.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('No changes made', $exception->getMessage());
        }
        $this->assertSame(['users'], find_existing_schema_tables($this->pdo, $this->schema));
    }

    public function testConnectionWithASchemaUsesItsTablesAndDemoDataLandsThere(): void
    {
        ensure_owned_schema($this->pdo, $this->schema);
        ensure_schema($this->pdo, $this->schema);

        $schemaPdo = $this->connectWithSchema();
        // Only the schema, without "public" (PostgreSQL omits unneeded quotes).
        $this->assertSame($this->schema, $schemaPdo->query('SHOW search_path')->fetchColumn());

        $result = create_demo_accounts_and_equipment($schemaPdo);

        $this->assertCount(count(DEMO_USERS), $result['created']);
        $count = $this->pdo->query('SELECT count(*) FROM "' . $this->schema . '".users')->fetchColumn();
        $this->assertSame(count(DEMO_USERS), $count);
        // tearDown confirms that the "public" tables did not change.
    }

    public function testConnectionWithASchemaNeverFallsBackToPublic(): void
    {
        ensure_owned_schema($this->pdo, $this->schema);
        $schemaPdo = $this->connectWithSchema();

        try {
            $schemaPdo->query('SELECT count(*) FROM users');
            $this->fail('A table missing from the schema must not be read from "public".');
        } catch (PDOException $exception) {
            $this->assertSame('42P01', $exception->errorInfo[0], 'undefined_table');
        }
    }

    private function connectWithSchema(): PDO
    {
        $db = load_database_config(TEST_CONFIG_PATH);
        assert_test_database_config($db);

        return connect_database(['schema' => $this->schema] + $db);
    }
}
