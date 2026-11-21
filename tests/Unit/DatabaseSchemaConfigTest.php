<?php

declare(strict_types=1);

namespace MedAsset\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function MedAsset\Data\load_database_config;
use function MedAsset\Data\quote_schema_name;

/**
 * D019: the optional "db.schema" key is validated before it is placed in
 * SQL as an identifier. No connection is opened.
 */
final class DatabaseSchemaConfigTest extends TestCase
{
    private ?string $file = null;

    protected function tearDown(): void
    {
        if ($this->file !== null && is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testConfigurationWithoutSchemaIsStillAccepted(): void
    {
        $db = load_database_config($this->configFile([]));

        $this->assertArrayNotHasKey('schema', $db);
    }

    public function testValidSchemaIsKeptAndQuoted(): void
    {
        $db = load_database_config($this->configFile(['schema' => 'medasset']));

        $this->assertSame('medasset', $db['schema']);
        $this->assertSame('"medasset"', quote_schema_name($db['schema']));
    }

    public static function invalidSchemaNames(): array
    {
        return [
            'empty' => [''],
            'uppercase' => ['MedAsset'],
            'quote' => ['medasset"; DROP SCHEMA public; --'],
            'space' => ['med asset'],
            'starts with digit' => ['1medasset'],
            'reserved pg_ prefix' => ['pg_medasset'],
            'too long' => [str_repeat('a', 64)],
            'not a string' => [123],
        ];
    }

    #[DataProvider('invalidSchemaNames')]
    public function testInvalidSchemaIsRejected(mixed $schema): void
    {
        $this->expectException(RuntimeException::class);
        load_database_config($this->configFile(['schema' => $schema]));
    }

    private function configFile(array $extra): string
    {
        $this->file = sys_get_temp_dir() . '/medasset-db-' . bin2hex(random_bytes(4)) . '.php';
        $db = ['host' => 'localhost', 'port' => 5432, 'name' => 'example', 'user' => 'example', 'password' => 'example'] + $extra;
        file_put_contents($this->file, '<?php return ' . var_export(['db' => $db], true) . ';');

        return $this->file;
    }
}
