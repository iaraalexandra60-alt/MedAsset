<?php

declare(strict_types=1);

namespace MedAsset\Tests\Http;

require_once __DIR__ . '/../Support/HttpTestCase.php';

use MedAsset\Tests\Support\HttpClient;
use MedAsset\Tests\Support\HttpResponse;
use MedAsset\Tests\Support\HttpServer;
use MedAsset\Tests\Support\HttpTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use const MedAsset\Api\TEST_API_KEY_VARIABLE;
use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;

/**
 * REST API infrastructure over HTTP (D021, D023): public/api.php on the
 * PHP built-in server with MEDASSET_ENV=test and a fictional key that
 * exists only in these tests. Requests use /api.php/v1/... (PATH_INFO);
 * the /api/v1/... form needs URL rewriting on Apache (DEPLOYMENT.md).
 */
final class ApiHttpTest extends HttpTestCase
{
    private const KEY = 'fictional-api-test-key-6f1c2b9e0d4a7358';

    public static function setUpBeforeClass(): void
    {
        static::$server = new HttpServer('test', 'public', [TEST_API_KEY_VARIABLE => self::KEY]);
    }

    public function testValidKeyGivesTheStatusAsJson(): void
    {
        $response = $this->client()->get('api.php/v1/status', ['X-API-Key: ' . self::KEY]);

        $this->assertSame(200, $response->status, static::$server->log());
        $this->assertSame('application/json; charset=utf-8', $response->header('content-type'));
        $this->assertSame('no-store', $response->header('cache-control'));
        $this->assertSame('nosniff', $response->header('x-content-type-options'));
        $this->assertSame(['status' => 'ok', 'api_version' => 'v1'], json_decode($response->body, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testTrailingSlashIsAccepted(): void
    {
        $this->assertSame(200, $this->client()->get('api.php/v1/status/', ['X-API-Key: ' . self::KEY])->status);
    }

    public static function invalidKeyHeaders(): array
    {
        return [
            'no header' => [[]],
            'empty key' => [['X-API-Key: ']],
            'wrong key' => [['X-API-Key: fictional-api-test-key-6f1c2b9e0d4a735X']],
            'uppercase key' => [['X-API-Key: ' . strtoupper(self::KEY)]],
            'key in another header' => [['Authorization: Bearer ' . self::KEY]],
        ];
    }

    #[DataProvider('invalidKeyHeaders')]
    public function testMissingOrInvalidKeyIsUnauthorized(array $headers): void
    {
        $response = $this->client()->get('api.php/v1/status', $headers);

        $this->assertApiError($response, 401, 'unauthorized');
    }

    public function testKeyInTheQueryStringIsNotAccepted(): void
    {
        $this->assertApiError($this->client()->get('api.php/v1/status?api_key=' . self::KEY), 401, 'unauthorized');
    }

    public function testAuthenticationComesBeforeRouting(): void
    {
        $this->assertApiError($this->client()->get('api.php/v1/does-not-exist'), 401, 'unauthorized');
    }

    public static function unknownPaths(): array
    {
        return [
            'unknown resource' => ['api.php/v1/does-not-exist'],
            'no path' => ['api.php'],
            'version only' => ['api.php/v1'],
            'other version' => ['api.php/v2/status'],
            'web page name' => ['api.php/v1/dashboard'],
            'parent path' => ['api.php/v1/../status'],
        ];
    }

    #[DataProvider('unknownPaths')]
    public function testUnknownPathIsNotFound(string $path): void
    {
        $this->assertApiError($this->client()->get($path, ['X-API-Key: ' . self::KEY]), 404, 'not_found');
    }

    public static function unsupportedMethods(): array
    {
        return [['POST'], ['PUT'], ['DELETE'], ['PATCH']];
    }

    #[DataProvider('unsupportedMethods')]
    public function testUnsupportedMethodIsNotAllowed(string $method): void
    {
        $response = $this->client()->send($method, 'api.php/v1/status', ['X-API-Key: ' . self::KEY]);

        $this->assertApiError($response, 405, 'method_not_allowed');
        $this->assertSame('GET', $response->header('allow'));
    }

    public function testApiNeverStartsASessionOrSetsCookies(): void
    {
        foreach ([
            $this->client()->get('api.php/v1/status', ['X-API-Key: ' . self::KEY]),
            $this->client()->get('api.php/v1/status'),
            $this->client()->get('api.php/v1/does-not-exist', ['X-API-Key: ' . self::KEY]),
            $this->client()->send('DELETE', 'api.php/v1/status', ['X-API-Key: ' . self::KEY]),
        ] as $response) {
            $this->assertSame([], $response->headers('set-cookie'));
        }
    }

    public function testWebSessionCookieDoesNotAuthenticateTheApi(): void
    {
        $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager', static::PASSWORD);
        $browser = $this->signedInClient('manager');
        $this->assertSame(200, $browser->get('index.php?page=dashboard')->status, 'Precondition: signed in.');

        $this->assertApiError($browser->get('api.php/v1/status'), 401, 'unauthorized');

        $withKey = $browser->get('api.php/v1/status', ['X-API-Key: ' . self::KEY]);
        $this->assertSame(200, $withKey->status);
        $this->assertSame([], $withKey->headers('set-cookie'));
        $this->assertSame(200, $browser->get('index.php?page=dashboard')->status, 'The web session is unchanged.');
    }

    public function testWebRoutesAreSeparateFromTheApi(): void
    {
        $page = $this->client()->get('index.php?page=v1/status');
        $this->assertSame(404, $page->status);
        $this->assertStringStartsWith('text/html', (string) $page->header('content-type'));

        $login = $this->client()->get('index.php?page=login');
        $this->assertSame(200, $login->status);
        $this->assertNotSame([], $login->headers('set-cookie'), 'The web interface still uses its session.');
    }

    public function testWithoutAConfiguredKeyTheApiIsUnavailable(): void
    {
        foreach ([[], [TEST_API_KEY_VARIABLE => 'replace-with-a-random-key-of-at-least-32-characters'], [TEST_API_KEY_VARIABLE => 'short']] as $variables) {
            $server = new HttpServer('test', 'public', $variables);
            try {
                $response = (new HttpClient($server->baseUrl))->get('api.php/v1/status', ['X-API-Key: short']);
            } finally {
                $server->stop();
            }
            $this->assertApiError($response, 503, 'service_unavailable');
        }
    }

    public function testUnexpectedFailureGivesAGenericJsonError(): void
    {
        $server = new HttpServer('unsupported-environment', 'public', [TEST_API_KEY_VARIABLE => self::KEY]);
        try {
            $response = (new HttpClient($server->baseUrl))->get('api.php/v1/status', ['X-API-Key: ' . self::KEY]);
        } finally {
            $server->stop();
        }

        $this->assertApiError($response, 500, 'internal_error');
        $this->assertStringNotContainsString('environment', strtolower($response->body));
    }

    /**
     * Agreed error format, JSON headers and no technical information.
     */
    private function assertApiError(HttpResponse $response, int $status, string $code): void
    {
        $this->assertSame($status, $response->status, $response->body);
        $this->assertSame('application/json; charset=utf-8', $response->header('content-type'));
        $this->assertSame('no-store', $response->header('cache-control'));

        $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['error'], array_keys($body));
        $this->assertSame(['code', 'message'], array_keys($body['error']));
        $this->assertSame($code, $body['error']['code']);
        $this->assertIsString($body['error']['message']);

        foreach (['.php', 'Exception', 'SQLSTATE', 'Stack', '\\', 'medasset_test', self::KEY] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $response->body);
        }
        $this->assertSame([], $response->headers('set-cookie'));
    }
}
