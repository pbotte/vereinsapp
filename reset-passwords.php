<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login(['uebungsleiter']);
$pdo = db();
$allowedGroupIds = allowed_group_ids_for_user($pdo, $user);

if ($allowedGroupIds === []) {
    render_header('Passwort zuruecksetzen', $user);
    echo '<div class="flash flash-error">Es sind aktuell keine Gruppen zugeordnet.</div>';
    render_footer();
    return;
}

if (request_is_post()) {
    verify_csrf_or_fail();

    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'reset_athlete_password') {
            $athleteId = (int) ($_POST['athlete_id'] ?? 0);
            if ($athleteId < 1) {
                throw new RuntimeException('Ungueltiger Sportler.');
            }

            $placeholders = implode(',', array_fill(0, count($allowedGroupIds), '?'));
            $findSql =
                "SELECT a.id, a.first_name, a.last_name, a.birthdate
                 FROM athletes a
                 INNER JOIN athlete_group_memberships m ON m.athlete_id = a.id
                 WHERE a.id = ? AND m.left_at IS NULL AND m.group_id IN ({$placeholders})
                 LIMIT 1";
            $findParams = array_merge([$athleteId], $allowedGroupIds);
            $findStmt = $pdo->prepare($findSql);
            $findStmt->execute($findParams);
            $athlete = $findStmt->fetch();
            if (!$athlete) {
                throw new RuntimeException('Sportler wurde nicht gefunden oder gehoert nicht zu deinen Gruppen.');
            }

            $newPassword = birthdate_password((string) $athlete['birthdate']);
            $updateStmt = $pdo->prepare('UPDATE athletes SET password_hash = :password_hash, must_change_password = 1 WHERE id = :id');
            $updateStmt->execute([
                'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                'id' => $athleteId,
            ]);

            audit_log('update', 'athlete_password_reset', $athleteId, ['source' => 'uebungsleiter']);
            set_flash(
                'success',
                'Passwort fuer ' . (string) $athlete['first_name'] . ' ' . (string) $athlete['last_name'] . ' wurde zurueckgesetzt. Standard: ' . $newPassword
            );
        } elseif ($action === 'reset_assistant_password') {
            $assistantId = (int) ($_POST['assistant_id'] ?? 0);
            if ($assistantId < 1) {
                throw new RuntimeException('Ungueltiger Assistent.');
            }

            $placeholders = implode(',', array_fill(0, count($allowedGroupIds), '?'));
            $findSql =
                "SELECT a.id, a.first_name, a.last_name, a.birthdate
                 FROM assistants a
                 INNER JOIN group_assistants ga ON ga.assistant_id = a.id
                 WHERE a.id = ? AND ga.group_id IN ({$placeholders})
                 LIMIT 1";
            $findParams = array_merge([$assistantId], $allowedGroupIds);
            $findStmt = $pdo->prepare($findSql);
            $findStmt->execute($findParams);
            $assistant = $findStmt->fetch();
            if (!$assistant) {
                throw new RuntimeException('Assistent wurde nicht gefunden oder gehoert nicht zu deinen Gruppen.');
            }

            $newPassword = birthdate_password((string) $assistant['birthdate']);
            $updateStmt = $pdo->prepare('UPDATE assistants SET password_hash = :password_hash, must_change_password = 1 WHERE id = :id');
            $updateStmt->execute([
                'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                'id' => $assistantId,
            ]);

            audit_log('update', 'assistant_password_reset', $assistantId, ['source' => 'uebungsleiter']);
            set_flash(
                'success',
                'Passwort fuer ' . (string) $assistant['first_name'] . ' ' . (string) $assistant['last_name'] . ' wurde zurueckgesetzt. Standard: ' . $newPassword
            );
        } else {
            throw new RuntimeException('Ungueltige Aktion.');
        }

        $selectedGroupId = (int) ($_POST['selected_group_id'] ?? 0);
        if ($selectedGroupId > 0 && in_array($selectedGroupId, $allowedGroupIds, true)) {
            redirect('reset-passwords.php?group_id=' . $selectedGroupId);
        }
        redirect('reset-passwords.php');
    } catch (Throwable $e) {
        set_flash('error', $e->getMessage());
        $selectedGroupId = (int) ($_POST['selected_group_id'] ?? 0);
        if ($selectedGroupId > 0 && in_array($selectedGroupId, $allowedGroupIds, true)) {
            redirect('reset-passwords.php?group_id=' . $selectedGroupId);
        }
        redirect('reset-passwords.php');
    }
}

