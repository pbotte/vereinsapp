<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login(['geschaeftsstelle']);
$pdo = db();
$errors = [];

if (request_is_post()) {
    verify_csrf_or_fail();
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'purge') {
            purge_old_audit_logs();
            set_flash('success', 'Protokollbereinigung ausgefuehrt.');
            redirect('logs.php');
        }
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}

$actorFilter = trim((string) ($_GET['actor_role'] ?? ''));
$days = (int) ($_GET['days'] ?? 30);
if ($days < 1) {
    $days = 30;
}
if ($days > 365) {
    $days = 365;
}

$cutoff = (new DateTimeImmutable('-' . $days . ' days'))->format('Y-m-d H:i:s');

$sql = 'SELECT id, actor_role, actor_id, action, entity_type, entity_id, payload, created_at
        FROM audit_logs
        WHERE created_at >= :cutoff';
if ($actorFilter !== '') {
    $sql .= ' AND actor_role = :actor_role';
}
$sql .= ' ORDER BY created_at DESC LIMIT 500';

$stmt = $pdo->prepare($sql);
$stmt->bindValue(':cutoff', $cutoff, PDO::PARAM_STR);
if ($actorFilter !== '') {
    $stmt->bindValue(':actor_role', $actorFilter, PDO::PARAM_STR);
}
$stmt->execute();
$logs = $stmt->fetchAll();

$roleValues = $pdo->query('SELECT DISTINCT actor_role FROM audit_logs ORDER BY actor_role')->fetchAll();
$settings = app_settings();
$retention = (int) ($settings['log_retention_days'] ?? 90);

render_header('Protokoll', $user);
?>
<?php foreach ($errors as $error): ?>
    <div class="flash flash-error"><?php echo e($error); ?></div>
<?php endforeach; ?>

<div class="form-card">
    <h2>Audit-Log</h2>
    <p class="muted">Automatische Bereinigung nach <?php echo e((string) $retention); ?> Tagen. Anzeige ist auf max. 500 Eintraege begrenzt.</p>

    <form method="get" class="inline-form">
        <label for="days">Zeitraum (Tage)</label>
        <input id="days" name="days" type="number" min="1" max="365" value="<?php echo e((string) $days); ?>">

        <label for="actor_role">Rolle</label>
        <select id="actor_role" name="actor_role">
            <option value="">Alle</option>
            <?php foreach ($roleValues as $r): ?>
                <?php $value = (string) $r['actor_role']; ?>
                <option value="<?php echo e($value); ?>" <?php echo $actorFilter === $value ? 'selected' : ''; ?>><?php echo e($value); ?></option>
            <?php endforeach; ?>
        </select>

        <button type="submit" class="btn-secondary">Filtern</button>
    </form>

    <form method="post" style="margin-top:10px">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="purge">
        <button type="submit">Bereinigung jetzt starten</button>
    </form>
</div>

<div class="table-wrap" style="margin-top:14px">
    <table>
        <thead>
        <tr>
            <th>Zeit</th>
            <th>Actor</th>
            <th>Aktion</th>
            <th>Entity</th>
            <th>Payload</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($logs as $log): ?>
            <tr>
                <td><?php echo e((string) $log['created_at']); ?></td>
                <td><?php echo e((string) $log['actor_role']); ?> #<?php echo e((string) ($log['actor_id'] ?? '')); ?></td>
                <td><?php echo e((string) $log['action']); ?></td>
                <td><?php echo e((string) $log['entity_type']); ?> #<?php echo e((string) ($log['entity_id'] ?? '')); ?></td>
                <td><small><?php echo e((string) ($log['payload'] ?? '')); ?></small></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php render_footer(); ?>
