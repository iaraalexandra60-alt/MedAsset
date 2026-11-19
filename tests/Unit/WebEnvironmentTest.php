<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function MedAsset\Web\current_environment;

/**
 * The web environment comes only from the server's MEDASSET_ENV variable,
 * limited to an allowlist.
 */
final class WebEnvironmentTest extends TestCase
{
    private string|false $original;

    protected function setUp(): void
    {
        $this->original = getenv('MEDASSET_ENV');
    }

    protected function tearDown(): void
    {
        putenv($this->original === false ? 'MEDASSET_ENV' : 'MEDASSET_ENV=' . $this->original);
    }

    public function testDefaultsToDevelopment(): void
    {
        putenv('MEDASSET_ENV');

        $this->assertSame('development', current_environment());
    }

    public function testAcceptsTheTestEnvironment(): void
    {
        putenv('MEDASSET_ENV=test');

        $this->assertSame('test', current_environment());
    }

    public static function unsupportedValues(): array
    {
        return ['production' => ['production'], 'path' => ['../test'], 'upper case' => ['TEST']];
    }

    #[DataProvider('unsupportedValues')]
    public function testRejectsValuesOutsideTheAllowlist(string $value): void
    {
        putenv("MEDASSET_ENV={$value}");

        $this->expectException(RuntimeException::class);
        current_environment();
    }
}
