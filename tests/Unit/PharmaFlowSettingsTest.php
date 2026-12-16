<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use MedAsset\Integration\PharmaFlowFailure;
use MedAsset\Integration\PharmaFlowSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\Integration\pharmaflow_settings;
use function MedAsset\Integration\pharmaflow_stream_options;
use function MedAsset\Integration\response_status_code;

use const MedAsset\Integration\TEST_PHARMAFLOW_KEY_VARIABLE;
use const MedAsset\Integration\TEST_PHARMAFLOW_URL_VARIABLE;

/**
 * PharmaFlow client settings and request options (D026): URL and key
 * only from the private configuration, HTTPS, no redirects, 3-second
 * timeout, key hidden. Fictional values only.
 */
final class PharmaFlowSettingsTest extends TestCase
{
    private const KEY = 'fictional-pharmaflow-unit-key-0e6b2d94a7c13f58';
    private const HTTPS_URL = 'https://pharmaflow.example/pharmaflow/public/api/v1';

    protected function tearDown(): void
    {
        putenv(TEST_PHARMAFLOW_URL_VARIABLE);
        putenv(TEST_PHARMAFLOW_KEY_VARIABLE);
    }

    private static function config(mixed $url, mixed $key): array
    {
        return ['pharmaflow' => ['base_url' => $url, 'api_key' => $key]];
    }

    public function testValidHttpsSettingsInProduction(): void
    {
        $settings = pharmaflow_settings(self::config(self::HTTPS_URL . '/', self::KEY), 'production');

        $this->assertInstanceOf(PharmaFlowSettings::class, $settings);
        $this->assertSame(self::HTTPS_URL, $settings->baseUrl, 'Trailing slash removed.');
        $this->assertSame(self::KEY, $settings->apiKey);
        $this->assertFalse($settings->isLocalTestServer);
    }

    public function testLocalHttpServerIsAcceptedOutsideProductionAndMarked(): void
    {
        $settings = pharmaflow_settings(self::config('http://127.0.0.1:8090/pharmaflow/public/api/v1', self::KEY), 'development');

        $this->assertInstanceOf(PharmaFlowSettings::class, $settings);
        $this->assertTrue($settings->isLocalTestServer);
    }

    public static function notConfigured(): array
    {
        return [
            'no section' => [[], 'production'],
            'section not an array' => [['pharmaflow' => 'x'], 'production'],
            'url missing' => [['pharmaflow' => ['api_key' => self::KEY]], 'production'],
            'key missing' => [['pharmaflow' => ['base_url' => self::HTTPS_URL]], 'production'],
            'placeholder key' => [self::config(self::HTTPS_URL, 'replace-with-the-key-given-by-pharmaflow'), 'production'],
            'short key' => [self::config(self::HTTPS_URL, 'short-key'), 'production'],
            'key with a space' => [self::config(self::HTTPS_URL, 'fictional key with spaces 0123456789abcdef'), 'production'],
            'key with a line break' => [self::config(self::HTTPS_URL, "fictional-key-0123456789abcdef\r\nX-Other: 1"), 'production'],
            'key not a string' => [self::config(self::HTTPS_URL, 12345), 'production'],
            'plain http in production' => [self::config('http://pharmaflow.example/api/v1', self::KEY), 'production'],
            'local http in production' => [self::config('http://127.0.0.1:8090/api/v1', self::KEY), 'production'],
            'plain http to another host in development' => [self::config('http://pharmaflow.example/api/v1', self::KEY), 'development'],
            'other scheme' => [self::config('ftp://pharmaflow.example/api/v1', self::KEY), 'development'],
            'credentials in the url' => [self::config('https://user:secret@pharmaflow.example/api/v1', self::KEY), 'production'],
            'query in the url' => [self::config(self::HTTPS_URL . '?key=x', self::KEY), 'production'],
            'fragment in the url' => [self::config(self::HTTPS_URL . '#x', self::KEY), 'production'],
            'not a url' => [self::config('pharmaflow', self::KEY), 'production'],
        ];
    }

    #[DataProvider('notConfigured')]
    public function testMissingOrInvalidSettingsAreNotConfigured(array $config, string $environment): void
    {
        $this->assertSame(PharmaFlowFailure::NotConfigured, pharmaflow_settings($config, $environment));
    }

    public function testTestVariablesAreUsedOnlyInTheTestEnvironment(): void
    {
        putenv(TEST_PHARMAFLOW_URL_VARIABLE . '=http://127.0.0.1:8091/api/v1');
        putenv(TEST_PHARMAFLOW_KEY_VARIABLE . '=' . self::KEY);

        $test = pharmaflow_settings([], 'test');
        $this->assertInstanceOf(PharmaFlowSettings::class, $test);
        $this->assertSame('http://127.0.0.1:8091/api/v1', $test->baseUrl);

        $this->assertSame(PharmaFlowFailure::NotConfigured, pharmaflow_settings([], 'development'));
        $this->assertSame(PharmaFlowFailure::NotConfigured, pharmaflow_settings([], 'production'));
    }

    public function testKeyAndUrlAreHiddenFromDebugOutput(): void
    {
        $settings = pharmaflow_settings(self::config(self::HTTPS_URL, self::KEY), 'production');

        $output = print_r($settings, true) . var_export((array) $settings->__debugInfo(), true);
        $this->assertStringNotContainsString(self::KEY, $output);
        $this->assertStringNotContainsString('pharmaflow.example', $output);
    }

    public function testRequestOptionsUseGetTheKeyHeaderTimeoutNoRedirectsAndCertificateChecks(): void
    {
        $options = pharmaflow_stream_options(self::KEY, 3.0);

        $this->assertSame('GET', $options['http']['method']);
        $this->assertStringContainsString("X-API-Key: " . self::KEY, $options['http']['header']);
        $this->assertSame(3.0, $options['http']['timeout']);
        $this->assertSame(0, $options['http']['follow_location']);
        $this->assertTrue($options['http']['ignore_errors']);
        $this->assertTrue($options['ssl']['verify_peer']);
        $this->assertTrue($options['ssl']['verify_peer_name']);
        $this->assertFalse($options['ssl']['allow_self_signed']);
    }

    public function testStatusLineParsing(): void
    {
        $this->assertSame(200, response_status_code(['HTTP/1.1 200 OK']));
        $this->assertSame(503, response_status_code(['HTTP/1.0 503 Service Unavailable']));
        $this->assertSame(204, response_status_code(['HTTP/2 204']));
        $this->assertNull(response_status_code([]));
        $this->assertNull(response_status_code(['garbage']));
    }

    public function testFailureMessagesContainNoTechnicalDetails(): void
    {
        foreach (PharmaFlowFailure::cases() as $failure) {
            $this->assertMatchesRegularExpression('/^[A-Z][A-Za-z0-9 .]+$/', $failure->message());
        }
    }
}
