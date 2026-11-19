<?php

/*
 * Prepares the development database (medasset_dev) for local use.
 *
 * Usage (from the project root):
 *   php database/setup/setup_dev_database.php
 *
 * Steps, in order:
 *   1. Check that config/local.php targets medasset_dev with medasset_app
 *      before connecting, then confirm the effective connection identity.
 *   2. Ensure the schema (see schema_setup.php): apply it when no table
 *      exists, keep it when compatible, stop on any difference.
 *   3. Create the fictional demonstration accounts and equipment that
 *      are missing. Existing rows are never changed, so repeated runs do
 *      not duplicate data or reset passwords.
 *   4. Generate a random password for each new account, store only its
 *      password_hash in the database, and append the password to the
 *      private file config/local.demo-accounts.txt (ignored by Git).
 *   5. Create one demonstration fault report (so the inventory shows an
 *      unavailable item), only if that equipment has no report yet.
 *
 * Passwords are never printed.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/schema_setup.php';

use function MedAsset\Data\connect_database;
use function MedAsset\Data\load_database_config;
use function MedAsset\submit_fault_report;

use const MedAsset\ROLE_CLINICAL_ENGINEERING_MANAGER;
use const MedAsset\ROLE_HEALTHCARE_PROFESSIONAL;
use const MedAsset\ROLE_MAINTENANCE_TECHNICIAN;

const DEV_DATABASE_NAME = 'medasset_dev';
const DEV_DATABASE_USER = 'medasset_app';
const DEV_CONFIG_PATH = __DIR__ . '/../../config/local.php';
const CREDENTIALS_PATH = __DIR__ . '/../../config/local.demo-accounts.txt';

// Fictional demonstration data.
const DEMO_USERS = [
    ['demo.nurse', 'Ana Ferreira', ROLE_HEALTHCARE_PROFESSIONAL],
    ['demo.manager1', 'Rui Matos', ROLE_CLINICAL_ENGINEERING_MANAGER],
    ['demo.manager2', 'Marta Lopes', ROLE_CLINICAL_ENGINEERING_MANAGER],
    ['demo.technician1', 'Carlos Pinto', ROLE_MAINTENANCE_TECHNICIAN],
    ['demo.technician2', 'Sofia Reis', ROLE_MAINTENANCE_TECHNICIAN],
];

const DEMO_EQUIPMENT = [
    ['EQ-0001', 'Infusion Pump', 'Intensive Care Unit', 'ICU Room 3'],
    ['EQ-0002', 'Patient Monitor', 'Intensive Care Unit', 'ICU Room 5'],
    ['EQ-0003', 'Defibrillator', 'Emergency Department', 'Resuscitation Bay 1'],
    ['EQ-0004', 'Ventilator', 'Intensive Care Unit', 'ICU Room 1'],
    ['EQ-0005', 'Ultrasound Scanner', 'Radiology', 'Ultrasound Room 2'],
    ['EQ-0006', 'ECG Machine', 'Cardiology', 'Exam Room 4'],
];

const DEMO_FAULT = ['EQ-0003', 'demo.nurse', 'Fictional demonstration fault: the device fails its self-test.'];

/**
 * Checks that the private credentials file can be written by creating and
 * removing a probe file. is_writable() is not used because Windows marks
 * some folders (for example, synchronized ones) as read-only even though
 * files can be created in them.
 */
function can_write_credentials_file(): bool
{
    if (is_file(CREDENTIALS_PATH)) {
        $handle = @fopen(CREDENTIALS_PATH, 'ab');
        if ($handle === false) {
            return false;
        }
        fclose($handle);
        return true;
    }

    $probe = dirname(CREDENTIALS_PATH) . '/local.write-probe-' . bin2hex(random_bytes(4));
    if (@file_put_contents($probe, '') === false) {
        return false;
    }
    unlink($probe);

    return true;
}

function generate_password(int $length = 16): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $password = '';
    for ($i = 0; $i < $length; $i++) {
        $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }

    return $password;
}

