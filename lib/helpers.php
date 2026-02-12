<?php

declare(strict_types=1);

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function request_is_post(): bool
{
    return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
}

function redirect(string $path): void
{
    header('Location: ' . $path);
    exit;
}

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function consume_flashes(): array
{
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($flashes) ? $flashes : [];
}

function csrf_token(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf_or_fail(): void
{
    $token = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals(csrf_token(), $token)) {
        http_response_code(400);
        exit('Ungültiges CSRF Token.');
    }
}

function old_input(string $key, string $default = ''): string
{
    if (!isset($_POST[$key])) {
        return $default;
    }
    return trim((string) $_POST[$key]);
}

function normalize_name(string $value): string
{
    $trimmed = trim($value);
    if (function_exists('mb_strtolower')) {
        return mb_strtolower($trimmed, 'UTF-8');
    }
    return strtolower($trimmed);
}

function generate_turn_id(int $length = 12): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $max = strlen($chars) - 1;
    $len = max(1, min(16, $length));
    $result = '';

    for ($i = 0; $i < $len; $i++) {
        $result .= $chars[random_int(0, $max)];
    }

    return $result;
}

function is_valid_turn_id(string $turnId): bool
{
    return (bool) preg_match('/^[A-Za-z0-9]{1,16}$/', $turnId);
}

function birthdate_password(string $birthdate): string
{
    $date = DateTimeImmutable::createFromFormat('Y-m-d', $birthdate);
    if (!$date) {
        return $birthdate;
    }
    return $date->format('dmY');
}

function calculate_age(string $birthdate): ?int
{
    $normalizedBirthdate = trim($birthdate);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $normalizedBirthdate);
    if (!$date) {
        $fallbackDate = date_create_immutable($normalizedBirthdate);
        if ($fallbackDate instanceof DateTimeImmutable) {
            $date = $fallbackDate->setTime(0, 0, 0);
        }
    }
    if (!$date) {
        return null;
    }

    $today = new DateTimeImmutable('today');
    return (int) $date->diff($today)->y;
}

function active_group_membership(PDO $pdo, int $athleteId, int $groupId): bool
{
    $stmt = $pdo->prepare(
        'SELECT id FROM athlete_group_memberships WHERE athlete_id = :athlete_id AND group_id = :group_id AND left_at IS NULL LIMIT 1'
    );
    $stmt->execute(['athlete_id' => $athleteId, 'group_id' => $groupId]);
    return (bool) $stmt->fetchColumn();
}

function ensure_unique_turn_id(PDO $pdo, string $table, string $column = 'turn_id'): string
{
    do {
        $candidate = generate_turn_id();
        $stmt = $pdo->prepare("SELECT id FROM {$table} WHERE {$column} = :value LIMIT 1");
        $stmt->execute(['value' => $candidate]);
    } while ($stmt->fetchColumn());

    return $candidate;
}

function app_url(string $path = ''): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $base = rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')), '/\\');
    if ($base === '.' || $base === '/') {
        $base = '';
    }

    return $scheme . '://' . $host . $base . '/' . ltrim($path, '/');
}

function allowed_group_ids_for_user(PDO $pdo, array $user): array
{
    $role = (string) ($user['role'] ?? '');
    if ($role === 'geschaeftsstelle') {
        $rows = $pdo->query('SELECT id FROM training_groups')->fetchAll();
        return array_map(static function (array $row): int {
            return (int) $row['id'];
        }, $rows);
    }

    if ($role === 'uebungsleiter') {
        $stmt = $pdo->prepare('SELECT group_id FROM group_coaches WHERE coach_id = :id');
        $stmt->execute(['id' => $user['id']]);
        $rows = $stmt->fetchAll();
        return array_map(static function (array $row): int {
            return (int) $row['group_id'];
        }, $rows);
    }

    if ($role === 'assistent') {
        $stmt = $pdo->prepare('SELECT group_id FROM group_assistants WHERE assistant_id = :id');
        $stmt->execute(['id' => $user['id']]);
        $rows = $stmt->fetchAll();
        return array_map(static function (array $row): int {
            return (int) $row['group_id'];
        }, $rows);
    }

    if ($role === 'sportler') {
        $stmt = $pdo->prepare('SELECT group_id FROM athlete_group_memberships WHERE athlete_id = :id AND left_at IS NULL');
        $stmt->execute(['id' => $user['id']]);
        $rows = $stmt->fetchAll();
        return array_map(static function (array $row): int {
            return (int) $row['group_id'];
        }, $rows);
    }

    return [];
}

function attach_athlete_to_group(PDO $pdo, int $athleteId, int $groupId): bool
{
    if (active_group_membership($pdo, $athleteId, $groupId)) {
        return false;
    }

    $stmt = $pdo->prepare(
        'INSERT INTO athlete_group_memberships (athlete_id, group_id, joined_at, left_at) VALUES (:athlete_id, :group_id, CURDATE(), NULL)'
    );
    $stmt->execute(['athlete_id' => $athleteId, 'group_id' => $groupId]);
    return true;
}

function purge_expired_invitations(): void
{
    if (!app_is_installed()) {
        return;
    }

    try {
        db()->exec('DELETE FROM invitations WHERE expires_at < NOW()');
    } catch (Throwable $e) {
        // Best effort cleanup.
    }
}

function ensure_training_groups_whatsapp_join_url_column(): void
{
    static $checked = false;
    if ($checked || !app_is_installed()) {
        return;
    }
    $checked = true;

    try {
        $pdo = db();
        $stmt = $pdo->query(
            "SELECT 1
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'training_groups'
               AND COLUMN_NAME = 'whatsapp_join_url'
             LIMIT 1"
        );
        if ($stmt->fetchColumn()) {
            return;
        }

        $pdo->exec('ALTER TABLE training_groups ADD COLUMN whatsapp_join_url VARCHAR(1024) NULL AFTER description');
    } catch (Throwable $e) {
        // Best effort schema sync.
    }
}
