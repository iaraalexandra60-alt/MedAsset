<?php

declare(strict_types=1);

namespace MedAsset\Tests\Support;

use RuntimeException;

/**
 * Runs the application with PHP's built-in web server for HTTP tests.
 *
 * The document root is public/ and the environment is fixed to "test"
 * through the MEDASSET_ENV variable of the server process, so every
 * request uses medasset_test. Requests cannot change it.
 */
final class HttpServer
{
    private const START_TIMEOUT_SECONDS = 10.0;

    /** @var resource|null */
    private $process = null;
    private string $logFile;
    public readonly string $baseUrl;

    /**
     * @param string $environment Value of MEDASSET_ENV for the server process.
     *                            Always "test" except in the test that checks
     *                            how an unsupported value is handled.
     * @param string $documentRoot Web root: "public" (the project's public
     *                             folder) or an absolute path used to simulate
     *                             a server installation in a subfolder.
     * @param array<string, string> $variables Extra environment variables for
     *                             the server process (for example the
     *                             fictional API key of the tests).
     * @param string|null $router Optional router script of the built-in
     *                             server (used by the simulated PharmaFlow).
     */
    public function __construct(string $environment = 'test', string $documentRoot = 'public', array $variables = [], ?string $router = null)
    {
        $port = self::findFreePort();
        $this->baseUrl = "http://127.0.0.1:{$port}";
        $this->logFile = tempnam(sys_get_temp_dir(), 'medasset-http-');

        $environment = ['MEDASSET_ENV' => $environment] + $variables + getenv();

        $process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $documentRoot, ...($router === null ? [] : [$router])],
            [0 => ['pipe', 'r'], 1 => ['file', $this->logFile, 'a'], 2 => ['file', $this->logFile, 'a']],
            $pipes,
            dirname(__DIR__, 2),
            $environment,
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the PHP built-in server.');
        }
        fclose($pipes[0]);
        $this->process = $process;

        $this->waitUntilAccepting($port);
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }
    }

    /** Server output (request log and PHP errors), for diagnosing failures. */
    public function log(): string
    {
        return is_file($this->logFile) ? (string) file_get_contents($this->logFile) : '';
    }

    private static function findFreePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) {
            throw new RuntimeException("No free port: {$errorMessage}");
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($address, strrpos($address, ':') + 1);
    }

    private function waitUntilAccepting(int $port): void
    {
        $deadline = microtime(true) + self::START_TIMEOUT_SECONDS;
        while (microtime(true) < $deadline) {
            $connection = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.2);
            if ($connection !== false) {
                fclose($connection);
                return;
            }
            if (!proc_get_status($this->process)['running']) {
                throw new RuntimeException('The PHP built-in server exited: ' . $this->log());
            }
            usleep(50_000);
        }

        $this->stop();
        throw new RuntimeException('Timed out waiting for the PHP built-in server.');
    }
}
