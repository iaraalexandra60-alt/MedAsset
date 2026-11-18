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
