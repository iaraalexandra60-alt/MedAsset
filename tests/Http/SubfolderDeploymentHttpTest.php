<?php

declare(strict_types=1);

namespace MedAsset\Tests\Http;

use MedAsset\Tests\Support\HttpClient;
use MedAsset\Tests\Support\HttpServer;
use MedAsset\Tests\Support\TestData;
use PHPUnit\Framework\TestCase;

use function MedAsset\Tests\Support\open_test_database;

use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;

/**
 * Simulates the server layout (decision D018): only index.php and assets/
 * in a public subfolder ("medasset/"), with app_root.php pointing to the
 * private application folder (here, the project). The environment stays
 * "test", so only medasset_test is used.
 */
final class SubfolderDeploymentHttpTest extends TestCase
{
    private const PASSWORD = 'Fictional-test-password-4';

    private ?string $webRoot = null;
    private ?HttpServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        if ($this->webRoot !== null) {
            $this->removeDirectory($this->webRoot);
        }
    }

    public function testApplicationWorksInASubfolderWithACookieLimitedToIt(): void
    {
        $data = new TestData(open_test_database());
        try {
            $data->createUser(ROLE_HEALTHCARE_PROFESSIONAL, 'nurse', self::PASSWORD);
            $this->startServer(var_export(dirname(__DIR__, 2), true));
            $client = new HttpClient($this->server->baseUrl);

            $form = $client->get('medasset/index.php?page=login');
            $this->assertSame(200, $form->status, $this->server->log());
            $this->assertMatchesRegularExpression('#MEDASSET_SESSION=[^;]+;.*path=/medasset/#i', $this->sessionCookie($form->headers('set-cookie')));
            $this->assertSame(200, $client->get('medasset/assets/app.css')->status);

            $signIn = $client->post('medasset/index.php?page=login', [
                'csrf_token' => $form->csrfToken(),
                'username' => $data->username('nurse'),
                'password' => self::PASSWORD,
            ]);
            $this->assertSame(303, $signIn->status);
            $this->assertSame('index.php?page=inventory', $signIn->header('Location'), 'Relative redirect stays in the subfolder.');
            $this->assertMatchesRegularExpression('#path=/medasset/#i', $this->sessionCookie($signIn->headers('set-cookie')));

            $inventory = $client->get('medasset/index.php?page=inventory');
            $this->assertSame(200, $inventory->status);
            $this->assertStringContainsString('Fictional nurse', $inventory->body);
        } finally {
            $data->cleanup();
        }
    }

    public function testMissingPrivateFolderShowsAGenericPage(): void
    {
        $this->startServer(var_export(sys_get_temp_dir() . '/medasset-missing-app-' . bin2hex(random_bytes(4)), true));

        $response = (new HttpClient($this->server->baseUrl))->get('medasset/index.php?page=login');

        $this->assertSame(500, $response->status);
        $this->assertStringContainsString('The application is not available. Please try again later.', $response->body);
        $this->assertStringNotContainsString('medasset-missing-app', $response->body, 'No path in the response.');
        $this->assertStringContainsString('MedAsset technical failure: operation=bootstrap application folder not found', $this->server->log());
    }

    /** Creates <temp>/medasset/{index.php, app_root.php, assets/} and starts the server there. */
    private function startServer(string $appRootExpression): void
    {
        $this->webRoot = sys_get_temp_dir() . '/medasset-web-' . bin2hex(random_bytes(4));
        $publicFolder = $this->webRoot . '/medasset';
        mkdir($publicFolder . '/assets', 0700, true);
        $projectPublic = dirname(__DIR__, 2) . '/public';
        copy($projectPublic . '/index.php', $publicFolder . '/index.php');
        copy($projectPublic . '/assets/app.css', $publicFolder . '/assets/app.css');
        file_put_contents($publicFolder . '/app_root.php', "<?php\nreturn {$appRootExpression};\n");

        $this->server = new HttpServer('test', $this->webRoot);
    }

    private function sessionCookie(array $setCookies): string
    {
        foreach ($setCookies as $cookie) {
            if (str_starts_with($cookie, 'MEDASSET_SESSION=')) {
                return $cookie;
            }
        }
        $this->fail('No session cookie was set.');
    }

    private function removeDirectory(string $directory): void
    {
        foreach (array_diff((array) scandir($directory), ['.', '..']) as $entry) {
            $path = $directory . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($directory);
    }
}