$groupPlaceholders = implode(',', array_fill(0, count($allowedGroupIds), '?'));
$groupStmt = $pdo->prepare("SELECT id, name FROM training_groups WHERE id IN ({$groupPlaceholders}) ORDER BY name");
$groupStmt->execute($allowedGroupIds);
$groups = $groupStmt->fetchAll();

$selectedGroupId = (int) ($_GET['group_id'] ?? 0);
$showGroupPicker = count($groups) > 1;
if (!$showGroupPicker) {
    $selectedGroupId = (int) ($groups[0]['id'] ?? 0);
} else {
    $isValidSelection = false;
    foreach ($groups as $groupItem) {
        if ((int) $groupItem['id'] === $selectedGroupId) {
            $isValidSelection = true;
            break;
        }
    }
    if (!$isValidSelection) {
        $selectedGroupId = 0;
    }
}

$athleteParams = $allowedGroupIds;
$athleteFilterSql = "m.group_id IN ({$groupPlaceholders})";
if ($selectedGroupId > 0) {
    $athleteFilterSql .= ' AND m.group_id = ?';
    $athleteParams[] = $selectedGroupId;
}

$athleteSql =
    "SELECT
        a.id,
        a.first_name,
        a.last_name,
        a.birthdate,
        GROUP_CONCAT(DISTINCT g.name ORDER BY g.name SEPARATOR ', ') AS group_names
     FROM athletes a
     INNER JOIN athlete_group_memberships m ON m.athlete_id = a.id
     INNER JOIN training_groups g ON g.id = m.group_id
     WHERE m.left_at IS NULL AND {$athleteFilterSql}
     GROUP BY a.id, a.first_name, a.last_name, a.birthdate
     ORDER BY a.last_name, a.first_name";
$athleteStmt = $pdo->prepare($athleteSql);
$athleteStmt->execute($athleteParams);
$athletes = $athleteStmt->fetchAll();

$assistantParams = $allowedGroupIds;
$assistantFilterSql = "ga.group_id IN ({$groupPlaceholders})";
if ($selectedGroupId > 0) {
    $assistantFilterSql .= ' AND ga.group_id = ?';
    $assistantParams[] = $selectedGroupId;
}

$assistantSql =
    "SELECT
        a.id,
        a.first_name,
        a.last_name,
        a.birthdate,
        GROUP_CONCAT(DISTINCT g.name ORDER BY g.name SEPARATOR ', ') AS group_names
     FROM assistants a
     INNER JOIN group_assistants ga ON ga.assistant_id = a.id
     INNER JOIN training_groups g ON g.id = ga.group_id
     WHERE {$assistantFilterSql}
     GROUP BY a.id, a.first_name, a.last_name, a.birthdate
     ORDER BY a.last_name, a.first_name";
$assistantStmt = $pdo->prepare($assistantSql);
$assistantStmt->execute($assistantParams);
$assistants = $assistantStmt->fetchAll();

