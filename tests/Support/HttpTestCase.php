<?php

declare(strict_types=1);

namespace MedAsset\Tests\Support;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Base class for HTTP tests: one built-in server per test class
 * (MEDASSET_ENV=test), temporary test data cleaned after each test, and
 * a helper that signs a user in with a real session.
 *
 * Not loaded by tests/bootstrap.php, because the concurrency worker uses
 * that bootstrap outside PHPUnit.
 */
abstract class HttpTestCase extends TestCase
{
    protected const PASSWORD = 'Fictional-test-password-3';

    protected static HttpServer $server;
    protected PDO $pdo;
    protected TestData $data;

    public static function setUpBeforeClass(): void
    {
        static::$server = new HttpServer();
    }

    public static function tearDownAfterClass(): void
    {
        static::$server->stop();
    }

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->data = new TestData($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->data->cleanup();
    }

    protected function client(): HttpClient
    {
        return new HttpClient(static::$server->baseUrl);
    }

    /**
     * Signs in the TestData user created with this name and PASSWORD.
     */
    protected function signedInClient(string $name): HttpClient
    {
        $client = $this->client();
        $form = $client->get('index.php?page=login');
        $response = $client->post('index.php?page=login', [
            'csrf_token' => $form->csrfToken(),
            'username' => $this->data->username($name),
            'password' => static::PASSWORD,
        ]);
        $this->assertSame(303, $response->status, 'Sign-in failed: ' . static::$server->log());

        return $client;
    }
}
