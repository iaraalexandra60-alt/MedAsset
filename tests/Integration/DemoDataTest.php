<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

use function MedAsset\Tests\Support\open_test_database;

require_once __DIR__ . '/../../database/setup/demo_data.php';

/**
 * Shared demonstration data used by the development and production setup
 * scripts. Runs in a rolled-back transaction on medasset_test; the
 * credentials file is a temporary file removed afterwards.
 */
final class DemoDataTest extends TestCase
{
    private PDO $pdo;
    private string $credentialsFile;

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->pdo->beginTransaction();
        $this->credentialsFile = sys_get_temp_dir() . '/medasset-demo-' . bin2hex(random_bytes(4)) . '.txt';
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        if (is_file($this->credentialsFile)) {
            unlink($this->credentialsFile);
        }
    }

    public function testCreatesMissingDataOnceAndStoresOnlyPasswordHashes(): void
    {
        $first = create_demo_accounts_and_equipment($this->pdo);
        $second = create_demo_accounts_and_equipment($this->pdo);

        $this->assertCount(count(DEMO_USERS), $first['created']);
        $this->assertSame([], $first['kept']);
        $this->assertSame(count(DEMO_EQUIPMENT), $first['new_equipment']);

        $this->assertSame([], $second['created'], 'A second run creates no account.');
        $this->assertSame(array_column(DEMO_USERS, 0), $second['kept']);
        $this->assertSame(0, $second['new_equipment']);

        $hash = $this->pdo->prepare('SELECT password_hash, role FROM users WHERE username = :username');
        foreach ($first['created'] as [$role, $username, $password]) {
            $hash->execute(['username' => $username]);
            $stored = $hash->fetch();
            $this->assertSame($role, $stored['role']);
            $this->assertNotSame($password, $stored['password_hash'], 'The plain password is not stored.');
            $this->assertTrue(password_verify($password, $stored['password_hash']));
            $this->assertGreaterThanOrEqual(16, strlen($password));
        }
    }

    public function testCredentialsFileHasOneHeaderAndOneLinePerNewAccount(): void
    {
        $created = create_demo_accounts_and_equipment($this->pdo)['created'];

        append_demo_credentials($this->credentialsFile, array_slice($created, 0, 2), 'production');
        append_demo_credentials($this->credentialsFile, array_slice($created, 2), 'production');
        append_demo_credentials($this->credentialsFile, [], 'production');

        $lines = file($this->credentialsFile, FILE_IGNORE_NEW_LINES);
        $this->assertSame(1, count(array_filter($lines, fn ($l) => str_starts_with($l, '# MedAsset production'))));
        $accountLines = array_values(array_filter($lines, fn ($l) => $l !== '' && $l[0] !== '#'));
        $this->assertCount(count(DEMO_USERS), $accountLines);
        $this->assertSame("{$created[0][0]} | {$created[0][1]} | {$created[0][2]}", $accountLines[0]);
    }
}
