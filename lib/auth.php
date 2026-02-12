<?php

declare(strict_types=1);

const ROLE_CONFIG = [
    'sportler' => ['table' => 'athletes'],
    'assistent' => ['table' => 'assistants'],
    'uebungsleiter' => ['table' => 'coaches'],
    'geschaeftsstelle' => ['table' => 'offices'],
];

function role_label(string $role): string
{
    switch ($role) {
        case 'sportler':
            return 'Sportler';
        case 'assistent':
            return 'Assistent';
        case 'uebungsleiter':
            return 'Uebungsleiter';
        case 'geschaeftsstelle':
            return 'Geschaeftsstelle';
        default:
            return $role;
    }
}

function role_config(string $role): ?array
{
    return ROLE_CONFIG[$role] ?? null;
}

function login_user(string $role, string $firstName, string $lastName, string $password): bool
{
    $config = role_config($role);
    if ($config === null) {
        return false;
    }

    $firstName = normalize_name($firstName);
    $lastName = normalize_name($lastName);
    if ($firstName === '' || $lastName === '') {
        return false;
    }

    $sql = sprintf('SELECT * FROM %s WHERE LOWER(first_name) = :first_name AND LOWER(last_name) = :last_name ORDER BY id', $config['table']);
    $stmt = db()->prepare($sql);
    $stmt->execute([
        'first_name' => $firstName,
        'last_name' => $lastName,
    ]);
    $users = $stmt->fetchAll();

    foreach ($users as $user) {
        if (!password_verify($password, (string) $user['password_hash'])) {
            continue;
        }

        $_SESSION['user'] = [
            'role' => $role,
            'id' => (int) $user['id'],
            'name' => trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')),
        ];

        return true;
    }

    return false;
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
}

function current_user(): ?array
{
    $session = $_SESSION['user'] ?? null;
    if (!is_array($session) || !isset($session['role'], $session['id'])) {
        return null;
    }

    $config = role_config((string) $session['role']);
    if ($config === null) {
        return null;
    }

    $stmt = db()->prepare(sprintf('SELECT * FROM %s WHERE id = :id LIMIT 1', $config['table']));
    $stmt->execute(['id' => (int) $session['id']]);
    $user = $stmt->fetch();
    if (!$user) {
        return null;
    }

    $user['role'] = $session['role'];
    return $user;
}

function require_login(array $roles = []): array
{
    $user = current_user();
    if ($user === null) {
        set_flash('error', 'Bitte zuerst anmelden.');
        redirect('index.php');
    }

    if ($roles !== [] && !in_array($user['role'], $roles, true)) {
        http_response_code(403);
        exit('Keine Berechtigung.');
    }

    return $user;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function user_must_change_password(array $user): bool
{
    $role = (string) ($user['role'] ?? '');
    if (!in_array($role, ['sportler', 'assistent', 'uebungsleiter'], true)) {
        return false;
    }

    return (int) ($user['must_change_password'] ?? 0) === 1;
}

function athlete_must_change_password(array $user): bool
{
    return $user['role'] === 'sportler' && user_must_change_password($user);
}
