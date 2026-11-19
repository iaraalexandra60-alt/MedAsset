<?php

declare(strict_types=1);

namespace MedAsset\Tests\Http;

use MedAsset\Tests\Support\HttpClient;
use MedAsset\Tests\Support\HttpResponse;
use MedAsset\Tests\Support\HttpServer;
use MedAsset\Tests\Support\TestData;
use PDO;
use PHPUnit\Framework\TestCase;

use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;

/**
 * Sign-in, sign-out, CSRF protection and protected access, through real
 * HTTP requests to the application running on the built-in server with
 * MEDASSET_ENV=test (part of SPEC.md test T06).
 *
 * The test users exist only in medasset_test, so a successful sign-in
 * also proves the server uses the test database.
 */
final class AuthenticationHttpTest extends TestCase
{
    private const PASSWORD = 'Fictional-test-password-1';
    private const SESSION_COOKIE = 'MEDASSET_SESSION';

    private static HttpServer $server;
    private PDO $pdo;
    private TestData $data;
    private int $nurse;
    private int $manager;

    public static function setUpBeforeClass(): void
    {
        self::$server = new HttpServer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    protected function setUp(): void
    {
        $this->pdo = open_test_database();
        $this->data = new TestData($this->pdo);
        $this->nurse = $this->data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'nurse', self::PASSWORD);
        $this->manager = $this->data->createUser(ROLE_CLINICAL_ENGINEERING_MANAGER, 'manager', self::PASSWORD);
    }

    protected function tearDown(): void
    {
        $this->data->cleanup();
    }

    // ---- Sign-in page and session cookie ---------------------------------

    public function testSignInPageHasCsrfTokenSecureCookieAndSecurityHeaders(): void
    {
        $client = $this->client();

        $response = $client->get('index.php?page=login');

        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('<h1 id="sign-in-title">Sign in</h1>', $response->body);
        $this->assertNotNull($response->csrfToken());

        $cookie = $this->sessionCookieHeader($response);
        $this->assertStringContainsStringIgnoringCase('HttpOnly', $cookie);
        $this->assertStringContainsStringIgnoringCase('SameSite=Lax', $cookie);
        $this->assertStringNotContainsStringIgnoringCase('Secure', $cookie, 'Plain HTTP: no Secure flag.');

        $this->assertSame('nosniff', $response->header('X-Content-Type-Options'));
        $this->assertSame('DENY', $response->header('X-Frame-Options'));
        $this->assertStringContainsString("frame-ancestors 'none'", (string) $response->header('Content-Security-Policy'));
    }

    // ---- Protected access -------------------------------------------------

    public function testInventoryRedirectsToSignInWithoutSession(): void
    {
        $response = $this->client()->get('index.php?page=inventory');

        $this->assertSame(303, $response->status);
        $this->assertSame('index.php?page=login', $response->header('Location'));
        $this->assertStringNotContainsString('Equipment Inventory', $response->body);
    }

    public function testForgedSessionCookieIsNotAccepted(): void
    {
        $client = $this->client();
        $client->setCookie(self::SESSION_COOKIE, 'forgedsessionid1234567890abcdef');

        $response = $client->get('index.php?page=inventory');

        $this->assertSame(303, $response->status);
        $this->assertNotSame('forgedsessionid1234567890abcdef', $client->cookie(self::SESSION_COOKIE));
    }

    // ---- Valid sign-in ----------------------------------------------------

    public function testValidSignInRegeneratesSessionAndShowsUserInInventory(): void
    {
        $client = $this->client();
        $form = $client->get('index.php?page=login');
        $sessionBefore = $client->cookie(self::SESSION_COOKIE);

        $response = $client->post('index.php?page=login', [
            'csrf_token' => $form->csrfToken(),
            'username' => $this->data->username('nurse'),
            'password' => self::PASSWORD,
        ]);

        $this->assertSame(303, $response->status);
        $this->assertSame('index.php?page=inventory', $response->header('Location'));
        $this->assertNotNull($client->cookie(self::SESSION_COOKIE));
        $this->assertNotSame($sessionBefore, $client->cookie(self::SESSION_COOKIE), 'The session id must change after sign-in.');

        $inventory = $client->get('index.php?page=inventory');
        $this->assertSame(200, $inventory->status);
        $this->assertStringContainsString('Fictional nurse', $inventory->body);
        $this->assertStringContainsString('Healthcare Professional', $inventory->body);
        $this->assertStringContainsString('Sign out', $inventory->body);
    }

