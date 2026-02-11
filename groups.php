<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login(['geschaeftsstelle', 'uebungsleiter', 'assistent']);
$pdo = db();
$errors = [];

if ($user['role'] === 'geschaeftsstelle' && request_is_post()) {
    verify_csrf_or_fail();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create_group') {
            $name = trim((string) ($_POST['name'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));
            if ($name === '') {
                throw new RuntimeException('Gruppenname ist Pflicht.');
            }

            $stmt = $pdo->prepare('INSERT INTO training_groups (name, description) VALUES (:name, :description)');
            $stmt->execute(['name' => $name, 'description' => $description === '' ? null : $description]);
            audit_log('create', 'group', (int) $pdo->lastInsertId());
            set_flash('success', 'Gruppe angelegt.');
            redirect('groups.php');
        }

        if ($action === 'update_group') {
            $groupId = (int) ($_POST['group_id'] ?? 0);
            $name = trim((string) ($_POST['name'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));
            if ($groupId < 1 || $name === '') {
                throw new RuntimeException('Ungueltige Eingabe fuer Gruppenupdate.');
            }

            $stmt = $pdo->prepare('UPDATE training_groups SET name = :name, description = :description WHERE id = :id');
            $stmt->execute([
                'name' => $name,
                'description' => $description === '' ? null : $description,
                'id' => $groupId,
            ]);
            audit_log('update', 'group', $groupId);
            set_flash('success', 'Gruppe aktualisiert.');
            redirect('groups.php');
        }

        if ($action === 'delete_group') {
            $groupId = (int) ($_POST['group_id'] ?? 0);
            if ($groupId < 1) {
                throw new RuntimeException('Ungueltige Gruppe.');
            }

            $stmt = $pdo->prepare('SELECT COUNT(*) FROM athlete_group_memberships WHERE group_id = :group_id AND left_at IS NULL');
            $stmt->execute(['group_id' => $groupId]);
            $activeCount = (int) $stmt->fetchColumn();
            if ($activeCount > 0) {
                throw new RuntimeException('Loeschen nicht moeglich: Gruppe hat aktive Teilnehmer.');
            }

            $stmt = $pdo->prepare('DELETE FROM training_groups WHERE id = :id');
            $stmt->execute(['id' => $groupId]);
            audit_log('delete', 'group', $groupId);
            set_flash('success', 'Gruppe geloescht.');
            redirect('groups.php');
        }

        if ($action === 'assign_staff') {
            $groupId = (int) ($_POST['group_id'] ?? 0);
            if ($groupId < 1) {
                throw new RuntimeException('Ungueltige Gruppe fuer Zuordnung.');
            }

            $coachIds = array_map('intval', (array) ($_POST['coach_ids'] ?? []));
            $assistantIds = array_map('intval', (array) ($_POST['assistant_ids'] ?? []));

            $pdo->beginTransaction();
            $stmt = $pdo->prepare('DELETE FROM group_coaches WHERE group_id = :group_id');
            $stmt->execute(['group_id' => $groupId]);
            $stmt = $pdo->prepare('DELETE FROM group_assistants WHERE group_id = :group_id');
            $stmt->execute(['group_id' => $groupId]);

            if ($coachIds !== []) {
                $insert = $pdo->prepare('INSERT INTO group_coaches (group_id, coach_id) VALUES (:group_id, :coach_id)');
                foreach ($coachIds as $coachId) {
                    if ($coachId > 0) {
                        $insert->execute(['group_id' => $groupId, 'coach_id' => $coachId]);
                    }
                }
            }

            if ($assistantIds !== []) {
                $insert = $pdo->prepare('INSERT INTO group_assistants (group_id, assistant_id) VALUES (:group_id, :assistant_id)');
                foreach ($assistantIds as $assistantId) {
                    if ($assistantId > 0) {
                        $insert->execute(['group_id' => $groupId, 'assistant_id' => $assistantId]);
                    }
                }
            }

            $pdo->commit();
            audit_log('update', 'group_staff_assignment', $groupId, [
                'coach_ids' => $coachIds,
                'assistant_ids' => $assistantIds,
            ]);
            set_flash('success', 'Zuordnungen gespeichert.');
            redirect('groups.php');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errors[] = $e->getMessage();
    }
}

if ($user['role'] === 'geschaeftsstelle') {
    $groups = $pdo->query(
        'SELECT g.*, 
            (SELECT COUNT(*) FROM athlete_group_memberships m WHERE m.group_id = g.id AND m.left_at IS NULL) AS active_athletes,
            (SELECT COUNT(*) FROM group_coaches gc WHERE gc.group_id = g.id) AS coach_count,
            (SELECT COUNT(*) FROM group_assistants ga WHERE ga.group_id = g.id) AS assistant_count
         FROM training_groups g
         ORDER BY g.name'
    )->fetchAll();

    $coaches = $pdo->query('SELECT id, first_name, last_name, turn_id FROM coaches ORDER BY last_name, first_name')->fetchAll();
    $assistants = $pdo->query('SELECT id, first_name, last_name, turn_id FROM assistants ORDER BY last_name, first_name')->fetchAll();

    $coachAssignments = [];
    foreach ($pdo->query('SELECT group_id, coach_id FROM group_coaches') as $row) {
        $coachAssignments[(int) $row['group_id']][] = (int) $row['coach_id'];
    }

    $assistantAssignments = [];
    foreach ($pdo->query('SELECT group_id, assistant_id FROM group_assistants') as $row) {
        $assistantAssignments[(int) $row['group_id']][] = (int) $row['assistant_id'];
    }

    render_header('Gruppenverwaltung', $user);
    ?>
    <?php foreach ($errors as $error): ?>
        <div class="flash flash-error"><?php echo e($error); ?></div>
    <?php endforeach; ?>

    <div class="form-card">
        <h2>Neue Gruppe anlegen</h2>
        <form method="post">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="create_group">
            <div class="two-col">
                <div>
                    <label for="name">Gruppenname *</label>
                    <input id="name" name="name" required>
                </div>
                <div>
                    <label for="description">Beschreibung</label>
                    <input id="description" name="description">
                </div>
            </div>
            <button type="submit">Gruppe anlegen</button>
        </form>
    </div>

    <div class="grid" style="margin-top:14px">
        <?php foreach ($groups as $group): ?>
            <article class="card">
                <h3><?php echo e((string) $group['name']); ?></h3>
                <p class="muted"><?php echo e((string) ($group['description'] ?? '')); ?></p>
                <p>Aktive Sportler: <?php echo e((string) $group['active_athletes']); ?></p>
                <p>Uebungsleiter: <?php echo e((string) $group['coach_count']); ?> | Assistenten: <?php echo e((string) $group['assistant_count']); ?></p>

                <form method="post">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="update_group">
                    <input type="hidden" name="group_id" value="<?php echo e((string) $group['id']); ?>">
                    <label>Name</label>
                    <input name="name" value="<?php echo e((string) $group['name']); ?>" required>
                    <label>Beschreibung</label>
                    <textarea name="description"><?php echo e((string) ($group['description'] ?? '')); ?></textarea>
                    <button type="submit">Gruppendaten speichern</button>
                </form>

                <form method="post" style="margin-top:10px">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="assign_staff">
                    <input type="hidden" name="group_id" value="<?php echo e((string) $group['id']); ?>">
                    <label>Uebungsleiter zuordnen</label>
                    <select name="coach_ids[]" multiple size="5">
                        <?php foreach ($coaches as $coach): ?>
                            <?php $selected = in_array((int) $coach['id'], $coachAssignments[(int) $group['id']] ?? [], true); ?>
                            <?php $coachTurnId = trim((string) ($coach['turn_id'] ?? '')); ?>
                            <option value="<?php echo e((string) $coach['id']); ?>" <?php echo $selected ? 'selected' : ''; ?>>
                                <?php echo e((string) $coach['last_name'] . ', ' . $coach['first_name'] . ($coachTurnId !== '' ? ' (' . $coachTurnId . ')' : '')); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <label>Assistenten zuordnen</label>
                    <select name="assistant_ids[]" multiple size="5">
                        <?php foreach ($assistants as $assistant): ?>
                            <?php $selected = in_array((int) $assistant['id'], $assistantAssignments[(int) $group['id']] ?? [], true); ?>
                            <?php $assistantTurnId = trim((string) ($assistant['turn_id'] ?? '')); ?>
                            <option value="<?php echo e((string) $assistant['id']); ?>" <?php echo $selected ? 'selected' : ''; ?>>
                                <?php echo e((string) $assistant['last_name'] . ', ' . $assistant['first_name'] . ($assistantTurnId !== '' ? ' (' . $assistantTurnId . ')' : '')); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <button type="submit" class="btn-secondary">Zuordnungen speichern</button>
                </form>

                <form method="post" style="margin-top:10px" onsubmit="return confirm('Gruppe wirklich loeschen?');">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="delete_group">
                    <input type="hidden" name="group_id" value="<?php echo e((string) $group['id']); ?>">
                    <button type="submit" class="btn-danger">Gruppe loeschen</button>
                </form>
            </article>
        <?php endforeach; ?>
    </div>
    <?php
    render_footer();
    return;
}

$allowedGroupIds = allowed_group_ids_for_user($pdo, $user);
if ($allowedGroupIds === []) {
    render_header('Gruppen', $user);
    echo '<div class="flash flash-error">Es sind aktuell keine Gruppen zugeordnet.</div>';
    render_footer();
    return;
}

$placeholders = implode(',', array_fill(0, count($allowedGroupIds), '?'));
$stmt = $pdo->prepare("SELECT id, name, description FROM training_groups WHERE id IN ({$placeholders}) ORDER BY name");
$stmt->execute($allowedGroupIds);
$groups = $stmt->fetchAll();

render_header('Meine Gruppen', $user);
?>
<?php foreach ($groups as $group): ?>
    <section class="card" style="margin-bottom:14px">
        <h2><?php echo e((string) $group['name']); ?></h2>
        <p class="muted"><?php echo e((string) ($group['description'] ?? '')); ?></p>

        <?php
        $participantsStmt = $pdo->prepare(
            'SELECT a.*
             FROM athlete_group_memberships m
             INNER JOIN athletes a ON a.id = m.athlete_id
             WHERE m.group_id = :group_id AND m.left_at IS NULL
             ORDER BY a.last_name, a.first_name'
        );
        $participantsStmt->execute(['group_id' => $group['id']]);
        $participants = $participantsStmt->fetchAll();
        ?>

        <h3>Teilnehmerliste</h3>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Name</th>
                    <th>Geburtsdatum</th>
                    <th>Alter</th>
                    <th>Kontakt</th>
                    <?php if ($user['role'] === 'uebungsleiter'): ?>
                        <th>Adresse</th>
                        <th>E-Mail</th>
                        <th>Bemerkungen</th>
                    <?php endif; ?>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($participants as $p): ?>
                    <tr>
                        <td><?php echo e((string) $p['last_name'] . ', ' . $p['first_name']); ?></td>
                        <td><?php echo e((string) $p['birthdate']); ?></td>
                        <td><?php echo e((string) (calculate_age((string) $p['birthdate']) ?? '-')); ?></td>
                        <td>
                            <?php echo e((string) ($p['mobile'] ?? '')); ?><br>
                            <?php if ($user['role'] === 'assistent'): ?>
                                Mama: <?php echo e((string) ($p['mother_mobile'] ?? '-')); ?><br>
                                Papa: <?php echo e((string) ($p['father_mobile'] ?? '-')); ?>
                            <?php endif; ?>
                        </td>
                        <?php if ($user['role'] === 'uebungsleiter'): ?>
                            <td><?php echo e((string) trim(($p['street'] ?? '') . ' ' . ($p['zip'] ?? '') . ' ' . ($p['city'] ?? ''))); ?></td>
                            <td><?php echo e((string) ($p['email'] ?? '')); ?></td>
                            <td><?php echo e((string) ($p['notes'] ?? '')); ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php
        $birthdayStmt = $pdo->prepare(
            'SELECT "Sportler" AS role_name, a.first_name, a.last_name, a.birthdate
             FROM athlete_group_memberships m
             INNER JOIN athletes a ON a.id = m.athlete_id
             WHERE m.group_id = :group_id AND m.left_at IS NULL
             UNION ALL
             SELECT "Assistent" AS role_name, a.first_name, a.last_name, a.birthdate
             FROM group_assistants ga
             INNER JOIN assistants a ON a.id = ga.assistant_id
             WHERE ga.group_id = :group_id
             UNION ALL
             SELECT "Uebungsleiter" AS role_name, c.first_name, c.last_name, c.birthdate
             FROM group_coaches gc
             INNER JOIN coaches c ON c.id = gc.coach_id
             WHERE gc.group_id = :group_id
             ORDER BY DATE_FORMAT(birthdate, "%m-%d"), last_name, first_name'
        );
        $birthdayStmt->execute(['group_id' => $group['id']]);
        $birthdays = $birthdayStmt->fetchAll();
        ?>

        <h3>Geburtstagsliste</h3>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Rolle</th>
                    <th>Name</th>
                    <th>Geburtsdatum</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($birthdays as $b): ?>
                    <tr>
                        <td><?php echo e((string) $b['role_name']); ?></td>
                        <td><?php echo e((string) $b['last_name'] . ', ' . $b['first_name']); ?></td>
                        <td><?php echo e((string) $b['birthdate']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endforeach; ?>
<?php render_footer(); ?>
