<?php

declare(strict_types=1);

namespace MedAsset\Tests\Http;

use MedAsset\Tests\Support\HttpClient;
use MedAsset\Tests\Support\HttpServer;
use PHPUnit\Framework\TestCase;

/**
 * An unexpected technical failure during a web request (SPEC.md section
 * 9.2, ARCHITECTURE.md section 8): the user gets a generic error page and
 * the private server log gets one safe line.
 *
 * The server is started with an unsupported MEDASSET_ENV value, so the
 * first request that needs the database fails before any connection is
 * opened. No database is used by this test.
 */
final class TechnicalFailureHttpTest extends TestCase
{
    public function testUnexpectedFailureShowsGenericPageAndLogsSafely(): void
    {
        $server = new HttpServer('unsupported-environment');
        try {
            $response = (new HttpClient($server->baseUrl))->get('index.php?page=inventory');
            $log = $server->log();
        } finally {
            $server->stop();
        }

        $this->assertSame(500, $response->status);
        $this->assertStringContainsString('Something went wrong', $response->body);
        $this->assertStringContainsString('The request could not be completed. Please try again later.', $response->body);
        foreach (['RuntimeException', 'MEDASSET_ENV', 'environment.php', 'Stack trace'] as $internal) {
            $this->assertStringNotContainsString($internal, $response->body, 'No internal details in the response.');
        }

        $this->assertMatchesRegularExpression(
            '#MedAsset technical failure: operation=web request exception=RuntimeException at src/web/environment\.php:\d+#',
            $log
        );
        $this->assertStringNotContainsString('Unsupported MEDASSET_ENV value', $log, 'No exception message in the log.');
    }
}
