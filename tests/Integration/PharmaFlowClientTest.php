<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use MedAsset\Integration\PharmaFlowFailure;
use MedAsset\Integration\PharmaFlowSettings;
use MedAsset\Tests\Support\ErrorLogCapture;
use MedAsset\Tests\Support\FakePharmaFlow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\Integration\fetch_equipment_demand;
use function MedAsset\Integration\pharmaflow_get_json;

use const MedAsset\Integration\PHARMAFLOW_MAX_RESPONSE_BYTES;

/**
 * PharmaFlow client over real HTTP against a SIMULATED PharmaFlow
 * (D026): key header, status codes, JSON checks, redirects, timeout,
 * unavailability and private logging. No database.
 */
final class PharmaFlowClientTest extends TestCase
{
    private static FakePharmaFlow $pharmaFlow;

    /** What the last fetch() wrote to the private log. */
    private string $logged = '';

    public static function setUpBeforeClass(): void
    {
        self::$pharmaFlow = new FakePharmaFlow();
    }

    public static function tearDownAfterClass(): void
    {
        self::$pharmaFlow->stop();
    }

    private function settings(string $key = FakePharmaFlow::KEY): PharmaFlowSettings
    {
        return new PharmaFlowSettings(self::$pharmaFlow->baseUrl(), $key, true);
    }

    /**
     * Fetches the demand; the private log of the call is kept in $logged.
     *
     * @return array<string, array{open_orders: int, urgent_orders: int}>|PharmaFlowFailure
     */
    private function fetch(PharmaFlowSettings|PharmaFlowFailure|null $settings = null): array|PharmaFlowFailure
    {
        $log = new ErrorLogCapture();
        try {
            return fetch_equipment_demand($settings ?? $this->settings(), 'infusion_pump');
        } finally {
            $this->logged = $log->stop();
        }
    }

    public function testValidResponseForSeveralDepartmentsInOneRequest(): void
    {
        self::$pharmaFlow->respondWithDemand(['ICU' => [3, 1], 'ED' => 1]);

        $this->assertSame([
            'ICU' => ['open_orders' => 3, 'urgent_orders' => 1],
            'ED' => ['open_orders' => 1, 'urgent_orders' => 0],
            'CARD' => ['open_orders' => 0, 'urgent_orders' => 0],
            'ONC' => ['open_orders' => 0, 'urgent_orders' => 0],
        ], $this->fetch(), 'Shared departments missing from the answer have zero orders.');

        $requests = self::$pharmaFlow->requests();
        $this->assertCount(1, $requests, 'One request for every department.');
        $this->assertSame('GET', $requests[0]['method']);
        $this->assertSame(FakePharmaFlow::BASE_PATH . '/equipment-demand', $requests[0]['path']);
        $this->assertSame(['type' => 'infusion_pump'], $requests[0]['query'], 'Only the type: every department in one answer.');
        $this->assertTrue($requests[0]['key_valid'], 'Key sent in the X-API-Key header.');
        $this->assertSame('', $this->logged, 'Nothing logged on success.');
    }

    public function testKeyIsNeverSentInTheUrl(): void
    {
        self::$pharmaFlow->respondWithDemand([]);
        $this->fetch();

        $this->assertStringNotContainsString(FakePharmaFlow::KEY, json_encode(self::$pharmaFlow->requests()));
        $this->assertStringNotContainsString(FakePharmaFlow::KEY, self::$pharmaFlow->log(), 'Not in the request log of the server.');
    }

    public function testInvalidKeyIsUnauthorized(): void
    {
        self::$pharmaFlow->respondWithDemand(['ICU' => 3]);

        $result = $this->fetch($this->settings('fictional-wrong-key-000000000000000000000000'));

        $this->assertSame(PharmaFlowFailure::Unauthorized, $result);
        $this->assertFalse(self::$pharmaFlow->requests()[0]['key_valid']);
    }

    public static function errorStatuses(): array
    {
        return [
            '400' => [400, PharmaFlowFailure::ErrorStatus],
            '403' => [403, PharmaFlowFailure::Unauthorized],
            '404' => [404, PharmaFlowFailure::ErrorStatus],
            '500' => [500, PharmaFlowFailure::ErrorStatus],
            '503' => [503, PharmaFlowFailure::ErrorStatus],
            '204 (not 200)' => [204, PharmaFlowFailure::ErrorStatus],
        ];
    }

    #[DataProvider('errorStatuses')]
    public function testHttpErrorStatusesAreFailures(int $status, PharmaFlowFailure $expected): void
    {
        self::$pharmaFlow->respond($status, '{"error":{"code":"x","message":"y"}}');

        $this->assertSame($expected, $this->fetch());
    }

    public function testRedirectIsNotFollowed(): void
    {
        $target = self::$pharmaFlow->baseUrl() . '/redirect-target';
        self::$pharmaFlow->respond(302, '', null, 0, $target);

        $this->assertSame(PharmaFlowFailure::ErrorStatus, $this->fetch());
        $this->assertCount(1, self::$pharmaFlow->requests(), 'The redirect target was not requested, so the key was not sent again.');
    }

