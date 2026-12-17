<?php

/*
 * Authentication (SPEC.md section 8.1, ARCHITECTURE.md section 6).
 */

declare(strict_types=1);

namespace MedAsset;

use PDO;

use function MedAsset\Data\find_user_for_sign_in;

/**
 * Verifies a username and password against the stored password hash.
 *
 * Returns the user (id, full_name, role) or null. Unknown usernames and
 * wrong passwords are indistinguishable to the caller; an unknown
 * username still runs password_verify() against a throwaway hash so
 * both cases take similar time.
 *
 * @return array{id: int, full_name: string, role: string}|null
 */
function authenticate_user(PDO $pdo, string $username, #[\SensitiveParameter] string $password): ?array
{
    static $throwawayHash = null;

    $user = find_user_for_sign_in($pdo, $username);
    if ($user === null) {
        $throwawayHash ??= password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
        password_verify($password, $throwawayHash);
        return null;
    }

    if (!password_verify($password, $user['password_hash'])) {
        return null;
    }
    // Technical accounts of API clients never sign in (D028), even if
    // their stored value ever matched a password.
    if ($user['role'] === ROLE_EXTERNAL_SYSTEM) {
        return null;
    }

    return ['id' => $user['id'], 'full_name' => $user['full_name'], 'role' => $user['role']];
}
