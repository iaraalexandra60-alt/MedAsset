<?php

/*
 * User queries.
 */

declare(strict_types=1);

namespace MedAsset\Data;

use PDO;

/**
 * Returns the role stored for the user, or null if the user does not exist.
 */
function find_user_role(PDO $pdo, int $userId): ?string
{
    $statement = $pdo->prepare('SELECT role FROM users WHERE id = :id');
    $statement->execute(['id' => $userId]);
    $role = $statement->fetchColumn();

    return $role === false ? null : $role;
}

/**
 * Returns the data needed to verify a sign-in, or null if the username
 * does not exist.
 *
 * @return array{id: int, password_hash: string, full_name: string, role: string}|null
 */
function find_user_for_sign_in(PDO $pdo, string $username): ?array
{
    $statement = $pdo->prepare('SELECT id, password_hash, full_name, role FROM users WHERE username = :username');
    $statement->execute(['username' => $username]);
    $user = $statement->fetch();

    return $user === false ? null : $user;
}

/**
 * Returns the public data of a user, or null if the user does not exist.
 *
 * @return array{id: int, username: string, full_name: string, role: string}|null
 */
function find_user_by_id(PDO $pdo, int $userId): ?array
{
    $statement = $pdo->prepare('SELECT id, username, full_name, role FROM users WHERE id = :id');
    $statement->execute(['id' => $userId]);
    $user = $statement->fetch();

    return $user === false ? null : $user;
}

/**
 * Users who can be assigned to work orders (SPEC.md section 8.2:
 * only Maintenance Technicians), ordered by name.
 *
 * @return list<array{id: int, full_name: string}>
 */
function list_users_with_role(PDO $pdo, string $role): array
{
    $statement = $pdo->prepare('SELECT id, full_name FROM users WHERE role = :role ORDER BY full_name, id');
    $statement->execute(['role' => $role]);

    return $statement->fetchAll();
}