try {
    // 1. Configuration and identity.
    $db = load_database_config(DEV_CONFIG_PATH);
    if ($db['name'] !== DEV_DATABASE_NAME || $db['user'] !== DEV_DATABASE_USER) {
        throw new RuntimeException('config/local.php does not target medasset_dev with medasset_app. No changes made.');
    }
    $pdo = connect_database($db);
    [$database, $user] = $pdo->query('SELECT current_database(), current_user')->fetch(PDO::FETCH_NUM);
    echo "Connected to {$database} as {$user}." . PHP_EOL;
    if ($database !== DEV_DATABASE_NAME || $user !== DEV_DATABASE_USER) {
        throw new RuntimeException('Effective connection identity is not the development environment. No changes made.');
    }

    if (!can_write_credentials_file()) {
        throw new RuntimeException('The private credentials file cannot be written. No changes made.');
    }

    // 2. Schema.
    echo ensure_schema($pdo) === 'applied'
        ? 'Schema applied.' . PHP_EOL
        : 'Schema already present and compatible. No schema changes.' . PHP_EOL;

    // 3 and 4. Accounts and equipment, in one transaction.
    $created = [];
    $pdo->beginTransaction();
    $findUser = $pdo->prepare('SELECT 1 FROM users WHERE username = :username');
    $insertUser = $pdo->prepare(
        'INSERT INTO users (username, full_name, role, password_hash)
         VALUES (:username, :full_name, :role, :password_hash)'
    );
    foreach (DEMO_USERS as [$username, $fullName, $role]) {
        $findUser->execute(['username' => $username]);
        if ($findUser->fetchColumn() !== false) {
            echo "Account {$username} already exists: kept, password unchanged." . PHP_EOL;
            continue;
        }
        $password = generate_password();
        $insertUser->execute([
            'username' => $username,
            'full_name' => $fullName,
            'role' => $role,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ]);
        $created[] = [$role, $username, $password];
        echo "Account {$username} created." . PHP_EOL;
    }

    $insertEquipment = $pdo->prepare(
        'INSERT INTO equipment (code, name, department, location)
         VALUES (:code, :name, :department, :location)
         ON CONFLICT (code) DO NOTHING
         RETURNING code'
    );
    $newEquipment = 0;
    foreach (DEMO_EQUIPMENT as [$code, $name, $department, $location]) {
        $insertEquipment->execute(compact('code', 'name', 'department', 'location'));
        $newEquipment += $insertEquipment->fetchColumn() !== false ? 1 : 0;
    }
    $pdo->commit();
    echo "Equipment created: {$newEquipment}; already present: " . (count(DEMO_EQUIPMENT) - $newEquipment) . '.' . PHP_EOL;

    // Credentials of the new accounts go to the private file only.
    if ($created !== []) {
        $isNewFile = !is_file(CREDENTIALS_PATH);
        $lines = $isNewFile
            ? "# MedAsset local demonstration accounts (fictional).\n"
              . "# Private file, excluded from Git. Do not commit or share.\n"
              . "# role | username | password\n"
            : '';
        foreach ($created as [$role, $username, $password]) {
            $lines .= "{$role} | {$username} | {$password}\n";
        }
        if (file_put_contents(CREDENTIALS_PATH, $lines, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('Accounts were created, but the private credentials file could not be written.');
        }
        echo 'Passwords of new accounts written to config/local.demo-accounts.txt (not displayed).' . PHP_EOL;
    }

    // 5. One demonstration fault report, created once.
    [$faultCode, $faultUser, $faultDescription] = DEMO_FAULT;
    $lookup = $pdo->prepare(
        'SELECT e.id AS equipment_id, u.id AS user_id,
                EXISTS (SELECT 1 FROM fault_reports f WHERE f.equipment_id = e.id) AS has_reports
         FROM equipment e, users u
         WHERE e.code = :code AND u.username = :username'
    );
    $lookup->execute(['code' => $faultCode, 'username' => $faultUser]);
    $target = $lookup->fetch();
    if ($target !== false && $target['has_reports'] === false) {
        $result = submit_fault_report($pdo, $target['user_id'], $target['equipment_id'], $faultDescription);
        echo $result->isSuccessful()
            ? "Demonstration fault report created for {$faultCode}." . PHP_EOL
            : "Demonstration fault report not created: {$result->error->message()}" . PHP_EOL;
    } else {
        echo "Demonstration fault report for {$faultCode} already present: kept." . PHP_EOL;
    }

    echo 'Development database ready.' . PHP_EOL;
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Setup stopped: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
