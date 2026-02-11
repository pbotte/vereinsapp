<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login(['geschaeftsstelle', 'uebungsleiter', 'assistent']);
$pdo = db();
$errors = [];

$allowedGroupIds = allowed_group_ids_for_user($pdo, $user);
$groups = [];
if ($allowedGroupIds !== []) {
    $placeholders = implode(',', array_fill(0, count($allowedGroupIds), '?'));
    $stmt = $pdo->prepare("SELECT id, name FROM training_groups WHERE id IN ({$placeholders}) ORDER BY name");
    $stmt->execute($allowedGroupIds);
    $groups = $stmt->fetchAll();
}

if (request_is_post()) {
    verify_csrf_or_fail();

    try {
        if ($allowedGroupIds === []) {
            throw new RuntimeException('Keine Gruppe verfuegbar.');
        }

        $groupId = (int) ($_POST['group_id'] ?? 0);
        $expiresAtDate = trim((string) ($_POST['expires_at'] ?? ''));
        if (!in_array($groupId, $allowedGroupIds, true)) {
            throw new RuntimeException('Keine Berechtigung fuer diese Gruppe.');
        }

        if ($expiresAtDate === '') {
            $expiresAtDate = (new DateTimeImmutable('+14 days'))->format('Y-m-d');
        }

        $expires = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $expiresAtDate . ' 23:59:59');
        if (!$expires) {
            throw new RuntimeException('Ablaufdatum ist ungueltig.');
        }

        $token = bin2hex(random_bytes(16));
        $stmt = $pdo->prepare(
            'INSERT INTO invitations (group_id, token, expires_at, multi_use, created_by_role, created_by_id)
             VALUES (:group_id, :token, :expires_at, 1, :created_by_role, :created_by_id)'
        );
        $stmt->execute([
            'group_id' => $groupId,
            'token' => $token,
            'expires_at' => $expires->format('Y-m-d H:i:s'),
            'created_by_role' => $user['role'],
            'created_by_id' => $user['id'],
        ]);

        audit_log('create', 'invitation', (int) $pdo->lastInsertId(), ['group_id' => $groupId, 'expires_at' => $expires->format('Y-m-d')]);
        set_flash('success', 'Einladung erstellt.');
        redirect('invitations.php');
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}

if ($user['role'] === 'geschaeftsstelle') {
    $inviteStmt = $pdo->query(
        'SELECT i.*, g.name AS group_name
         FROM invitations i
         INNER JOIN training_groups g ON g.id = i.group_id
         ORDER BY i.created_at DESC'
    );
} else {
    $inviteStmt = $pdo->prepare(
        'SELECT i.*, g.name AS group_name
         FROM invitations i
         INNER JOIN training_groups g ON g.id = i.group_id
         WHERE i.created_by_role = :role AND i.created_by_id = :id
         ORDER BY i.created_at DESC'
    );
    $inviteStmt->execute(['role' => $user['role'], 'id' => $user['id']]);
}
$invites = $inviteStmt->fetchAll();

render_header('Einladungen / QR-Code', $user);
?>
<?php foreach ($errors as $error): ?>
    <div class="flash flash-error"><?php echo e($error); ?></div>
<?php endforeach; ?>

<div class="form-card">
    <h2>Neue gruppenspezifische Einladung</h2>
    <p class="muted">Mehrfach nutzbar, Ablaufdatum standardmaessig 14 Tage.</p>
    <form method="post">
        <?php echo csrf_field(); ?>
        <div class="two-col">
            <div>
                <label for="group_id">Gruppe *</label>
                <select id="group_id" name="group_id" required>
                    <?php foreach ($groups as $group): ?>
                        <option value="<?php echo e((string) $group['id']); ?>"><?php echo e((string) $group['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="expires_at">Ablaufdatum</label>
                <input id="expires_at" name="expires_at" type="date" value="<?php echo e((new DateTimeImmutable('+14 days'))->format('Y-m-d')); ?>">
            </div>
        </div>
        <button type="submit">Einladung erzeugen</button>
    </form>
</div>

<div class="grid" style="margin-top:14px">
    <?php foreach ($invites as $invite): ?>
        <?php $link = app_url('invitation.php?t=' . $invite['token']); ?>
        <?php $qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=' . rawurlencode($link); ?>
        <article class="card">
            <h3><?php echo e((string) $invite['group_name']); ?></h3>
            <p>Token: <code><?php echo e((string) $invite['token']); ?></code></p>
            <p>Ablauf: <?php echo e((string) $invite['expires_at']); ?></p>
            <p>Nutzungen: <?php echo e((string) $invite['usage_count']); ?></p>
            <p><a href="<?php echo e($link); ?>" target="_blank" rel="noopener">Einladungslink oeffnen</a></p>
            <img class="qr-box" src="<?php echo e($qrUrl); ?>" alt="QR Code">
            <small>Der QR-Code enthaelt den Token-Link.</small>
        </article>
    <?php endforeach; ?>
</div>
<?php render_footer(); ?>
