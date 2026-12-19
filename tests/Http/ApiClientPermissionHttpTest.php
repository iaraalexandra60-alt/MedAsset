<?php

declare(strict_types=1);

namespace MedAsset\Tests\Http;

require_once __DIR__ . '/../Support/HttpTestCase.php';

use MedAsset\Tests\Support\HttpResponse;
use MedAsset\Tests\Support\HttpServer;
use MedAsset\Tests\Support\HttpTestCase;

use const MedAsset\Api\TEST_API_KEY_VARIABLE;
use const MedAsset\Api\TEST_LIMITED_API_KEY_VARIABLE;
use const MedAsset\ROLE_EXTERNAL_SYSTEM;

/**
 * Authorization by API client (D028) and the technical role, over HTTP:
 * the client of the key decides what it may call; a valid key of a client
 * without permission gets 403 (also on the external fault report
 * endpoint); a technical account cannot sign in to the web interface.
 * Fictional keys exist only in these tests.
 */
final class ApiClientPermissionHttpTest extends HttpTestCase
{
    private const KEY = 'fictional-api-test-key-full-0a1b2c3d4e5f6071';
    private const LIMITED_KEY = 'fictional-api-test-key-limited-8f9e0d1c2b3a';

    public static function setUpBeforeClass(): void
    {
        static::$server = new HttpServer('test', 'public', [
            TEST_API_KEY_VARIABLE => self::KEY,
            TEST_LIMITED_API_KEY_VARIABLE => self::LIMITED_KEY,
        ]);
    }

    public function testClientWithPermissionReadsEquipment(): void
    {
        $response = $this->client()->get('api.php/v1/equipment?department=ICU', ['X-API-Key: ' . self::KEY]);

        $this->assertSame(200, $response->status, $response->body);
    }

    public function testValidKeyOfAClientWithoutPermissionIsForbidden(): void
    {
        $status = $this->client()->get('api.php/v1/status', ['X-API-Key: ' . self::LIMITED_KEY]);
        $equipment = $this->client()->get('api.php/v1/equipment?department=ICU', ['X-API-Key: ' . self::LIMITED_KEY]);

        $this->assertSame(200, $status->status, 'Any authenticated client may check the status.');
        $this->assertApiError($equipment, 403, 'forbidden');
    }

    public function testClientWithoutPermissionCannotReportFaults(): void
    {
        $response = $this->client()->postRaw('api.php/v1/fault-reports', '{}', 'application/json', ['X-API-Key: ' . self::LIMITED_KEY, 'Idempotency-Key: limited-client-0001']);

        $this->assertApiError($response, 403, 'forbidden');
    }

    public function testTechnicalAccountCannotSignIn(): void
    {
        // Worst case: the technical account has a real password hash.
        $this->data->createUser(ROLE_EXTERNAL_SYSTEM, 'technical', self::PASSWORD);
        $client = $this->client();
        $form = $client->get('index.php?page=login');

        $response = $client->post('index.php?page=login', [
            'csrf_token' => $form->csrfToken(),
            'username' => $this->data->username('technical'),
            'password' => self::PASSWORD,
        ]);

        $this->assertSame(401, $response->status);
        $this->assertStringContainsString('Invalid username or password.', $response->body);
        $this->assertSame(303, $client->get('index.php?page=inventory')->status, 'Still signed out.');
    }

    private function assertApiError(HttpResponse $response, int $status, string $code): void
    {
        $this->assertSame($status, $response->status, $response->body);
        $this->assertSame('application/json; charset=utf-8', $response->header('content-type'));
        $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($code, $body['error']['code']);
        $this->assertStringNotContainsString(self::KEY, $response->body);
        $this->assertStringNotContainsString(self::LIMITED_KEY, $response->body);
    }
}