render_header('Passwort zuruecksetzen', $user);
?>
<?php if ($showGroupPicker): ?>
    <div class="form-card" style="margin-bottom:14px">
        <form method="get" class="inline-form">
            <label for="group_id_filter">Gruppe anzeigen</label>
            <select id="group_id_filter" name="group_id">
                <option value="0" <?php echo $selectedGroupId === 0 ? 'selected' : ''; ?>>Alle meine Gruppen</option>
                <?php foreach ($groups as $group): ?>
                    <option value="<?php echo e((string) $group['id']); ?>" <?php echo $selectedGroupId === (int) $group['id'] ? 'selected' : ''; ?>>
                        <?php echo e((string) $group['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn-secondary">Anzeigen</button>
        </form>
    </div>
<?php endif; ?>

<section class="card">
    <h2>Sportler in deinen Gruppen</h2>
    <p class="muted">Der Reset setzt das Passwort auf Geburtsdatum (TTMMJJJJ) und erzwingt den Passwortwechsel beim naechsten Login.</p>

    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Name</th>
                <th>Geburtsdatum</th>
                <th>Alter</th>
                <th>Gruppen</th>
                <th>Aktion</th>
            </tr>
            </thead>
            <tbody>
            <?php if ($athletes === []): ?>
                <tr>
                    <td colspan="5">Keine Sportler gefunden.</td>
                </tr>
            <?php else: ?>
                <?php foreach ($athletes as $athlete): ?>
                    <?php $fullName = (string) $athlete['first_name'] . ' ' . (string) $athlete['last_name']; ?>
                    <tr>
                        <td><?php echo e((string) $athlete['last_name'] . ', ' . $athlete['first_name']); ?></td>
                        <td><?php echo e((string) $athlete['birthdate']); ?></td>
                        <td><?php echo e((string) (calculate_age((string) $athlete['birthdate']) ?? '-')); ?></td>
                        <td><?php echo e((string) ($athlete['group_names'] ?? '')); ?></td>
                        <td>
                            <form method="post" class="inline-form" onsubmit="return confirm('Passwort fuer <?php echo e($fullName); ?> wirklich auf Standard zuruecksetzen?');">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="reset_athlete_password">
                                <input type="hidden" name="athlete_id" value="<?php echo e((string) $athlete['id']); ?>">
                                <input type="hidden" name="selected_group_id" value="<?php echo e((string) $selectedGroupId); ?>">
                                <button type="submit" class="btn-danger">Passwort zuruecksetzen</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="card" style="margin-top:14px">
    <h2>Assistenten in deinen Gruppen</h2>
    <p class="muted">Der Reset setzt das Passwort auf Geburtsdatum (TTMMJJJJ) und erzwingt den Passwortwechsel beim naechsten Login.</p>

    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Name</th>
                <th>Geburtsdatum</th>
                <th>Alter</th>
                <th>Gruppen</th>
                <th>Aktion</th>
            </tr>
            </thead>
            <tbody>
            <?php if ($assistants === []): ?>
                <tr>
                    <td colspan="5">Keine Assistenten gefunden.</td>
                </tr>
            <?php else: ?>
                <?php foreach ($assistants as $assistant): ?>
                    <?php $fullName = (string) $assistant['first_name'] . ' ' . (string) $assistant['last_name']; ?>
                    <tr>
                        <td><?php echo e((string) $assistant['last_name'] . ', ' . $assistant['first_name']); ?></td>
                        <td><?php echo e((string) $assistant['birthdate']); ?></td>
                        <td><?php echo e((string) (calculate_age((string) $assistant['birthdate']) ?? '-')); ?></td>
                        <td><?php echo e((string) ($assistant['group_names'] ?? '')); ?></td>
                        <td>
                            <form method="post" class="inline-form" onsubmit="return confirm('Passwort fuer <?php echo e($fullName); ?> wirklich auf Standard zuruecksetzen?');">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="reset_assistant_password">
                                <input type="hidden" name="assistant_id" value="<?php echo e((string) $assistant['id']); ?>">
                                <input type="hidden" name="selected_group_id" value="<?php echo e((string) $selectedGroupId); ?>">
                                <button type="submit" class="btn-danger">Passwort zuruecksetzen</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php render_footer(); ?>
