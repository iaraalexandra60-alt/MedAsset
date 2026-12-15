<?php

/*
 * Fictional demonstration data, shared by the development and production
 * setup scripts. Existing rows are never changed, so repeated runs do not
 * duplicate data or reset passwords. Passwords are generated locally,
 * only their password_hash is stored in the database, and the plain
 * passwords go to a private file (never printed, never committed).
 */

declare(strict_types=1);

use function MedAsset\submit_fault_report;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

const DEMO_USERS = [
    ['demo.nurse', 'Ana Ferreira', ROLE_HEALTHCARE_PROFESSIONAL],
    ['demo.manager1', 'Rui Matos', ROLE_CLINICAL_ENGINEERING_MANAGER],
    ['demo.manager2', 'Marta Lopes', ROLE_CLINICAL_ENGINEERING_MANAGER],
    ['demo.technician1', 'Carlos Pinto', ROLE_MAINTENANCE_TECHNICIAN],
    ['demo.technician2', 'Sofia Reis', ROLE_MAINTENANCE_TECHNICIAN],
];

/**
 * Code, name, type, department code and location. EQ-0001 to EQ-0006 are
 * the Assignment 2 items; EQ-0007 to EQ-0011 are the infusion pumps added
 * for the integration with PharmaFlow (D022): six infusion pumps in total.
 */
const DEMO_EQUIPMENT = [
    ['EQ-0001', 'Infusion Pump', 'infusion_pump', 'ICU', 'ICU Room 3'],
    ['EQ-0002', 'Patient Monitor', 'patient_monitor', 'ICU', 'ICU Room 5'],
    ['EQ-0003', 'Defibrillator', 'defibrillator', 'ED', 'Resuscitation Bay 1'],
    ['EQ-0004', 'Ventilator', 'ventilator', 'ICU', 'ICU Room 1'],
    ['EQ-0005', 'Ultrasound Scanner', 'ultrasound_scanner', 'RAD', 'Ultrasound Room 2'],
    ['EQ-0006', 'ECG Machine', 'ecg_machine', 'CARD', 'Exam Room 4'],
    ['EQ-0007', 'Infusion Pump', 'infusion_pump', 'ICU', 'ICU Room 2'],
    ['EQ-0008', 'Infusion Pump', 'infusion_pump', 'CARD', 'Cardiac Care Unit Bay 2'],
    ['EQ-0009', 'Infusion Pump', 'infusion_pump', 'ED', 'Resuscitation Bay 2'],
    ['EQ-0010', 'Infusion Pump', 'infusion_pump', 'ONC', 'Day Treatment Unit Bay 1'],
    ['EQ-0011', 'Infusion Pump', 'infusion_pump', 'ONC', 'Day Treatment Unit Bay 2'],
];

const DEMO_FAULT = ['EQ-0003', 'demo.nurse', 'Fictional demonstration fault: the device fails its self-test.'];

/**
 * Checks that a private file can be written by appending to it or by
 * creating and removing a probe file. is_writable() is not used because
 * Windows marks some folders (for example, synchronized ones) as
 * read-only even though files can be created in them.
 */
function can_write_private_file(string $path): bool
{
    if (is_file($path)) {
        $handle = @fopen($path, 'ab');
        if ($handle === false) {
            return false;
        }
        fclose($handle);
        return true;
    }

    $probe = dirname($path) . '/local.write-probe-' . bin2hex(random_bytes(4));
    if (@file_put_contents($probe, '') === false) {
        return false;
    }
    unlink($probe);

    return true;
}

function generate_demo_password(int $length = 16): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $password = '';
    for ($i = 0; $i < $length; $i++) {
        $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }

    return $password;
}

/**
 * Creates the missing demonstration accounts and equipment. The caller
 * controls the transaction. Returns the new accounts with their plain
 * passwords (to be written to the private file only), the usernames that
 * already existed, and the number of new equipment items.
 *
 * @return array{created: list<array{0: string, 1: string, 2: string}>, kept: list<string>, new_equipment: int}
 */
