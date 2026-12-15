<?php

declare(strict_types=1);

namespace MedAsset\Tests\Support;

use InvalidArgumentException;
use PDO;
use Throwable;

use function MedAsset\Data\connect_database;
use function MedAsset\Data\load_database_config;

/**
 * A temporary PostgreSQL schema with a random name in medasset_test, for
 * tests that need a whole database structure of their own (migrations,
 * demonstration data). The tables of "public" are not used.
 *
 * drop() removes only the schema created by this object.
 */
final class TemporarySchema
{
    public readonly string $name;
    private readonly PDO $admin;
    private bool $dropped = false;

    public function __construct(string $prefix)
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,30}_$/', $prefix) !== 1) {
            throw new InvalidArgumentException('The prefix must be lowercase letters, digits and underscores, ending with "_".');
        }
        $this->admin = open_test_database();
        $this->name = $prefix . bin2hex(random_bytes(4));
        $this->admin->exec('CREATE SCHEMA "' . $this->name . '"');
    }

    /** Connection with search_path = "public" (the test connection). */
    public function admin(): PDO
    {
        return $this->admin;
    }

    /** New connection whose search_path is only this schema (as in production). */
    public function connect(): PDO
    {
        $db = load_database_config(TEST_CONFIG_PATH);
        assert_test_database_config($db);

        return connect_database(['schema' => $this->name] + $db);
    }

    /** Runs an SQL file in this schema, in one transaction. */
    public function runSqlFile(string $path): void
    {
        $sql = (string) file_get_contents($path);
        $this->admin->beginTransaction();
        try {
            $this->admin->exec('SET LOCAL search_path TO "' . $this->name . '"');
            $this->admin->exec($sql);
            $this->admin->commit();
        } catch (Throwable $exception) {
            $this->admin->rollBack();
            throw $exception;
        }
    }

    public function drop(): void
    {
        if (!$this->dropped) {
            open_test_database()->exec('DROP SCHEMA IF EXISTS "' . $this->name . '" CASCADE');
            $this->dropped = true;
        }
    }
}