    // ---- Invalid sign-in --------------------------------------------------

    public function testWrongPasswordAndUnknownUserGetTheSameGenericMessage(): void
    {
        $wrongPassword = $this->signIn($this->client(), $this->data->username('nurse'), 'wrong-password');
        $unknownUser = $this->signIn($this->client(), 'no_such_user_' . bin2hex(random_bytes(4)), self::PASSWORD);

        foreach ([$wrongPassword, $unknownUser] as $response) {
            $this->assertSame(401, $response->status);
            $this->assertStringContainsString('Invalid username or password.', $response->body);
            $this->assertStringNotContainsString('wrong-password', $response->body, 'The password is never echoed.');
            $this->assertStringNotContainsStringIgnoringCase('SQLSTATE', $response->body);
            $this->assertStringNotContainsStringIgnoringCase('PDO', $response->body);
        }
    }

    public function testFailedSignInDoesNotCreateAnAuthenticatedSession(): void
    {
        $client = $this->client();
        $this->signIn($client, $this->data->username('nurse'), 'wrong-password');

        $this->assertSame(303, $client->get('index.php?page=inventory')->status);
    }

    public function testSignInWithoutCsrfTokenIsRejectedEvenWithValidCredentials(): void
    {
        $client = $this->client();
        $client->get('index.php?page=login');

        $response = $client->post('index.php?page=login', [
            'username' => $this->data->username('nurse'),
            'password' => self::PASSWORD,
        ]);

        $this->assertSame(400, $response->status);
        $this->assertStringContainsString('Your session has expired. Please try again.', $response->body);
        $this->assertSame(303, $client->get('index.php?page=inventory')->status, 'Not signed in.');
    }

    public function testSignInWithWrongCsrfTokenIsRejected(): void
    {
        $client = $this->client();
        $client->get('index.php?page=login');

        $response = $client->post('index.php?page=login', [
            'csrf_token' => str_repeat('0', 64),
            'username' => $this->data->username('nurse'),
            'password' => self::PASSWORD,
        ]);

        $this->assertSame(400, $response->status);
        $this->assertSame(303, $client->get('index.php?page=inventory')->status, 'Not signed in.');
    }

    public function testCsrfTokenFromAnotherSessionIsRejected(): void
    {
        $otherToken = $this->client()->get('index.php?page=login')->csrfToken();
        $client = $this->client();
        $client->get('index.php?page=login');

        $response = $client->post('index.php?page=login', [
            'csrf_token' => $otherToken,
            'username' => $this->data->username('nurse'),
            'password' => self::PASSWORD,
        ]);

        $this->assertSame(400, $response->status);
    }

    // ---- Identity comes from the session only -----------------------------

    public function testIdentityCannotBeChosenThroughSubmittedParameters(): void
    {
        $client = $this->client();
        $form = $client->get('index.php?page=login');
        $client->post('index.php?page=login', [
            'csrf_token' => $form->csrfToken(),
            'username' => $this->data->username('nurse'),
            'password' => self::PASSWORD,
            'user_id' => (string) $this->manager,
            'role' => ROLE_CLINICAL_ENGINEERING_MANAGER,
        ]);

        $inventory = $client->get(sprintf(
            'index.php?page=inventory&user_id=%d&role=%s&username=%s',
            $this->manager,
            ROLE_CLINICAL_ENGINEERING_MANAGER,
            $this->data->username('manager')
        ));

        $this->assertSame(200, $inventory->status);
        $this->assertStringContainsString('Fictional nurse', $inventory->body);
        $this->assertStringContainsString('Healthcare Professional', $inventory->body);
        $this->assertStringNotContainsString('Fictional manager', $inventory->body);
        $this->assertStringNotContainsString('Clinical Engineering Manager', $inventory->body);
    }

