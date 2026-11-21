<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function MedAsset\Web\application_base_path;

/**
 * The session cookie path is the application's own folder, derived from
 * the server's SCRIPT_NAME, so the cookie is not sent to other
 * applications on a shared host (decision D018).
 */
final class SessionPathTest extends TestCase
{
    private mixed $originalScriptName;

    protected function setUp(): void
    {
        $this->originalScriptName = $_SERVER['SCRIPT_NAME'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->originalScriptName === null) {
            unset($_SERVER['SCRIPT_NAME']);
        } else {
            $_SERVER['SCRIPT_NAME'] = $this->originalScriptName;
        }
    }

    public static function scriptNames(): array
    {
        return [
            'local document root' => ['/index.php', '/'],
            'user folder on a shared host' => ['/~user/medasset/index.php', '/~user/medasset/'],
            'subfolder' => ['/medasset/index.php', '/medasset/'],
        ];
    }

    #[DataProvider('scriptNames')]
    public function testPathIsTheFolderOfTheEntryPoint(string $scriptName, string $expected): void
    {
        $_SERVER['SCRIPT_NAME'] = $scriptName;

        $this->assertSame($expected, application_base_path());
    }

    public function testMissingScriptNameFallsBackToTheRoot(): void
    {
        unset($_SERVER['SCRIPT_NAME']);

        $this->assertSame('/', application_base_path());
    }
}
