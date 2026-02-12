<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login(['uebungsleiter']);
$pdo = db();
$errors = [];

$groupId = (int) ($_GET['group_id'] ?? $_POST['group_id'] ?? 0);
$athleteId = (int) ($_GET['athlete_id'] ?? $_POST['athlete_id'] ?? 0);

if ($groupId < 1 || $athleteId < 1) {
    set_flash('error', 'Ungueltige Anfrage zum Austragen.');
    redirect('groups-leave.php');
}

$allowedGroupIds = allowed_group_ids_for_user($pdo, $user);
if (!in_array($groupId, $allowedGroupIds, true)) {
    http_response_code(403);
    exit('Keine Berechtigung.');
}

$membershipStmt = $pdo->prepare(
    'SELECT g.id AS group_id, g.name AS group_name, a.id AS athlete_id, a.first_name, a.last_name, a.birthdate
     FROM athlete_group_memberships m
     INNER JOIN training_groups g ON g.id = m.group_id
     INNER JOIN athletes a ON a.id = m.athlete_id
     WHERE m.group_id = :group_id
       AND m.athlete_id = :athlete_id
       AND m.left_at IS NULL
     LIMIT 1'
);
$membershipStmt->execute([
    'group_id' => $groupId,
    'athlete_id' => $athleteId,
]);
$membership = $membershipStmt->fetch();

if (!$membership) {
    set_flash('error', 'Sportler ist in dieser Gruppe nicht aktiv.');
    redirect('groups-leave.php?group_id=' . $groupId);
}

if (request_is_post()) {
    verify_csrf_or_fail();

    $confirmLeave = (string) ($_POST['confirm_leave'] ?? '');
    if ($confirmLeave !== 'ja') {
        $errors[] = 'Bitte die Austragung bestaetigen.';
    }

    if ($errors === []) {
        $leaveStmt = $pdo->prepare(
            'UPDATE athlete_group_memberships
             SET left_at = CURDATE()
             WHERE athlete_id = :athlete_id
               AND group_id = :group_id
               AND left_at IS NULL'
        );
        $leaveStmt->execute([
            'athlete_id' => $athleteId,
            'group_id' => $groupId,
        ]);

        if ($leaveStmt->rowCount() < 1) {
            set_flash('error', 'Sportler konnte nicht ausgetragen werden (bereits ausgetragen).');
            redirect('groups-leave.php?group_id=' . $groupId);
        }

        audit_log('update', 'athlete_group_membership_leave', $athleteId, [
            'group_id' => $groupId,
            'source' => 'uebungsleiter_leave_page',
        ]);
        set_flash('success', 'Sportler wurde aus der Gruppe ausgetragen.');
        redirect('groups-leave.php?group_id=' . $groupId);
    }
}

render_header('Sportler austragen', $user);
?>
<div class="form-card">
    <h2>Sportler aus Gruppe austragen</h2>
    <p>
        Sportler:
        <strong><?php echo e((string) $membership['last_name'] . ', ' . $membership['first_name']); ?></strong>
        (<?php echo e((string) $membership['birthdate']); ?>)
    </p>
    <p>Gruppe: <strong><?php echo e((string) $membership['group_name']); ?></strong></p>
    <p class="muted">Diese Aktion setzt den Austritt in dieser Gruppe und ist danach sichtbar.</p>

    <?php foreach ($errors as $error): ?>
        <div class="flash flash-error"><?php echo e($error); ?></div>
    <?php endforeach; ?>

    <form method="post" onsubmit="return confirm('Wirklich jetzt endgueltig aus dieser Gruppe austragen?');">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="group_id" value="<?php echo e((string) $groupId); ?>">
        <input type="hidden" name="athlete_id" value="<?php echo e((string) $athleteId); ?>">
        <label>
            <input type="checkbox" name="confirm_leave" value="ja">
            Ich bestaetige, dass der Sportler aus dieser Gruppe ausgetragen werden soll.
        </label>
        <div class="inline-form">
            <button type="submit" class="btn-danger">Sportler endgueltig austragen</button>
            <a class="btn btn-secondary" href="groups-leave.php?group_id=<?php echo e((string) $groupId); ?>">Abbrechen</a>
        </div>
    </form>
</div>
<?php render_footer(); ?>