    public function testEnvironmentCannotBeSelectedThroughHttpParameters(): void
    {
        $client = $this->client();
        $form = $client->get('index.php?page=login&env=development&MEDASSET_ENV=development', ['MEDASSET_ENV: development']);

        // The test user exists only in medasset_test: success proves the
        // server kept using the test database.
        $response = $client->post('index.php?page=login&env=development&MEDASSET_ENV=development', [
            'csrf_token' => $form->csrfToken(),
            'username' => $this->data->username('nurse'),
            'password' => self::PASSWORD,
            'MEDASSET_ENV' => 'development',
        ], ['MEDASSET_ENV: development']);

        $this->assertSame(303, $response->status);
    }

    // ---- Sign-out ---------------------------------------------------------

    public function testSignOutWithoutCsrfTokenIsRejectedAndKeepsTheSession(): void
    {
        $client = $this->signedInClient();

        $response = $client->post('index.php?page=logout', []);

        $this->assertSame(400, $response->status);
        $this->assertSame(200, $client->get('index.php?page=inventory')->status, 'Still signed in.');
    }

    public function testSignOutWithGetIsNotAllowed(): void
    {
        $client = $this->signedInClient();

        $response = $client->get('index.php?page=logout');

        $this->assertSame(405, $response->status);
        $this->assertSame('POST', $response->header('Allow'));
        $this->assertSame(200, $client->get('index.php?page=inventory')->status, 'Still signed in.');
    }

    public function testSignOutInvalidatesTheSessionOnTheServer(): void
    {
        $client = $this->signedInClient();
        $oldSession = $client->cookie(self::SESSION_COOKIE);
        $token = $client->get('index.php?page=inventory')->csrfToken();

        $response = $client->post('index.php?page=logout', ['csrf_token' => $token]);

        $this->assertSame(303, $response->status);
        $this->assertSame('index.php?page=login', $response->header('Location'));
        $this->assertNull($client->cookie(self::SESSION_COOKIE), 'The session cookie is removed.');

        // Replaying the old session id must not give access.
        $replay = $this->client();
        $replay->setCookie(self::SESSION_COOKIE, $oldSession);
        $this->assertSame(303, $replay->get('index.php?page=inventory')->status);
    }

    // ---- Routes -----------------------------------------------------------

    public function testRoutesOutsideTheAllowlistReturnNotFound(): void
    {
        $client = $this->client();

        foreach (['index.php?page=../config/local', 'index.php?page=admin', 'index.php?page[]=inventory'] as $path) {
            $response = $client->get($path);
            $this->assertSame(404, $response->status, $path);
            $this->assertStringNotContainsString('password', strtolower($response->body), $path);
        }
    }

    // ---- Helpers ----------------------------------------------------------

    private function client(): HttpClient
    {
        return new HttpClient(self::$server->baseUrl);
    }

    private function signIn(HttpClient $client, string $username, string $password): HttpResponse
    {
        $form = $client->get('index.php?page=login');

        return $client->post('index.php?page=login', [
            'csrf_token' => $form->csrfToken(),
            'username' => $username,
            'password' => $password,
        ]);
    }

    private function signedInClient(): HttpClient
    {
        $client = $this->client();
        $response = $this->signIn($client, $this->data->username('nurse'), self::PASSWORD);
        $this->assertSame(303, $response->status, 'Sign-in failed: ' . self::$server->log());

        return $client;
    }

    private function sessionCookieHeader(HttpResponse $response): string
    {
        foreach ($response->headers('set-cookie') as $cookie) {
            if (str_starts_with($cookie, self::SESSION_COOKIE . '=')) {
                return $cookie;
            }
        }
        $this->fail('No session cookie was set.');
    }
}
