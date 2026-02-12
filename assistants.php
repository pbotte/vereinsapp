<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function coach_assistants_is_visible(PDO $pdo, int $assistantId, array $allowedGroupIds): bool
{
    if ($assistantId < 1 || $allowedGroupIds === []) {
        return false;
    }

    $placeholders = implode(',', array_fill(0, count($allowedGroupIds), '?'));
    $sql = "SELECT 1 FROM group_assistants WHERE assistant_id = ? AND group_id IN ({$placeholders}) LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([$assistantId], $allowedGroupIds));

    return (bool) $stmt->fetchColumn();
}

function coach_assistants_redirect_path(int $selectedGroupId): string
{
    if ($selectedGroupId > 0) {
        return 'assistants.php?group_id=' . $selectedGroupId;
    }

    return 'assistants.php';
}

$user = require_login(['uebungsleiter']);
$pdo = db();
$errors = [];
$assistantDialogToOpen = null;

$allowedGroupIds = allowed_group_ids_for_user($pdo, $user);
if ($allowedGroupIds === []) {
    render_header('Assistenten', $user);
    echo '<div class="flash flash-error">Es sind aktuell keine Gruppen zugeordnet.</div>';
    render_footer();
    return;
}

$groupPlaceholders = implode(',', array_fill(0, count($allowedGroupIds), '?'));
$groupStmt = $pdo->prepare("SELECT id, name FROM training_groups WHERE id IN ({$groupPlaceholders}) ORDER BY name");
$groupStmt->execute($allowedGroupIds);
$groups = $groupStmt->fetchAll();

$selectedGroupId = (int) ($_GET['group_id'] ?? 0);
if (request_is_post() && isset($_POST['selected_group_id'])) {
    $postedSelectedGroupId = (int) $_POST['selected_group_id'];
    if ($postedSelectedGroupId === 0 || in_array($postedSelectedGroupId, $allowedGroupIds, true)) {
        $selectedGroupId = $postedSelectedGroupId;
    }
}

$showGroupPicker = count($groups) > 1;
if (!$showGroupPicker) {
    $selectedGroupId = (int) ($groups[0]['id'] ?? 0);
} else {
    $isValidSelection = $selectedGroupId === 0;
    foreach ($groups as $group) {
        if ((int) $group['id'] === $selectedGroupId) {
            $isValidSelection = true;
            break;
        }
    }
    if (!$isValidSelection) {
        $selectedGroupId = 0;
    }
}

