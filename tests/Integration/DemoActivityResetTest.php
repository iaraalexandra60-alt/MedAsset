<?php

declare(strict_types=1);

namespace MedAsset\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function MedAsset\Data\connect_database;
use function MedAsset\Data\create_external_fault_report;
use function MedAsset\Data\fetch_dashboard_figures;
use function MedAsset\Data\list_equipment_with_pending_status;
use function MedAsset\Data\load_database_config;
use function MedAsset\submit_fault_report;
use function MedAsset\Tests\Support\assert_test_database_config;
use function MedAsset\Tests\Support\open_test_database;
use function MedAsset\Tests\Support\test_database_row_counts;

use const MedAsset\Tests\Support\TEST_CONFIG_PATH;

require_once __DIR__ . '/../../database/setup/schema_setup.php';
require_once __DIR__ . '/../../database/setup/demo_data.php';
require_once __DIR__ . '/../../database/setup/demo_activity.php';

/**
 * Backup and reset of the demonstration activity (fault reports and work
 * orders) in one MedAsset schema, as used on the production server.
 *
 * Each test prepares a temporary schema with a random name in
 * medasset_test (accounts, equipment, an open demonstration fault and an
 * approved work order). The tables of "public" play the role of the
 * tables of other accounts: tearDown checks that their row counts did not
 * change and drops only the temporary schema.
 */
final class DemoActivityResetTest extends TestCase
{
    private const SCHEMA_PREFIX = 'medasset_reset_test_';

    private PDO $admin;
    private PDO $pdo;
    private string $schema;
    private ?string $backupFile = null;
    /** @var array<string, int> */
    private array $publicCountsBefore;

    protected function setUp(): void
    {
        $this->admin = open_test_database();
        $this->publicCountsBefore = test_database_row_counts($this->admin);
        $this->schema = self::SCHEMA_PREFIX . bin2hex(random_bytes(4));
        ensure_owned_schema($this->admin, $this->schema);
        ensure_schema($this->admin, $this->schema);

        $db = load_database_config(TEST_CONFIG_PATH);
        assert_test_database_config($db);
        $this->pdo = connect_database(['schema' => $this->schema] + $db);

        create_demo_accounts_and_equipment($this->pdo);
        create_demo_fault_once($this->pdo);
        $this->createApprovedWorkOrderOnEq0001();
    }

    protected function tearDown(): void
    {
        if ($this->backupFile !== null && is_file($this->backupFile)) {
            unlink($this->backupFile);
        }
        $cleanup = open_test_database();
        if (str_starts_with($this->schema, self::SCHEMA_PREFIX)) {
            $cleanup->exec('DROP SCHEMA IF EXISTS "' . $this->schema . '" CASCADE');
        }
        $this->assertSame($this->publicCountsBefore, test_database_row_counts($cleanup), 'The tables of "public" are never changed.');
    }

    public function testExportContainsOnlyActivityRowsWithoutAccountData(): void
    {
        $export = export_demo_activity($this->pdo, $this->schema);

        $this->assertSame(['fault_reports', 'work_orders', 'external_fault_reports'], array_keys($export));
        $this->assertSame([], $export['external_fault_reports'], 'No report came through the API.');
        $this->assertCount(2, $export['fault_reports']);
        $this->assertCount(2, $export['work_orders']);
        $this->assertSame(array_keys($export['fault_reports'][0]), DEMO_ACTIVITY_COLUMNS['fault_reports']);
        $this->assertSame(array_keys($export['work_orders'][0]), DEMO_ACTIVITY_COLUMNS['work_orders']);
        $this->assertSame('completed', $export['work_orders'][1]['state']);

        $json = json_encode($export);
        $this->assertStringNotContainsString('password', $json);
        $this->assertStringNotContainsString('$2y$', $json, 'No password hash.');
    }

    public function testResetAlsoEmptiesExternalReportsAndKeepsTheTechnicalAccount(): void
    {
        $created = create_external_fault_report($this->pdo, [
            'client' => 'tests', 'client_display_name' => 'Automated tests (external report)',
            'idempotency_key' => 'reset-test-key-0001', 'request_sha256' => str_repeat('a', 64),
            'equipment_code' => 'EQ-0007', 'department_code' => 'ICU', 'description' => 'Fictional external fault.',
            'reporter_id' => 'PF-test-1', 'reporter_name' => 'Fictional Nurse', 'reporter_role' => 'nurse',
        ]);
        $this->assertSame('created', $created['outcome']);
        $users = $this->pdo->query('SELECT id, username, role, password_hash FROM users ORDER BY id')->fetchAll();

        $export = export_demo_activity($this->pdo, $this->schema);
        $this->assertCount(1, $export['external_fault_reports'], 'The external record is in the backup.');
        $result = reset_demo_activity($this->pdo, $this->schema);

        $this->assertSame(3, $result['deleted_fault_reports']);
        $this->assertSame(1, $result['deleted_external_fault_reports']);
        $this->assertSame(6, $result['users'], 'Five demonstration accounts and the technical account are kept.');
        $this->assertSame($users, $this->pdo->query('SELECT id, username, role, password_hash FROM users ORDER BY id')->fetchAll());
        $this->assertSame(0, (int) $this->pdo->query('SELECT count(*) FROM external_fault_reports')->fetchColumn());
    }

