<?php

declare(strict_types=1);

const LOGIN_WINDOW_MINUTES = 10;
const LOGIN_LOCK_MINUTES = 15;
const LOGIN_IDENTITY_MAX_ATTEMPTS = 5;
const LOGIN_IP_MAX_ATTEMPTS = 20;

function login_client_ip(): string
{
    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    return $ip !== '' ? $ip : 'unknown';
}

function login_key_identity(string $role, string $firstName, string $lastName, string $ip): string
{
    return hash('sha256', 'identity|' . $role . '|' . normalize_name($firstName) . '|' . normalize_name($lastName) . '|' . $ip);
}

function login_key_ip(string $ip): string
{
    return hash('sha256', 'ip|' . $ip);
}

function login_guard_status(PDO $pdo, string $role, string $firstName, string $lastName, string $ip): array
{
    $keys = [
        login_key_identity($role, $firstName, $lastName, $ip),
        login_key_ip($ip),
    ];

    try {
        $stmt = $pdo->prepare('SELECT throttle_key, locked_until FROM login_throttles WHERE throttle_key IN (?, ?)');
        $stmt->execute($keys);
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        return [
            'blocked' => false,
            'blocked_until' => null,
        ];
    }

    $blockedUntil = null;
    $nowTs = time();
    foreach ($rows as $row) {
        if (!isset($row['locked_until']) || $row['locked_until'] === null) {
            continue;
        }
        $lockedTs = strtotime((string) $row['locked_until']);
        if ($lockedTs !== false && $lockedTs > $nowTs) {
            if ($blockedUntil === null || $lockedTs > strtotime($blockedUntil)) {
                $blockedUntil = date('Y-m-d H:i:s', $lockedTs);
            }
        }
    }

    return [
        'blocked' => $blockedUntil !== null,
        'blocked_until' => $blockedUntil,
    ];
}

function login_guard_register_failure(PDO $pdo, string $role, string $firstName, string $lastName, string $ip): void
{
    $entries = [
        [
            'throttle_key' => login_key_identity($role, $firstName, $lastName, $ip),
            'scope' => 'identity',
            'role' => $role,
            'first_name_norm' => normalize_name($firstName),
            'last_name_norm' => normalize_name($lastName),
            'ip_address' => $ip,
            'max_attempts' => LOGIN_IDENTITY_MAX_ATTEMPTS,
        ],
        [
            'throttle_key' => login_key_ip($ip),
            'scope' => 'ip',
            'role' => null,
            'first_name_norm' => null,
            'last_name_norm' => null,
            'ip_address' => $ip,
            'max_attempts' => LOGIN_IP_MAX_ATTEMPTS,
        ],
    ];

    try {
        foreach ($entries as $entry) {
            login_guard_upsert_failure($pdo, $entry);
        }
    } catch (Throwable $e) {
        // Bei DB-Problemen keine harte Login-Fehlfunktion erzeugen.
    }
}

function login_guard_upsert_failure(PDO $pdo, array $entry): void
{
    $nowTs = time();
    $windowStartLimitTs = $nowTs - (LOGIN_WINDOW_MINUTES * 60);
    $now = date('Y-m-d H:i:s', $nowTs);

    $select = $pdo->prepare('SELECT failed_count, window_started_at FROM login_throttles WHERE throttle_key = :throttle_key LIMIT 1');
    $select->execute(['throttle_key' => $entry['throttle_key']]);
    $row = $select->fetch();

    if (!$row) {
        $insert = $pdo->prepare(
            'INSERT INTO login_throttles
            (throttle_key, scope, role, first_name_norm, last_name_norm, ip_address, failed_count, window_started_at, locked_until, last_failed_at, updated_at)
            VALUES
            (:throttle_key, :scope, :role, :first_name_norm, :last_name_norm, :ip_address, 1, :window_started_at, NULL, :last_failed_at, :updated_at)'
        );
        $insert->execute([
            'throttle_key' => $entry['throttle_key'],
            'scope' => $entry['scope'],
            'role' => $entry['role'],
            'first_name_norm' => $entry['first_name_norm'],
            'last_name_norm' => $entry['last_name_norm'],
            'ip_address' => $entry['ip_address'],
            'window_started_at' => $now,
            'last_failed_at' => $now,
            'updated_at' => $now,
        ]);
        return;
    }

    $windowStartedTs = strtotime((string) $row['window_started_at']);
    if ($windowStartedTs === false || $windowStartedTs < $windowStartLimitTs) {
        $failedCount = 1;
        $windowStartedAt = $now;
    } else {
        $failedCount = (int) $row['failed_count'] + 1;
        $windowStartedAt = (string) $row['window_started_at'];
    }

    $lockedUntil = null;
    if ($failedCount >= (int) $entry['max_attempts']) {
        $lockedUntil = date('Y-m-d H:i:s', $nowTs + (LOGIN_LOCK_MINUTES * 60));
    }

    $update = $pdo->prepare(
        'UPDATE login_throttles
         SET scope = :scope,
             role = :role,
             first_name_norm = :first_name_norm,
             last_name_norm = :last_name_norm,
             ip_address = :ip_address,
             failed_count = :failed_count,
             window_started_at = :window_started_at,
             locked_until = :locked_until,
             last_failed_at = :last_failed_at,
             updated_at = :updated_at
         WHERE throttle_key = :throttle_key'
    );
    $update->execute([
        'throttle_key' => $entry['throttle_key'],
        'scope' => $entry['scope'],
        'role' => $entry['role'],
        'first_name_norm' => $entry['first_name_norm'],
        'last_name_norm' => $entry['last_name_norm'],
        'ip_address' => $entry['ip_address'],
        'failed_count' => $failedCount,
        'window_started_at' => $windowStartedAt,
        'locked_until' => $lockedUntil,
        'last_failed_at' => $now,
        'updated_at' => $now,
    ]);
}

function login_guard_clear_identity(PDO $pdo, string $role, string $firstName, string $lastName, string $ip): void
{
    try {
        $key = login_key_identity($role, $firstName, $lastName, $ip);
        $stmt = $pdo->prepare('DELETE FROM login_throttles WHERE throttle_key = :throttle_key');
        $stmt->execute(['throttle_key' => $key]);
    } catch (Throwable $e) {
        // Ignorieren, um erfolgreichen Login nicht zu blockieren.
    }
}

function login_guard_cleanup(PDO $pdo): void
{
    try {
        $cutoff = date('Y-m-d H:i:s', time() - (7 * 24 * 60 * 60));
        $stmt = $pdo->prepare('DELETE FROM login_throttles WHERE updated_at < :cutoff');
        $stmt->execute(['cutoff' => $cutoff]);
    } catch (Throwable $e) {
        // Best effort cleanup.
    }
}