if (request_is_post()) {
    verify_csrf_or_fail();
    $action = (string) ($_POST['action'] ?? '');
    $selectedGroupForRedirect = (int) ($_POST['selected_group_id'] ?? 0);
    if ($selectedGroupForRedirect > 0 && !in_array($selectedGroupForRedirect, $allowedGroupIds, true)) {
        $selectedGroupForRedirect = 0;
    }

    if ($action === 'create') {
        $assistantDialogToOpen = 'assistant-create-dialog';
    } elseif ($action === 'update') {
        $assistantDialogToOpen = 'assistant-edit-' . (int) ($_POST['id'] ?? 0);
    }

    try {
        if ($action === 'create' || $action === 'update') {
            $firstName = trim((string) ($_POST['first_name'] ?? ''));
            $lastName = trim((string) ($_POST['last_name'] ?? ''));
            $birthdate = trim((string) ($_POST['birthdate'] ?? ''));
            $clubMemberId = trim((string) ($_POST['club_member_id'] ?? ''));

            if ($firstName === '' || $lastName === '' || $birthdate === '') {
                throw new RuntimeException('Vorname, Nachname und Geburtsdatum sind Pflicht.');
            }

            $payload = [
                'club_member_id' => $clubMemberId !== '' ? $clubMemberId : null,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'birthdate' => $birthdate,
                'street' => trim((string) ($_POST['street'] ?? '')) ?: null,
                'zip' => trim((string) ($_POST['zip'] ?? '')) ?: null,
                'city' => trim((string) ($_POST['city'] ?? '')) ?: null,
                'mobile' => trim((string) ($_POST['mobile'] ?? '')) ?: null,
                'email' => trim((string) ($_POST['email'] ?? '')) ?: null,
                'notes' => trim((string) ($_POST['notes'] ?? '')) ?: null,
                'mother_name' => trim((string) ($_POST['mother_name'] ?? '')) ?: null,
                'mother_mobile' => trim((string) ($_POST['mother_mobile'] ?? '')) ?: null,
                'father_name' => trim((string) ($_POST['father_name'] ?? '')) ?: null,
                'father_mobile' => trim((string) ($_POST['father_mobile'] ?? '')) ?: null,
            ];

            if ($action === 'create') {
                $initialGroupId = (int) ($_POST['initial_group_id'] ?? 0);
                if (!in_array($initialGroupId, $allowedGroupIds, true)) {
                    throw new RuntimeException('Bitte eine gueltige Gruppe auswaehlen.');
                }

                $duplicateStmt = $pdo->prepare(
                    'SELECT id FROM assistants
                     WHERE LOWER(first_name) = :first_name
                       AND LOWER(last_name) = :last_name
                       AND birthdate = :birthdate
                     LIMIT 1'
                );
                $duplicateStmt->execute([
                    'first_name' => normalize_name($firstName),
                    'last_name' => normalize_name($lastName),
                    'birthdate' => $birthdate,
                ]);
                $existingAssistantId = (int) ($duplicateStmt->fetchColumn() ?: 0);

                if ($existingAssistantId > 0) {
                    $assignStmt = $pdo->prepare(
                        'INSERT IGNORE INTO group_assistants (group_id, assistant_id) VALUES (:group_id, :assistant_id)'
                    );
                    $assignStmt->execute([
                        'group_id' => $initialGroupId,
                        'assistant_id' => $existingAssistantId,
                    ]);
                    audit_log(
                        'update',
                        'group_assistant_assignment_add',
                        $initialGroupId,
                        ['assistant_id' => $existingAssistantId, 'source' => 'assistants_uebungsleiter']
                    );

                    if ($assignStmt->rowCount() > 0) {
                        set_flash('success', 'Bestehender Assistent wurde der Gruppe zugeordnet.');
                    } else {
                        set_flash('success', 'Assistent ist dieser Gruppe bereits zugeordnet.');
                    }
                    redirect(coach_assistants_redirect_path($selectedGroupForRedirect));
                }

                $insertStmt = $pdo->prepare(
                    'INSERT INTO assistants (
                        club_member_id, password_hash, must_change_password,
                        first_name, last_name, birthdate, street, zip, city, mobile, email, notes,
                        mother_name, mother_mobile, father_name, father_mobile
                    ) VALUES (
                        :club_member_id, :password_hash, 1,
                        :first_name, :last_name, :birthdate, :street, :zip, :city, :mobile, :email, :notes,
                        :mother_name, :mother_mobile, :father_name, :father_mobile
                    )'
                );

                $initialPassword = birthdate_password($birthdate);
                $payload['password_hash'] = password_hash($initialPassword, PASSWORD_DEFAULT);
                $insertStmt->execute($payload);
                $assistantId = (int) $pdo->lastInsertId();

                $assignStmt = $pdo->prepare(
                    'INSERT IGNORE INTO group_assistants (group_id, assistant_id) VALUES (:group_id, :assistant_id)'
                );
                $assignStmt->execute([
                    'group_id' => $initialGroupId,
                    'assistant_id' => $assistantId,
                ]);

                audit_log('create', 'assistant', $assistantId, ['source' => 'assistants_uebungsleiter']);
                audit_log(
                    'update',
                    'group_assistant_assignment_add',
                    $initialGroupId,
                    ['assistant_id' => $assistantId, 'source' => 'assistants_uebungsleiter']
                );

                set_flash('success', 'Assistent angelegt. Initialpasswort: ' . $initialPassword);
                redirect(coach_assistants_redirect_path($selectedGroupForRedirect));
            }

            if ($action === 'update') {
                $assistantId = (int) ($_POST['id'] ?? 0);
                if (!coach_assistants_is_visible($pdo, $assistantId, $allowedGroupIds)) {
                    throw new RuntimeException('Assistent wurde nicht gefunden oder gehoert nicht zu deinen Gruppen.');
                }

                $payload['id'] = $assistantId;
                $updateStmt = $pdo->prepare(
                    'UPDATE assistants SET
                        club_member_id = :club_member_id,
                        first_name = :first_name,
                        last_name = :last_name,
                        birthdate = :birthdate,
                        street = :street,
                        zip = :zip,
                        city = :city,
                        mobile = :mobile,
                        email = :email,
                        notes = :notes,
                        mother_name = :mother_name,
                        mother_mobile = :mother_mobile,
                        father_name = :father_name,
                        father_mobile = :father_mobile
                     WHERE id = :id'
                );
                $updateStmt->execute($payload);

                audit_log('update', 'assistant', $assistantId, ['source' => 'assistants_uebungsleiter']);
                set_flash('success', 'Assistent aktualisiert.');
                redirect(coach_assistants_redirect_path($selectedGroupForRedirect));
            }
        }

        if ($action === 'delete') {
            $assistantId = (int) ($_POST['id'] ?? 0);
            if (!coach_assistants_is_visible($pdo, $assistantId, $allowedGroupIds)) {
                throw new RuntimeException('Assistent wurde nicht gefunden oder gehoert nicht zu deinen Gruppen.');
            }

            $assignmentStmt = $pdo->prepare('SELECT group_id FROM group_assistants WHERE assistant_id = :assistant_id');
            $assignmentStmt->execute(['assistant_id' => $assistantId]);
            $assignmentRows = $assignmentStmt->fetchAll();
            foreach ($assignmentRows as $assignmentRow) {
                $assignedGroupId = (int) ($assignmentRow['group_id'] ?? 0);
                if (!in_array($assignedGroupId, $allowedGroupIds, true)) {
                    throw new RuntimeException('Loeschen nicht erlaubt: Assistent ist auch anderen Gruppen zugeordnet.');
                }
            }

            $deleteAssignmentsStmt = $pdo->prepare('DELETE FROM group_assistants WHERE assistant_id = :assistant_id');
            $deleteAssignmentsStmt->execute(['assistant_id' => $assistantId]);

            $deleteStmt = $pdo->prepare('DELETE FROM assistants WHERE id = :id');
            $deleteStmt->execute(['id' => $assistantId]);
            audit_log('delete', 'assistant', $assistantId, ['source' => 'assistants_uebungsleiter']);

            set_flash('success', 'Assistent geloescht.');
            redirect(coach_assistants_redirect_path($selectedGroupForRedirect));
        }
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}

