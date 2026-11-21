<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function MedAsset\Web\apply_runtime_settings;
use function MedAsset\Web\assert_environment_config;
use function MedAsset\Web\current_environment;

/**
 * The web environment is chosen by the server only: the MEDASSET_ENV
 * variable, or the private file config/local.environment.php, limited to
 * an allowlist (decisions D013, D018).
 */
final class WebEnvironmentTest extends TestCase
{
    private string|false $originalEnvironment;
    private string|false $originalErrorLog;
    private ?string $root = null;

    protected function setUp(): void
    {
        $this->originalEnvironment = getenv('MEDASSET_ENV');
        $this->originalErrorLog = ini_get('error_log');
    }

    protected function tearDown(): void
    {
        putenv($this->originalEnvironment === false ? 'MEDASSET_ENV' : 'MEDASSET_ENV=' . $this->originalEnvironment);
        ini_set('error_log', $this->originalErrorLog === false ? '' : $this->originalErrorLog);
        if ($this->root !== null) {
            $this->removeDirectory($this->root);
        }
    }

    // ---- MEDASSET_ENV ---------------------------------------------------

    public function testDefaultsToDevelopment(): void
    {
        putenv('MEDASSET_ENV');

        $this->assertSame('development', current_environment());
    }

    public static function allowedValues(): array
    {
        return ['test' => ['test'], 'production' => ['production'], 'development' => ['development']];
    }

    #[DataProvider('allowedValues')]
    public function testAcceptsAllowedValues(string $value): void
    {
        putenv("MEDASSET_ENV={$value}");

        $this->assertSame($value, current_environment());
    }

    public static function unsupportedValues(): array
    {
        return ['staging' => ['staging'], 'path' => ['../test'], 'upper case' => ['TEST']];
    }

    #[DataProvider('unsupportedValues')]
    public function testRejectsValuesOutsideTheAllowlist(string $value): void
    {
        putenv("MEDASSET_ENV={$value}");

        $this->expectException(RuntimeException::class);
        current_environment();
    }

    // ---- Private environment file -----------------------------------------

    public function testPrivateFileSelectsTheEnvironmentWhenNoVariableIsSet(): void
    {
        putenv('MEDASSET_ENV');
        $root = $this->projectRoot(['config/local.environment.php' => "<?php return 'production';"]);

        $this->assertSame('production', current_environment($root));
    }

    public function testVariableTakesPrecedenceOverThePrivateFile(): void
    {
        putenv('MEDASSET_ENV=test');
        $root = $this->projectRoot(['config/local.environment.php' => "<?php return 'production';"]);

        $this->assertSame('test', current_environment($root));
    }

    public function testInvalidValueInThePrivateFileIsRejected(): void
    {
        putenv('MEDASSET_ENV');
        $root = $this->projectRoot(['config/local.environment.php' => "<?php return 'staging';"]);

        $this->expectException(RuntimeException::class);
        current_environment($root);
    }

    // ---- Configuration checks ------------------------------------------

    public function testLocalEnvironmentsRequireTheirOwnDatabase(): void
    {
        assert_environment_config('development', [], ['name' => 'medasset_dev']);
        assert_environment_config('test', [], ['name' => 'medasset_test']);
        $this->addToAssertionCount(2);

        $this->expectException(RuntimeException::class);
        assert_environment_config('development', [], ['name' => 'medasset_test']);
    }

    public function testProductionAcceptsADeclaredNonLocalDatabaseWithItsOwnSchema(): void
    {
        assert_environment_config(
            'production',
            ['environment' => 'production'],
            ['name' => 'feup_database', 'schema' => 'medasset']
        );

        $this->addToAssertionCount(1);
    }

    public static function invalidProductionConfigurations(): array
    {
        $valid = ['name' => 'feup_database', 'schema' => 'medasset'];

        return [
            'environment not declared' => [[], $valid],
            'other environment declared' => [['environment' => 'development'], $valid],
            'development database' => [['environment' => 'production'], ['name' => 'medasset_dev'] + $valid],
            'test database' => [['environment' => 'production'], ['name' => 'medasset_test'] + $valid],
            'no schema' => [['environment' => 'production'], ['name' => 'feup_database']],
            'public schema' => [['environment' => 'production'], ['schema' => 'public'] + $valid],
        ];
    }

    #[DataProvider('invalidProductionConfigurations')]
    public function testProductionRejectsInvalidConfigurations(array $config, array $db): void
    {
        $this->expectException(RuntimeException::class);
        assert_environment_config('production', $config, $db);
    }

    // ---- Private error log ----------------------------------------------

    public function testErrorLogFromTheConfigurationIsUsedWhenItsFolderIsWritable(): void
    {
        putenv('MEDASSET_ENV=production');
        $root = $this->projectRoot(['logs/.keep' => '']);
        $logFile = $root . '/logs/php-errors.log';
        file_put_contents($root . '/config/local.production.php', '<?php return ' . var_export([
            'environment' => 'production',
            'app' => ['error_log' => $logFile],
        ], true) . ';');

        $this->assertSame($logFile, apply_runtime_settings($root));
        $this->assertSame($logFile, ini_get('error_log'));
    }

    public function testErrorLogIsIgnoredWhenItsFolderDoesNotExist(): void
    {
        putenv('MEDASSET_ENV=production');
        $root = $this->projectRoot([]);
        file_put_contents($root . '/config/local.production.php', '<?php return ' . var_export([
            'environment' => 'production',
            'app' => ['error_log' => $root . '/missing/php-errors.log'],
        ], true) . ';');
        $before = ini_get('error_log');

        $this->assertNull(apply_runtime_settings($root));
        $this->assertSame($before, ini_get('error_log'));
    }

    // ---- Helpers ----------------------------------------------------------

    /** Creates a temporary project root with a config/ folder and the given files. */
    private function projectRoot(array $files): string
    {
        $this->root = sys_get_temp_dir() . '/medasset-env-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/config', 0700, true);
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname($this->root . '/' . $path))) {
                mkdir(dirname($this->root . '/' . $path), 0700, true);
            }
            file_put_contents($this->root . '/' . $path, $contents);
        }

        return $this->root;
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
