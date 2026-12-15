<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use MedAsset\Api\ApiError;

use function MedAsset\Api\configured_api_keys;
use function MedAsset\Api\error_body;
use function MedAsset\Api\is_valid_api_key;
use function MedAsset\Api\transport_error;

use const MedAsset\Api\TEST_API_KEY_VARIABLE;

/**
 * API authentication rules (D023): accepted keys, constant-time
 * comparison, HTTPS in production and the error format. No server and no
 * database; all keys are fictional.
 */
final class ApiAuthTest extends TestCase
{
    private const KEY = 'fictional-unit-test-key-0123456789abcdef';

    protected function tearDown(): void
    {
        putenv(TEST_API_KEY_VARIABLE);
    }

    public function testConfiguredKeysKeepOnlyUsableValues(): void
    {
        $config = ['api' => ['keys' => [
            'pharmaflow' => self::KEY,
            'placeholder' => 'replace-with-a-random-key-of-at-least-32-characters',
            'short' => 'too-short-key',
            'not a string' => 12345678901234567890123456789012,
        ]]];

        $this->assertSame(['pharmaflow' => self::KEY], configured_api_keys($config, 'production'));
    }

    public function testNoApiSectionMeansNoKeys(): void
    {
        $this->assertSame([], configured_api_keys([], 'production'));
        $this->assertSame([], configured_api_keys(['api' => ['keys' => 'not-a-list']], 'development'));
    }

    public function testTestVariableIsUsedOnlyInTheTestEnvironment(): void
    {
        putenv(TEST_API_KEY_VARIABLE . '=' . self::KEY);

        $this->assertSame(['tests' => self::KEY], configured_api_keys([], 'test'));
        $this->assertSame([], configured_api_keys([], 'production'), 'Never in production.');
        $this->assertSame([], configured_api_keys([], 'development'));
    }

    public static function rejectedKeys(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'different last character' => [substr(self::KEY, 0, -1) . 'X'],
            'uppercase' => [strtoupper(self::KEY)],
            'prefix only' => [substr(self::KEY, 0, 20)],
            'with a space' => [self::KEY . ' '],
            'not a string' => [['key']],
        ];
    }

    #[DataProvider('rejectedKeys')]
    public function testRejectsAnyOtherValue(mixed $provided): void
    {
        $this->assertFalse(is_valid_api_key($provided, ['pharmaflow' => self::KEY]));
    }

    public function testAcceptsAnyConfiguredKey(): void
    {
        $keys = ['pharmaflow' => self::KEY, 'local' => 'another-fictional-key-0123456789abcdefgh'];

        $this->assertTrue(is_valid_api_key(self::KEY, $keys));
        $this->assertTrue(is_valid_api_key('another-fictional-key-0123456789abcdefgh', $keys));
        $this->assertFalse(is_valid_api_key(self::KEY, []), 'No configured key: nothing is accepted.');
    }

    public function testHttpsIsRequiredOnlyInProduction(): void
    {
        $this->assertSame(ApiError::HttpsRequired, transport_error('production', false));
        $this->assertNull(transport_error('production', true));
        $this->assertNull(transport_error('test', false));
        $this->assertNull(transport_error('development', false));
    }

    public function testErrorBodyHasOnlyCodeAndMessage(): void
    {
        foreach (ApiError::cases() as $error) {
            $body = error_body($error);
            $this->assertSame(['error'], array_keys($body));
            $this->assertSame(['code', 'message'], array_keys($body['error']));
            $this->assertSame($error->value, $body['error']['code']);
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', $body['error']['code']);
            $this->assertNotSame('', $body['error']['message']);
            $this->assertGreaterThanOrEqual(400, $error->status());
        }
    }
}