$listParams = array_merge($allowedGroupIds, $allowedGroupIds);
$visibleFilterSql = "ga_visible.group_id IN ({$groupPlaceholders})";
if ($selectedGroupId > 0) {
    $visibleFilterSql .= ' AND ga_visible.group_id = ?';
    $listParams[] = $selectedGroupId;
}

$listSql =
    "SELECT
        a.id,
        a.club_member_id,
        a.first_name,
        a.last_name,
        a.birthdate,
        a.street,
        a.zip,
        a.city,
        a.mobile,
        a.email,
        a.notes,
        a.mother_name,
        a.mother_mobile,
        a.father_name,
        a.father_mobile,
        (
            SELECT GROUP_CONCAT(DISTINCT g2.name ORDER BY g2.name SEPARATOR ', ')
            FROM group_assistants ga2
            INNER JOIN training_groups g2 ON g2.id = ga2.group_id
            WHERE ga2.assistant_id = a.id
              AND ga2.group_id IN ({$groupPlaceholders})
        ) AS group_names
     FROM assistants a
     INNER JOIN group_assistants ga_visible ON ga_visible.assistant_id = a.id
     WHERE {$visibleFilterSql}
     GROUP BY
        a.id,
        a.club_member_id,
        a.first_name,
        a.last_name,
        a.birthdate,
        a.street,
        a.zip,
        a.city,
        a.mobile,
        a.email,
        a.notes,
        a.mother_name,
        a.mother_mobile,
        a.father_name,
        a.father_mobile
     ORDER BY a.last_name, a.first_name";