    public static function invalidResponses(): array
    {
        return [
            'invalid JSON' => ['{"type": "infusion_pump", "departments": [', 'application/json'],
            'empty body' => ['', 'application/json'],
            'HTML page' => ['<html><body>Error</body></html>', 'text/html; charset=UTF-8'],
            'JSON with another content type' => [FakePharmaFlow::demandBody(['ICU' => 1]), 'text/plain'],
            'no content type' => [FakePharmaFlow::demandBody(['ICU' => 1]), null],
            'JSON list' => ['[1, 2, 3]', 'application/json'],
            'JSON text' => ['"ok"', 'application/json'],
            'required field missing' => ['{"type": "infusion_pump"}', 'application/json'],
            'open_orders missing' => ['{"type": "infusion_pump", "departments": [{"code": "ICU", "urgent_orders": 0}], "total_open_orders": 0}', 'application/json'],
            'old field "department" instead of "code"' => ['{"type": "infusion_pump", "departments": [{"department": "ICU", "open_orders": 1, "urgent_orders": 0}], "total_open_orders": 1}', 'application/json'],
            'more urgent than open orders' => [FakePharmaFlow::demandBody(['ICU' => [1, 2]]), 'application/json'],
            'wrong total' => ['{"type": "infusion_pump", "departments": [{"code": "ICU", "open_orders": 2, "urgent_orders": 0}], "total_open_orders": 3}', 'application/json'],
            'negative count' => [FakePharmaFlow::demandBody(['ICU' => -2]), 'application/json'],
            'count as text' => [FakePharmaFlow::demandBody(['ICU' => 'three']), 'application/json'],
            'decimal count' => ['{"type": "infusion_pump", "departments": [{"code": "ICU", "open_orders": 2.5, "urgent_orders": 0}], "total_open_orders": 2}', 'application/json'],
            'other equipment type' => [FakePharmaFlow::demandBody(['ICU' => 1], 'patient_monitor'), 'application/json'],
            'too deep' => [str_repeat('[', 20) . str_repeat(']', 20), 'application/json'],
        ];
    }

    #[DataProvider('invalidResponses')]
    public function testInvalidResponsesAreRejected(string $body, ?string $contentType): void
    {
        self::$pharmaFlow->respond(200, $body, $contentType);

        $this->assertSame(PharmaFlowFailure::InvalidResponse, $this->fetch());
    }

    public function testTooLargeResponseIsRejected(): void
    {
        $padding = str_repeat('x', PHARMAFLOW_MAX_RESPONSE_BYTES);
        self::$pharmaFlow->respond(200, '{"type": "infusion_pump", "departments": [], "total_open_orders": 0, "padding": "' . $padding . '"}');

        $this->assertSame(PharmaFlowFailure::InvalidResponse, $this->fetch());
    }

    public function testSlowResponseTimesOutAfterThreeSeconds(): void
    {
        // The simulated PharmaFlow waits 4 s; the client gives up at 3 s.
        self::$pharmaFlow->respond(200, FakePharmaFlow::demandBody(['ICU' => 1]), 'application/json', 4.0);

        $start = microtime(true);
        $result = $this->fetch();
        $elapsed = microtime(true) - $start;

        $this->assertSame(PharmaFlowFailure::Timeout, $result);
        $this->assertGreaterThanOrEqual(2.9, $elapsed);
        $this->assertLessThan(3.8, $elapsed, 'The client does not wait for the full answer.');

        // Let the simulated server finish the slow answer before the next test.
        usleep(1_200_000);
    }

    public function testShortTimeoutParameterIsHonoured(): void
    {
        self::$pharmaFlow->respond(200, FakePharmaFlow::demandBody([]), 'application/json', 1.5);

        $start = microtime(true);
        $result = pharmaflow_get_json($this->settings(), 'equipment-demand', ['type' => 'infusion_pump'], 0.5); // does not log

        $this->assertSame(PharmaFlowFailure::Timeout, $result);
        $this->assertLessThan(1.4, microtime(true) - $start);
        usleep(1_200_000);
    }

    public function testServerThatDoesNotAnswerIsUnreachable(): void
    {
        // A port with nothing listening.
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $settings = new PharmaFlowSettings('http://' . $address . '/pharmaflow/public/api/v1', FakePharmaFlow::KEY, true);

        $start = microtime(true);
        $result = $this->fetch($settings);

        $this->assertContains($result, [PharmaFlowFailure::Unreachable, PharmaFlowFailure::Timeout]);
        $this->assertLessThan(3.8, microtime(true) - $start);
    }

    public function testNotConfiguredMakesNoRequestAndLogsNothing(): void
    {
        self::$pharmaFlow->clearRequests();

        $result = $this->fetch(PharmaFlowFailure::NotConfigured);

        $this->assertSame(PharmaFlowFailure::NotConfigured, $result);
        $this->assertSame([], self::$pharmaFlow->requests());
        $this->assertSame('', $this->logged);
    }

    public function testFailuresAreLoggedWithoutKeyUrlOrResponse(): void
    {
        self::$pharmaFlow->respond(500, '{"error":{"code":"internal_error","message":"secret-detail-in-body"}}');
        $this->fetch();
        $log = $this->logged;
        self::$pharmaFlow->respond(200, 'not json at all');
        $this->fetch();
        $log .= $this->logged;

        $this->assertStringContainsString('MedAsset integration failure: service=pharmaflow operation=equipment-demand reason=error_status', $log);
        $this->assertStringContainsString('reason=invalid_response', $log);
        foreach ([FakePharmaFlow::KEY, '127.0.0.1', 'secret-detail-in-body', 'not json'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $log);
        }
    }
}