function create_demo_accounts_and_equipment(PDO $pdo): array
{
    $created = [];
    $kept = [];
    $findUser = $pdo->prepare('SELECT 1 FROM users WHERE username = :username');
    $insertUser = $pdo->prepare(
        'INSERT INTO users (username, full_name, role, password_hash)
         VALUES (:username, :full_name, :role, :password_hash)'
    );
    foreach (DEMO_USERS as [$username, $fullName, $role]) {
        $findUser->execute(['username' => $username]);
        if ($findUser->fetchColumn() !== false) {
            $kept[] = $username;
            continue;
        }
        $password = generate_demo_password();
        $insertUser->execute([
            'username' => $username,
            'full_name' => $fullName,
            'role' => $role,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ]);
        $created[] = [$role, $username, $password];
    }

    return ['created' => $created, 'kept' => $kept, 'new_equipment' => create_missing_demo_equipment($pdo)];
}

/**
 * Creates the demonstration equipment items whose code does not exist yet
 * and returns how many were created. Existing items (matched by code) are
 * never changed, and no account, fault report or work order is created,
 * so it can be run again safely on a database that already has data.
 * The caller controls the transaction.
 */
function create_missing_demo_equipment(PDO $pdo): int
{
    $insertEquipment = $pdo->prepare(
        'INSERT INTO equipment (code, name, equipment_type, department_code, location)
         VALUES (:code, :name, :equipment_type, :department_code, :location)
         ON CONFLICT (code) DO NOTHING
         RETURNING code'
    );
    $newEquipment = 0;
    foreach (DEMO_EQUIPMENT as [$code, $name, $equipmentType, $departmentCode, $location]) {
        $insertEquipment->execute([
            'code' => $code,
            'name' => $name,
            'equipment_type' => $equipmentType,
            'department_code' => $departmentCode,
            'location' => $location,
        ]);
        $newEquipment += $insertEquipment->fetchColumn() !== false ? 1 : 0;
    }

    return $newEquipment;
}

/**
 * Appends the passwords of new accounts to the private credentials file.
 *
 * @param list<array{0: string, 1: string, 2: string}> $created
 */
function append_demo_credentials(string $path, array $created, string $environmentLabel): void
{
    if ($created === []) {
        return;
    }
    $lines = is_file($path)
        ? ''
        : "# MedAsset {$environmentLabel} demonstration accounts (fictional).\n"
          . "# Private file, excluded from Git. Do not commit or share.\n"
          . "# role | username | password\n";
    foreach ($created as [$role, $username, $password]) {
        $lines .= "{$role} | {$username} | {$password}\n";
    }
    if (file_put_contents($path, $lines, FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('Accounts were created, but the private credentials file could not be written.');
    }
}

/**
 * Creates one demonstration fault report, only if its equipment has no
 * report yet. Uses the normal submission operation (its own transaction).
 */
function create_demo_fault_once(PDO $pdo): string
{
    [$code, $username, $description] = DEMO_FAULT;
    $lookup = $pdo->prepare(
        'SELECT e.id AS equipment_id, u.id AS user_id,
                EXISTS (SELECT 1 FROM fault_reports f WHERE f.equipment_id = e.id) AS has_reports
         FROM equipment e, users u
         WHERE e.code = :code AND u.username = :username'
    );
    $lookup->execute(['code' => $code, 'username' => $username]);
    $target = $lookup->fetch();
    if ($target === false || $target['has_reports'] === true) {
        return "Demonstration fault report for {$code} already present: kept.";
    }

    $result = submit_fault_report($pdo, $target['user_id'], $target['equipment_id'], $description);

    return $result->isSuccessful()
        ? "Demonstration fault report created for {$code}."
        : "Demonstration fault report not created: {$result->error->message()}";
}

/**
 * Runs the demonstration data setup and prints a summary (no passwords).
 */
function run_demo_data_setup(PDO $pdo, string $credentialsPath, string $environmentLabel): void
{
    $pdo->beginTransaction();
    try {
        $summary = create_demo_accounts_and_equipment($pdo);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }

    foreach ($summary['kept'] as $username) {
        echo "Account {$username} already exists: kept, password unchanged." . PHP_EOL;
    }
    foreach ($summary['created'] as [, $username]) {
        echo "Account {$username} created." . PHP_EOL;
    }
    echo "Equipment created: {$summary['new_equipment']}; already present: "
        . (count(DEMO_EQUIPMENT) - $summary['new_equipment']) . '.' . PHP_EOL;

    append_demo_credentials($credentialsPath, $summary['created'], $environmentLabel);
    if ($summary['created'] !== []) {
        echo 'Passwords of new accounts written to ' . basename($credentialsPath) . ' (not displayed).' . PHP_EOL;
    }

    echo create_demo_fault_once($pdo) . PHP_EOL;
}