$listStmt = $pdo->prepare($listSql);
$listStmt->execute($listParams);
$assistants = $listStmt->fetchAll();

$defaultCreateGroupId = (int) ($groups[0]['id'] ?? 0);
if ($selectedGroupId > 0) {
    $defaultCreateGroupId = $selectedGroupId;
}
if (request_is_post() && isset($_POST['initial_group_id'])) {
    $postedInitialGroupId = (int) $_POST['initial_group_id'];
    if (in_array($postedInitialGroupId, $allowedGroupIds, true)) {
        $defaultCreateGroupId = $postedInitialGroupId;
    }
}

$isCreateDialogOpen = $assistantDialogToOpen === 'assistant-create-dialog';
$postedEditId = (int) ($_POST['id'] ?? 0);

render_header('Assistenten', $user);
?>
<?php foreach ($errors as $error): ?>
    <div class="flash flash-error"><?php echo e($error); ?></div>
<?php endforeach; ?>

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

<div class="form-card" style="margin-bottom:14px">
    <div class="inline-form" style="justify-content:space-between">
        <h2 style="margin:0">Assistenten</h2>
        <button type="button" class="btn" onclick="appOpenDialog('assistant-create-dialog')">Neu anlegen</button>
    </div>
</div>

<dialog id="assistant-create-dialog" class="form-card" <?php echo $isCreateDialogOpen ? 'open' : ''; ?>>
    <h3>Assistent anlegen</h3>
    <?php if ($isCreateDialogOpen): ?>
        <?php foreach ($errors as $error): ?>
            <div class="flash flash-error"><?php echo e($error); ?></div>
        <?php endforeach; ?>
    <?php endif; ?>
    <form method="post">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="create">
        <input type="hidden" name="selected_group_id" value="<?php echo e((string) $selectedGroupId); ?>">

        <div class="two-col">
            <div>
                <label for="create_initial_group_id">Start-Gruppe *</label>
                <select id="create_initial_group_id" name="initial_group_id" required>
                    <?php foreach ($groups as $group): ?>
                        <?php
                        $selected = $defaultCreateGroupId === (int) $group['id'] ? 'selected' : '';
                        if ($isCreateDialogOpen && isset($_POST['initial_group_id'])) {
                            $selected = ((int) ($_POST['initial_group_id'] ?? 0) === (int) $group['id']) ? 'selected' : '';
                        }
                        ?>
                        <option value="<?php echo e((string) $group['id']); ?>" <?php echo $selected; ?>>
                            <?php echo e((string) $group['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="create_first_name">Vorname *</label>
                <input id="create_first_name" name="first_name" value="<?php echo e($isCreateDialogOpen ? trim((string) ($_POST['first_name'] ?? '')) : ''); ?>" required>
            </div>
            <div>
                <label for="create_last_name">Nachname *</label>
                <input id="create_last_name" name="last_name" value="<?php echo e($isCreateDialogOpen ? trim((string) ($_POST['last_name'] ?? '')) : ''); ?>" required>
            </div>
            <div>
                <label for="create_birthdate">Geburtsdatum *</label>
                <input id="create_birthdate" name="birthdate" type="date" value="<?php echo e($isCreateDialogOpen ? trim((string) ($_POST['birthdate'] ?? '')) : ''); ?>" required>
            </div>
            <div>
                <label for="create_mobile">Mobilnummer</label>
                <input id="create_mobile" name="mobile" value="<?php echo e($isCreateDialogOpen ? trim((string) ($_POST['mobile'] ?? '')) : ''); ?>">
            </div>
            <div>
                <label for="create_email">E-Mail</label>
                <input id="create_email" name="email" type="email" value="<?php echo e($isCreateDialogOpen ? trim((string) ($_POST['email'] ?? '')) : ''); ?>">
            </div>
            <div>
                <label for="create_street">Strasse + Hausnummer</label>
                <input id="create_street" name="street" value="<?php echo e($isCreateDialogOpen ? trim((string) ($_POST['street'] ?? '')) : ''); ?>">
            </div>
            <div>
                <label for="create_zip">PLZ</label>
                <input id="create_zip" name="zip" value="<?php echo e($isCreateDialogOpen ? trim((string) ($_POST['zip'] ?? '')) : ''); ?>">
            </div>
            <div>
                <label for="create_city">Ort</label>
                <input id="create_city" name="city" value="<?php echo e($isCreateDialogOpen ? trim((string) ($_POST['city'] ?? '')) : ''); ?>">
            </div>
            <div>
                <label for="create_mother_name">Mama Name</label>
                <input id="create_mother_name" name="mother_name" value="<?php echo e($isCreateDialogOpen ? trim((string) ($_POST['mother_name'] ?? '')) : ''); ?>">
            </div>
            <div>
                <label for="create_mother_mobile">Mama Handy</label>
                <input id="create_mother_mobile" name="mother_mobile" value="<?php echo e($isCreateDialogOpen ? trim((string) ($_POST['mother_mobile'] ?? '')) : ''); ?>">
            </div>
            <div>
                <label for="create_father_name">Papa Name</label>
                <input id="create_father_name" name="father_name" value="<?php echo e($isCreateDialogOpen ? trim((string) ($_POST['father_name'] ?? '')) : ''); ?>">
            </div>
            <div>
                <label for="create_father_mobile">Papa Handy</label>
                <input id="create_father_mobile" name="father_mobile" value="<?php echo e($isCreateDialogOpen ? trim((string) ($_POST['father_mobile'] ?? '')) : ''); ?>">
            </div>
        </div>

        <div>
            <label for="create_notes">Bemerkungen</label>
            <textarea id="create_notes" name="notes"><?php echo e($isCreateDialogOpen ? trim((string) ($_POST['notes'] ?? '')) : ''); ?></textarea>
        </div>

        <div class="inline-form" style="justify-content:flex-end">
            <button type="submit">Anlegen</button>
            <button type="button" class="btn-secondary" onclick="appCloseDialog('assistant-create-dialog')">Schliessen</button>
        </div>
    </form>
</dialog>

<div class="table-wrap" style="margin-top:14px">
    <table>
        <thead>
        <tr>
            <th>Name</th>
            <th>MitgliedsID</th>
            <th>Geburtsdatum</th>
            <th>Alter</th>
            <th>Gruppen</th>
            <th>Kontakt</th>
            <th>Aktionen</th>
        </tr>
        </thead>
        <tbody>
        <?php if ($assistants === []): ?>
            <tr>
                <td colspan="7">Keine Assistenten gefunden.</td>
            </tr>
        <?php else: ?>
            <?php foreach ($assistants as $assistant): ?>
                <?php
                $assistantId = (int) $assistant['id'];
                $editDialogId = 'assistant-edit-' . $assistantId;
                $isOpenEditDialog = $assistantDialogToOpen === $editDialogId && $postedEditId === $assistantId;
                $fullName = (string) $assistant['first_name'] . ' ' . (string) $assistant['last_name'];
                ?>
                <tr>
                    <td><?php echo e((string) $assistant['last_name'] . ', ' . $assistant['first_name']); ?></td>
                    <td><?php echo e((string) ($assistant['club_member_id'] ?? '')); ?></td>
                    <td><?php echo e((string) $assistant['birthdate']); ?></td>
                    <td><?php echo e((string) (calculate_age((string) $assistant['birthdate']) ?? '-')); ?></td>
                    <td><?php echo e((string) ($assistant['group_names'] ?? '')); ?></td>
                    <td><?php echo e((string) ($assistant['mobile'] ?? '')); ?><br><?php echo e((string) ($assistant['email'] ?? '')); ?></td>
                    <td>
                        <div class="inline-form">
                            <button type="button" class="btn btn-secondary" onclick="appOpenDialog('<?php echo e($editDialogId); ?>')">Bearbeiten</button>
                            <form method="post" onsubmit="return confirm('Assistent <?php echo e($fullName); ?> wirklich loeschen?');">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?php echo e((string) $assistantId); ?>">
                                <input type="hidden" name="selected_group_id" value="<?php echo e((string) $selectedGroupId); ?>">
                                <button type="submit" class="btn-danger">Loeschen</button>
                            </form>
                        </div>
                    </td>
                </tr>

                <dialog id="<?php echo e($editDialogId); ?>" class="form-card" <?php echo $isOpenEditDialog ? 'open' : ''; ?>>
                    <h3>Assistent bearbeiten</h3>
                    <?php if ($isOpenEditDialog): ?>
                        <?php foreach ($errors as $error): ?>
                            <div class="flash flash-error"><?php echo e($error); ?></div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <form method="post">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="id" value="<?php echo e((string) $assistantId); ?>">
                        <input type="hidden" name="selected_group_id" value="<?php echo e((string) $selectedGroupId); ?>">

                        <div class="two-col">
                            <div>
                                <label for="edit_club_member_id_<?php echo e((string) $assistantId); ?>">VereinsMitgliedsID</label>
                                <input
                                    id="edit_club_member_id_<?php echo e((string) $assistantId); ?>"
                                    name="club_member_id"
                                    value="<?php echo e($isOpenEditDialog ? trim((string) ($_POST['club_member_id'] ?? '')) : (string) ($assistant['club_member_id'] ?? '')); ?>"
                                >
                            </div>
                            <div>
                                <label for="edit_first_name_<?php echo e((string) $assistantId); ?>">Vorname *</label>
                                <input
                                    id="edit_first_name_<?php echo e((string) $assistantId); ?>"
                                    name="first_name"
                                    value="<?php echo e($isOpenEditDialog ? trim((string) ($_POST['first_name'] ?? '')) : (string) $assistant['first_name']); ?>"
                                    required
                                >
                            </div>
                            <div>
                                <label for="edit_last_name_<?php echo e((string) $assistantId); ?>">Nachname *</label>
                                <input
                                    id="edit_last_name_<?php echo e((string) $assistantId); ?>"
                                    name="last_name"
                                    value="<?php echo e($isOpenEditDialog ? trim((string) ($_POST['last_name'] ?? '')) : (string) $assistant['last_name']); ?>"
                                    required
                                >
                            </div>
                            <div>
                                <label for="edit_birthdate_<?php echo e((string) $assistantId); ?>">Geburtsdatum *</label>
                                <input
                                    id="edit_birthdate_<?php echo e((string) $assistantId); ?>"
                                    name="birthdate"
                                    type="date"
                                    value="<?php echo e($isOpenEditDialog ? trim((string) ($_POST['birthdate'] ?? '')) : (string) $assistant['birthdate']); ?>"
                                    required
                                >
                            </div>
                            <div>
                                <label for="edit_mobile_<?php echo e((string) $assistantId); ?>">Mobilnummer</label>
                                <input
                                    id="edit_mobile_<?php echo e((string) $assistantId); ?>"
                                    name="mobile"
                                    value="<?php echo e($isOpenEditDialog ? trim((string) ($_POST['mobile'] ?? '')) : (string) ($assistant['mobile'] ?? '')); ?>"
                                >
                            </div>
                            <div>
                                <label for="edit_email_<?php echo e((string) $assistantId); ?>">E-Mail</label>
                                <input
                                    id="edit_email_<?php echo e((string) $assistantId); ?>"
                                    name="email"
                                    type="email"
                                    value="<?php echo e($isOpenEditDialog ? trim((string) ($_POST['email'] ?? '')) : (string) ($assistant['email'] ?? '')); ?>"
                                >
                            </div>
                            <div>
                                <label for="edit_street_<?php echo e((string) $assistantId); ?>">Strasse + Hausnummer</label>
                                <input
                                    id="edit_street_<?php echo e((string) $assistantId); ?>"
                                    name="street"
                                    value="<?php echo e($isOpenEditDialog ? trim((string) ($_POST['street'] ?? '')) : (string) ($assistant['street'] ?? '')); ?>"
                                >
                            </div>
                            <div>
                                <label for="edit_zip_<?php echo e((string) $assistantId); ?>">PLZ</label>
                                <input
                                    id="edit_zip_<?php echo e((string) $assistantId); ?>"
                                    name="zip"
                                    value="<?php echo e($isOpenEditDialog ? trim((string) ($_POST['zip'] ?? '')) : (string) ($assistant['zip'] ?? '')); ?>"
                                >
                            </div>
                            <div>
                                <label for="edit_city_<?php echo e((string) $assistantId); ?>">Ort</label>
                                <input
                                    id="edit_city_<?php echo e((string) $assistantId); ?>"
                                    name="city"
                                    value="<?php echo e($isOpenEditDialog ? trim((string) ($_POST['city'] ?? '')) : (string) ($assistant['city'] ?? '')); ?>"
                                >
                            </div>
                            <div>
                                <label for="edit_mother_name_<?php echo e((string) $assistantId); ?>">Mama Name</label>
                                <input
                                    id="edit_mother_name_<?php echo e((string) $assistantId); ?>"
                                    name="mother_name"
                                    value="<?php echo e($isOpenEditDialog ? trim((string) ($_POST['mother_name'] ?? '')) : (string) ($assistant['mother_name'] ?? '')); ?>"
                                >
                            </div>
                            <div>
                                <label for="edit_mother_mobile_<?php echo e((string) $assistantId); ?>">Mama Handy</label>
                                <input
                                    id="edit_mother_mobile_<?php echo e((string) $assistantId); ?>"
                                    name="mother_mobile"
                                    value="<?php echo e($isOpenEditDialog ? trim((string) ($_POST['mother_mobile'] ?? '')) : (string) ($assistant['mother_mobile'] ?? '')); ?>"
                                >
                            </div>
                            <div>
                                <label for="edit_father_name_<?php echo e((string) $assistantId); ?>">Papa Name</label>
                                <input
                                    id="edit_father_name_<?php echo e((string) $assistantId); ?>"
                                    name="father_name"
                                    value="<?php echo e($isOpenEditDialog ? trim((string) ($_POST['father_name'] ?? '')) : (string) ($assistant['father_name'] ?? '')); ?>"
                                >
                            </div>
                            <div>
                                <label for="edit_father_mobile_<?php echo e((string) $assistantId); ?>">Papa Handy</label>
                                <input
                                    id="edit_father_mobile_<?php echo e((string) $assistantId); ?>"
                                    name="father_mobile"
                                    value="<?php echo e($isOpenEditDialog ? trim((string) ($_POST['father_mobile'] ?? '')) : (string) ($assistant['father_mobile'] ?? '')); ?>"
                                >
                            </div>
                        </div>

                        <div>
                            <label for="edit_notes_<?php echo e((string) $assistantId); ?>">Bemerkungen</label>
                            <textarea id="edit_notes_<?php echo e((string) $assistantId); ?>" name="notes"><?php echo e($isOpenEditDialog ? trim((string) ($_POST['notes'] ?? '')) : (string) ($assistant['notes'] ?? '')); ?></textarea>
                        </div>

                        <div class="inline-form" style="justify-content:flex-end">
                            <button type="submit">Speichern</button>
                            <button type="button" class="btn-secondary" onclick="appCloseDialog('<?php echo e($editDialogId); ?>')">Schliessen</button>
                        </div>
                    </form>
                </dialog>
            <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>
</div>
<?php if ($assistantDialogToOpen !== null): ?>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            appOpenDialog('<?php echo e($assistantDialogToOpen); ?>');
        });
    </script>
<?php endif; ?>
<?php render_footer(); ?>
