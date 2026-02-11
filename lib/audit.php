<?php

declare(strict_types=1);

function audit_log(string $action, string $entityType, ?int $entityId = null, array $payload = []): void
{
    if (!app_is_installed()) {
        return;
    }

    $actor = $_SESSION['user'] ?? null;
    $actorRole = is_array($actor) ? (string) ($actor['role'] ?? 'system') : 'system';
    $actorId = is_array($actor) ? (int) ($actor['id'] ?? 0) : null;

    $stmt = db()->prepare(
        'INSERT INTO audit_logs (actor_role, actor_id, action, entity_type, entity_id, payload, created_at)
         VALUES (:actor_role, :actor_id, :action, :entity_type, :entity_id, :payload, NOW())'
    );
    $stmt->execute([
        'actor_role' => $actorRole,
        'actor_id' => $actorId,
        'action' => $action,
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'payload' => $payload === [] ? null : json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
}

function purge_old_audit_logs(): void
{
    if (!app_is_installed()) {
        return;
    }

    $settings = app_settings();
    $retention = (int) ($settings['log_retention_days'] ?? 90);
    if ($retention < 1) {
        $retention = 90;
    }

    $cutoff = (new DateTimeImmutable('-' . $retention . ' days'))->format('Y-m-d H:i:s');
    $stmt = db()->prepare('DELETE FROM audit_logs WHERE created_at < :cutoff');
    $stmt->execute(['cutoff' => $cutoff]);
}