    public function testBackupIsAPrivateNewFileThatIsNeverOverwritten(): void
    {
        $export = export_demo_activity($this->pdo, $this->schema);
        $this->backupFile = sys_get_temp_dir() . '/medasset-backup-' . bin2hex(random_bytes(4)) . '.jsonl';

        write_demo_activity_backup($export, $this->backupFile);

        $lines = file($this->backupFile, FILE_IGNORE_NEW_LINES);
        $this->assertCount(4, $lines);
        $first = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('fault_reports', $first['table']);
        $this->assertSame($export['fault_reports'][0]['description'], $first['description']);
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame('0600', substr(sprintf('%o', fileperms($this->backupFile)), -4));
        }

        try {
            write_demo_activity_backup([], $this->backupFile);
            $this->fail('An existing backup must not be overwritten.');
        } catch (RuntimeException) {
            $this->assertCount(4, file($this->backupFile), 'The existing backup is unchanged.');
        }
    }

    public function testResetEmptiesTheActivityAndKeepsAccountsPasswordsAndEquipment(): void
    {
        $users = $this->pdo->query('SELECT id, username, role, password_hash FROM users ORDER BY id')->fetchAll();
        $equipment = $this->pdo->query('SELECT * FROM equipment ORDER BY id')->fetchAll();
        $this->assertSame(1, fetch_dashboard_figures($this->pdo)['unavailable_equipment'], 'Precondition: EQ-0003 is pending.');

        $result = reset_demo_activity($this->pdo, $this->schema);

        $this->assertSame(
            ['deleted_fault_reports' => 2, 'deleted_work_orders' => 2, 'deleted_external_fault_reports' => 0, 'users' => 5, 'equipment' => count(DEMO_EQUIPMENT)],
            $result
        );
        $this->assertSame($users, $this->pdo->query('SELECT id, username, role, password_hash FROM users ORDER BY id')->fetchAll());
        $this->assertSame($equipment, $this->pdo->query('SELECT * FROM equipment ORDER BY id')->fetchAll());

        foreach (list_equipment_with_pending_status($this->pdo) as $item) {
            $this->assertFalse((bool) $item['has_pending_work_order'], $item['code'] . ' is Available.');
        }
        $figures = fetch_dashboard_figures($this->pdo);
        $this->assertSame(count(DEMO_EQUIPMENT), $figures['available_equipment']);
        $this->assertSame(0, $figures['unavailable_equipment']);
        $this->assertSame(0, $figures['open_work_orders']);
        $this->assertSame(0, $figures['ongoing_work_orders']);
        $this->assertNull($figures['mtta_seconds'], 'No assignment history.');
        $this->assertNull($figures['downtime_seconds'], 'No intervention history.');
        $this->assertSame(0, $figures['completed_work_orders']);
    }

    public function testIdentifiersRestartAndTheApplicationWorksAfterTheReset(): void
    {
        reset_demo_activity($this->pdo, $this->schema);

        $nurse = (int) $this->pdo->query("SELECT id FROM users WHERE username = 'demo.nurse'")->fetchColumn();
        $eq = (int) $this->pdo->query("SELECT id FROM equipment WHERE code = 'EQ-0002'")->fetchColumn();
        $submission = submit_fault_report($this->pdo, $nurse, $eq, 'First report after the reset.');

        $this->assertTrue($submission->isSuccessful());
        $this->assertSame([1, 1], array_map('intval', $this->pdo->query(
            'SELECT f.id, w.id FROM fault_reports f JOIN work_orders w ON w.fault_report_id = f.id'
        )->fetch(PDO::FETCH_NUM)));
    }

    public function testResetRefusesThePublicSchema(): void
    {
        $this->expectException(RuntimeException::class);
        reset_demo_activity($this->admin, 'public');
    }

    public function testResetRefusesAndChangesNothingWhenAnotherTableDependsOnTheActivity(): void
    {
        $this->pdo->exec('CREATE TABLE extra_notes (id integer PRIMARY KEY, work_order_id bigint REFERENCES work_orders (id))');

        $this->assertSame(
            [$this->schema . '.extra_notes (extra_notes_work_order_id_fkey)'],
            find_external_activity_references($this->pdo, $this->schema)
        );
        try {
            reset_demo_activity($this->pdo, $this->schema);
            $this->fail('A dependent table must stop the reset.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('No changes made', $exception->getMessage());
        }
        $this->assertSame(2, (int) $this->pdo->query('SELECT count(*) FROM work_orders')->fetchColumn());
    }

    /** Fault report on EQ-0001 whose work order is completed and approved. */
    private function createApprovedWorkOrderOnEq0001(): void
    {
        $id = fn (string $sql): int => (int) $this->pdo->query($sql)->fetchColumn();
        $submission = submit_fault_report(
            $this->pdo,
            $id("SELECT id FROM users WHERE username = 'demo.nurse'"),
            $id("SELECT id FROM equipment WHERE code = 'EQ-0001'"),
            'The pump stops during infusion.'
        );
        $this->assertTrue($submission->isSuccessful());

        $this->pdo->exec(
            "UPDATE work_orders SET state = 'completed',
                 assigned_technician_id = (SELECT id FROM users WHERE username = 'demo.technician1'),
                 assigned_by_manager_id = (SELECT id FROM users WHERE username = 'demo.manager1'),
                 assigned_at = now(), started_at = now(), corrective_actions = 'Replaced the pump motor.',
                 completed_at = now(),
                 approved_by_manager_id = (SELECT id FROM users WHERE username = 'demo.manager2'),
                 approved_at = now()
             WHERE fault_report_id = (SELECT max(id) FROM fault_reports)"
        );
    }
}
