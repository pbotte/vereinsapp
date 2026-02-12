<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login(['geschaeftsstelle', 'uebungsleiter', 'assistent']);
$pdo = db();
$errors = [];
$manualErrors = [];
$manualDuplicate = null;
$manualDialogOpen = false;
$athleteEditErrors = [];
$athleteEditDialogId = null;
$groupEditErrors = [];
$groupEditDialogId = null;
$groupCrudDialogToOpen = null;
$assistantManageErrors = [];
$assistantDialogToOpen = null;
$assistantDuplicate = null;
$manualAllowedGroupIds = allowed_group_ids_for_user($pdo, $user);
$manualGroups = [];
$canManageAssistants = in_array($user['role'], ['uebungsleiter', 'geschaeftsstelle'], true);
$assistantAuditSource = 'groups_' . (string) $user['role'];
$canManageCoaches = $user['role'] === 'geschaeftsstelle';

function normalize_group_whatsapp_join_url(string $rawUrl): ?string
{
    $url = trim($rawUrl);
    if ($url === '') {
        return null;
    }

    $isValidUrl = filter_var($url, FILTER_VALIDATE_URL) !== false;
    $scheme = (string) parse_url($url, PHP_URL_SCHEME);
    if (!$isValidUrl || !in_array(strtolower($scheme), ['http', 'https'], true)) {
        throw new RuntimeException('WhatsApp-Beitritts-Link muss eine gültige URL mit http:// oder https:// sein.');
    }

    return $url;
}

if ($manualAllowedGroupIds !== []) {
    $manualPlaceholders = implode(',', array_fill(0, count($manualAllowedGroupIds), '?'));
    $manualGroupStmt = $pdo->prepare("SELECT id, name FROM training_groups WHERE id IN ({$manualPlaceholders}) ORDER BY name");
    $manualGroupStmt->execute($manualAllowedGroupIds);
    $manualGroups = $manualGroupStmt->fetchAll();
}

if (request_is_post() && (string) ($_POST['action'] ?? '') === 'create_or_attach') {
    verify_csrf_or_fail();

    try {
        $groupId = (int) ($_POST['group_id'] ?? 0);
        if (!in_array($groupId, $manualAllowedGroupIds, true)) {
            throw new RuntimeException('Keine Berechtigung für diese Gruppe.');
        }

        $existingAthleteId = (int) ($_POST['existing_athlete_id'] ?? 0);
        if ($existingAthleteId > 0) {
            $wasAttached = attach_athlete_to_group($pdo, $existingAthleteId, $groupId);
            if ($wasAttached) {
                audit_log('create', 'athlete_group_membership', $existingAthleteId, ['group_id' => $groupId, 'source' => 'manual_existing']);
                set_flash('success', 'Bestehender Sportler wurde der Gruppe zugeordnet.');
            } else {
                set_flash('success', 'Sportler war bereits in der Gruppe aktiv.');
            }
            redirect('groups.php?group_id=' . $groupId);
        }

        $firstName = trim((string) ($_POST['first_name'] ?? ''));
        $lastName = trim((string) ($_POST['last_name'] ?? ''));
        $birthdate = trim((string) ($_POST['birthdate'] ?? ''));

        if ($firstName === '' || $lastName === '' || $birthdate === '') {
            throw new RuntimeException('Vorname, Nachname und Geburtsdatum sind Pflicht.');
        }

        $dupStmt = $pdo->prepare(
            'SELECT * FROM athletes
             WHERE LOWER(first_name) = :first_name
               AND LOWER(last_name) = :last_name
               AND birthdate = :birthdate
             LIMIT 1'
        );
        $dupStmt->execute([
            'first_name' => normalize_name($firstName),
            'last_name' => normalize_name($lastName),
            'birthdate' => $birthdate,
        ]);
        $found = $dupStmt->fetch();

        if ($found) {
            $manualDuplicate = $found;
            $manualDialogOpen = true;
            $manualErrors[] = 'Duplikat erkannt: Sportler bereits angelegt, soll er verwendet werden?';
        } else {
            $turnIdInput = trim((string) ($_POST['turn_id'] ?? ''));
            $turnId = null;
            if ($turnIdInput !== '') {
                if (!is_valid_turn_id($turnIdInput)) {
                    throw new RuntimeException('TurnID ungültig. Erlaubt sind 1-16 Zeichen [A-Za-z0-9].');
                }
                $existsStmt = $pdo->prepare('SELECT id FROM athletes WHERE turn_id = :turn_id LIMIT 1');
                $existsStmt->execute(['turn_id' => $turnIdInput]);
                if ($existsStmt->fetchColumn()) {
                    throw new RuntimeException('TurnID existiert bereits.');
                }
                $turnId = $turnIdInput;
            }

            $insert = $pdo->prepare(
                'INSERT INTO athletes (
                    turn_id, club_member_id, password_hash, must_change_password, first_name, last_name, birthdate,
                    street, zip, city, mobile, email, notes, mother_name, mother_mobile, father_name, father_mobile
                ) VALUES (
                    :turn_id, NULL, :password_hash, 1, :first_name, :last_name, :birthdate,
                    :street, :zip, :city, :mobile, :email, :notes, :mother_name, :mother_mobile, :father_name, :father_mobile
                )'
            );
            $insert->execute([
                'turn_id' => $turnId,
                'password_hash' => password_hash(birthdate_password($birthdate), PASSWORD_DEFAULT),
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
            ]);

            $athleteId = (int) $pdo->lastInsertId();
            attach_athlete_to_group($pdo, $athleteId, $groupId);

            audit_log('create', 'athlete', $athleteId, ['source' => 'manual']);
            audit_log('create', 'athlete_group_membership', $athleteId, ['group_id' => $groupId, 'source' => 'manual_new']);

            $message = 'Sportler wurde angelegt. ';
            if ($turnId !== null) {
                $message .= 'TurnID: ' . $turnId . ' | ';
            }
            $message .= 'Initialpasswort: ' . birthdate_password($birthdate);
            set_flash('success', $message);
            redirect('groups.php?group_id=' . $groupId);
        }
    } catch (Throwable $e) {
        $manualDialogOpen = true;
        $manualErrors[] = $e->getMessage();
    }
}

if (request_is_post() && (string) ($_POST['action'] ?? '') === 'update_athlete') {
    verify_csrf_or_fail();

    $groupId = (int) ($_POST['group_id'] ?? 0);
    $athleteId = (int) ($_POST['athlete_id'] ?? 0);
    $athleteEditDialogId = 'athlete-edit-' . $groupId . '-' . $athleteId;

    try {
        if (!in_array($user['role'], ['geschaeftsstelle', 'uebungsleiter'], true)) {
            throw new RuntimeException('Keine Berechtigung zum Bearbeiten von Sportlern.');
        }
        if (!in_array($groupId, $manualAllowedGroupIds, true)) {
            throw new RuntimeException('Keine Berechtigung für diese Gruppe.');
        }
        if ($athleteId < 1) {
            throw new RuntimeException('Ungültiger Sportler.');
        }

        $membershipStmt = $pdo->prepare(
            'SELECT id FROM athlete_group_memberships
             WHERE athlete_id = :athlete_id AND group_id = :group_id AND left_at IS NULL
             LIMIT 1'
        );
        $membershipStmt->execute([
            'athlete_id' => $athleteId,
            'group_id' => $groupId,
        ]);
        if (!$membershipStmt->fetchColumn()) {
            throw new RuntimeException('Sportler ist in dieser Gruppe nicht aktiv.');
        }

        $currentStmt = $pdo->prepare('SELECT * FROM athletes WHERE id = :id LIMIT 1');
        $currentStmt->execute(['id' => $athleteId]);
        $currentAthlete = $currentStmt->fetch();
        if (!$currentAthlete) {
            throw new RuntimeException('Sportler wurde nicht gefunden.');
        }

        $firstName = trim((string) ($_POST['first_name'] ?? ''));
        $lastName = trim((string) ($_POST['last_name'] ?? ''));
        $birthdate = trim((string) ($_POST['birthdate'] ?? ''));
        if ($firstName === '' || $lastName === '' || $birthdate === '') {
            throw new RuntimeException('Vorname, Nachname und Geburtsdatum sind Pflicht.');
        }

        $turnIdInput = trim((string) ($_POST['turn_id'] ?? ''));
        $turnId = $turnIdInput === '' ? null : $turnIdInput;
        if ($turnId !== null) {
            if (!is_valid_turn_id($turnId)) {
                throw new RuntimeException('TurnID ungültig. Erlaubt sind 1-16 Zeichen [A-Za-z0-9].');
            }
            $dupTurnStmt = $pdo->prepare('SELECT id FROM athletes WHERE turn_id = :turn_id AND id <> :id LIMIT 1');
            $dupTurnStmt->execute([
                'turn_id' => $turnId,
                'id' => $athleteId,
            ]);
            if ($dupTurnStmt->fetchColumn()) {
                throw new RuntimeException('TurnID ist bereits vergeben.');
            }
        }

        $values = [
            'turn_id' => $turnId,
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

        if ($user['role'] === 'geschaeftsstelle') {
            $values['club_member_id'] = trim((string) ($_POST['club_member_id'] ?? '')) ?: null;
        }

        $setParts = [];
        foreach (array_keys($values) as $field) {
            $setParts[] = $field . ' = :' . $field;
        }
        $values['id'] = $athleteId;

        $updateSql = 'UPDATE athletes SET ' . implode(', ', $setParts) . ' WHERE id = :id';
        $updateStmt = $pdo->prepare($updateSql);
        $updateStmt->execute($values);

        audit_log('update', 'athlete', $athleteId, ['source' => 'groups', 'group_id' => $groupId]);
        set_flash('success', 'Sportlerdaten gespeichert.');
        redirect('groups.php?group_id=' . $groupId);
    } catch (Throwable $e) {
        $athleteEditErrors[] = $e->getMessage();
    }
}

if (request_is_post() && (string) ($_POST['action'] ?? '') === 'update_selected_group') {
    verify_csrf_or_fail();

    $groupId = (int) ($_POST['group_id'] ?? 0);
    $groupEditDialogId = 'group-edit-' . $groupId;

    try {
        if (!in_array($user['role'], ['uebungsleiter', 'geschaeftsstelle'], true)) {
            throw new RuntimeException('Keine Berechtigung zum Bearbeiten der Gruppe.');
        }
        if (!in_array($groupId, $manualAllowedGroupIds, true)) {
            throw new RuntimeException('Keine Berechtigung für diese Gruppe.');
        }

        $name = trim((string) ($_POST['name'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $whatsappJoinUrl = normalize_group_whatsapp_join_url((string) ($_POST['whatsapp_join_url'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('Gruppenname ist Pflicht.');
        }

        $duplicateStmt = $pdo->prepare('SELECT id FROM training_groups WHERE name = :name AND id <> :id LIMIT 1');
        $duplicateStmt->execute([
            'name' => $name,
            'id' => $groupId,
        ]);
        if ($duplicateStmt->fetchColumn()) {
            throw new RuntimeException('Der Gruppenname ist bereits vergeben.');
        }

        $updateStmt = $pdo->prepare(
            'UPDATE training_groups
             SET name = :name, description = :description, whatsapp_join_url = :whatsapp_join_url
             WHERE id = :id'
        );
        $updateStmt->execute([
            'name' => $name,
            'description' => $description === '' ? null : $description,
            'whatsapp_join_url' => $whatsappJoinUrl,
            'id' => $groupId,
        ]);

        audit_log('update', 'group', $groupId, ['source' => 'groups_uebungsleiter']);
        set_flash('success', 'Gruppendaten gespeichert.');

        $redirectGroupId = (int) ($_POST['selected_group_id'] ?? $groupId);
        if (!in_array($redirectGroupId, $manualAllowedGroupIds, true)) {
            $redirectGroupId = $groupId;
        }
        redirect('groups.php?group_id=' . $redirectGroupId);
    } catch (Throwable $e) {
        $groupEditErrors[] = $e->getMessage();
    }
}

if (request_is_post() && (string) ($_POST['action'] ?? '') === 'create_assistant_and_assign') {
    verify_csrf_or_fail();

    $groupId = (int) ($_POST['group_id'] ?? 0);
    $assistantDialogToOpen = 'assistant-create-' . $groupId;

    try {
        if (!$canManageAssistants) {
            throw new RuntimeException('Keine Berechtigung zum Anlegen von Assistenten.');
        }
        if (!in_array($groupId, $manualAllowedGroupIds, true)) {
            throw new RuntimeException('Keine Berechtigung für diese Gruppe.');
        }

        $firstName = trim((string) ($_POST['first_name'] ?? ''));
        $lastName = trim((string) ($_POST['last_name'] ?? ''));
        $birthdate = trim((string) ($_POST['birthdate'] ?? ''));
        if ($firstName === '' || $lastName === '' || $birthdate === '') {
            throw new RuntimeException('Vorname, Nachname und Geburtsdatum sind Pflicht.');
        }

        $existingStmt = $pdo->prepare(
            'SELECT id, first_name, last_name, birthdate, mobile, email FROM assistants
             WHERE LOWER(first_name) = :first_name
               AND LOWER(last_name) = :last_name
               AND birthdate = :birthdate
             LIMIT 1'
        );
        $existingStmt->execute([
            'first_name' => normalize_name($firstName),
            'last_name' => normalize_name($lastName),
            'birthdate' => $birthdate,
        ]);
        $existingAssistant = $existingStmt->fetch();
        if ($existingAssistant) {
            $assistantDuplicate = [
                'group_id' => $groupId,
                'id' => (int) $existingAssistant['id'],
                'first_name' => (string) $existingAssistant['first_name'],
                'last_name' => (string) $existingAssistant['last_name'],
                'birthdate' => (string) $existingAssistant['birthdate'],
                'mobile' => (string) ($existingAssistant['mobile'] ?? ''),
                'email' => (string) ($existingAssistant['email'] ?? ''),
            ];
            $assistantManageErrors[] = 'Duplikat erkannt: Assistent bereits angelegt. Bestehenden Eintrag verwenden?';
        } else {
            $initialPassword = birthdate_password($birthdate);
            $insertAssistantStmt = $pdo->prepare(
                'INSERT INTO assistants (
                    club_member_id, password_hash, must_change_password, first_name, last_name, birthdate,
                    mobile, email, notes
                ) VALUES (
                    NULL, :password_hash, 1, :first_name, :last_name, :birthdate,
                    :mobile, :email, :notes
                )'
            );
            $insertAssistantStmt->execute([
                'password_hash' => password_hash($initialPassword, PASSWORD_DEFAULT),
                'first_name' => $firstName,
                'last_name' => $lastName,
                'birthdate' => $birthdate,
                'mobile' => trim((string) ($_POST['mobile'] ?? '')) ?: null,
                'email' => trim((string) ($_POST['email'] ?? '')) ?: null,
                'notes' => trim((string) ($_POST['notes'] ?? '')) ?: null,
            ]);
            $assistantId = (int) $pdo->lastInsertId();
            audit_log('create', 'assistant', $assistantId, ['source' => $assistantAuditSource]);
            $assignStmt = $pdo->prepare('INSERT IGNORE INTO group_assistants (group_id, assistant_id) VALUES (:group_id, :assistant_id)');
            $assignStmt->execute([
                'group_id' => $groupId,
                'assistant_id' => $assistantId,
            ]);
            audit_log('update', 'group_assistant_assignment_add', $groupId, ['assistant_id' => $assistantId, 'source' => $assistantAuditSource]);
            set_flash('success', 'Assistent wurde angelegt und zugeordnet. Initialpasswort: ' . $initialPassword);
            redirect('groups.php?group_id=' . $groupId);
        }
    } catch (Throwable $e) {
        $assistantManageErrors[] = $e->getMessage();
    }
}

if (request_is_post() && (string) ($_POST['action'] ?? '') === 'assign_detected_assistant_to_group') {
    verify_csrf_or_fail();

    $groupId = (int) ($_POST['group_id'] ?? 0);
    $assistantDialogToOpen = 'assistant-create-' . $groupId;

    try {
        if (!$canManageAssistants) {
            throw new RuntimeException('Keine Berechtigung zur Assistenten-Zuordnung.');
        }
        if (!in_array($groupId, $manualAllowedGroupIds, true)) {
            throw new RuntimeException('Keine Berechtigung für diese Gruppe.');
        }

        $assistantId = (int) ($_POST['assistant_id'] ?? 0);
        if ($assistantId < 1) {
            throw new RuntimeException('Ungültiger Assistent.');
        }

        $assistantExistsStmt = $pdo->prepare('SELECT id FROM assistants WHERE id = :id LIMIT 1');
        $assistantExistsStmt->execute(['id' => $assistantId]);
        if (!$assistantExistsStmt->fetchColumn()) {
            throw new RuntimeException('Assistent wurde nicht gefunden.');
        }

        $assignStmt = $pdo->prepare('INSERT IGNORE INTO group_assistants (group_id, assistant_id) VALUES (:group_id, :assistant_id)');
        $assignStmt->execute([
            'group_id' => $groupId,
            'assistant_id' => $assistantId,
        ]);

        audit_log('update', 'group_assistant_assignment_add', $groupId, ['assistant_id' => $assistantId, 'source' => $assistantAuditSource]);
        if ($assignStmt->rowCount() > 0) {
            set_flash('success', 'Bestehender Assistent wurde der Gruppe zugeordnet.');
        } else {
            set_flash('success', 'Assistent ist dieser Gruppe bereits zugeordnet.');
        }
        redirect('groups.php?group_id=' . $groupId);
    } catch (Throwable $e) {
        $assistantManageErrors[] = $e->getMessage();
    }
}

if (request_is_post() && (string) ($_POST['action'] ?? '') === 'assign_existing_assistant_to_group') {
    verify_csrf_or_fail();

    $groupId = (int) ($_POST['group_id'] ?? 0);
    $assistantDialogToOpen = 'assistant-assign-' . $groupId;

    try {
        if (!$canManageAssistants) {
            throw new RuntimeException('Keine Berechtigung zur Assistenten-Zuordnung.');
        }
        if (!in_array($groupId, $manualAllowedGroupIds, true)) {
            throw new RuntimeException('Keine Berechtigung für diese Gruppe.');
        }

        $assistantId = (int) ($_POST['assistant_id'] ?? 0);
        if ($assistantId < 1) {
            throw new RuntimeException('Bitte einen Assistenten auswählen.');
        }

        $assistantExistsStmt = $pdo->prepare('SELECT id FROM assistants WHERE id = :id LIMIT 1');
        $assistantExistsStmt->execute(['id' => $assistantId]);
        if (!$assistantExistsStmt->fetchColumn()) {
            throw new RuntimeException('Assistent wurde nicht gefunden.');
        }

        $assignStmt = $pdo->prepare('INSERT IGNORE INTO group_assistants (group_id, assistant_id) VALUES (:group_id, :assistant_id)');
        $assignStmt->execute([
            'group_id' => $groupId,
            'assistant_id' => $assistantId,
        ]);

        audit_log('update', 'group_assistant_assignment_add', $groupId, ['assistant_id' => $assistantId, 'source' => $assistantAuditSource]);
        set_flash('success', 'Assistent wurde der Gruppe zugeordnet.');
        redirect('groups.php?group_id=' . $groupId);
    } catch (Throwable $e) {
        $assistantManageErrors[] = $e->getMessage();
    }
}

if (request_is_post() && (string) ($_POST['action'] ?? '') === 'remove_assistant_from_group') {
    verify_csrf_or_fail();

    $groupId = (int) ($_POST['group_id'] ?? 0);

    try {
        if (!$canManageAssistants) {
            throw new RuntimeException('Keine Berechtigung zum Entfernen von Assistenten.');
        }
        if (!in_array($groupId, $manualAllowedGroupIds, true)) {
            throw new RuntimeException('Keine Berechtigung für diese Gruppe.');
        }

        $assistantId = (int) ($_POST['assistant_id'] ?? 0);
        if ($assistantId < 1) {
            throw new RuntimeException('Ungültiger Assistent.');
        }

        $deleteStmt = $pdo->prepare('DELETE FROM group_assistants WHERE group_id = :group_id AND assistant_id = :assistant_id');
        $deleteStmt->execute([
            'group_id' => $groupId,
            'assistant_id' => $assistantId,
        ]);

        audit_log('update', 'group_assistant_assignment_remove', $groupId, ['assistant_id' => $assistantId, 'source' => $assistantAuditSource]);
        set_flash('success', 'Assistent wurde aus der Gruppe entfernt.');
        redirect('groups.php?group_id=' . $groupId);
    } catch (Throwable $e) {
        set_flash('error', $e->getMessage());
        if ($groupId > 0 && in_array($groupId, $manualAllowedGroupIds, true)) {
            redirect('groups.php?group_id=' . $groupId);
        }
        redirect('groups.php');
    }
}

if (request_is_post() && (string) ($_POST['action'] ?? '') === 'add_coach_to_group') {
    verify_csrf_or_fail();

    $groupId = (int) ($_POST['group_id'] ?? 0);

    try {
        if (!$canManageCoaches) {
            throw new RuntimeException('Keine Berechtigung zur Übungsleiter-Zuordnung.');
        }
        if (!in_array($groupId, $manualAllowedGroupIds, true)) {
            throw new RuntimeException('Keine Berechtigung für diese Gruppe.');
        }

        $coachId = (int) ($_POST['coach_id'] ?? 0);
        if ($coachId < 1) {
            throw new RuntimeException('Bitte einen Übungsleiter auswählen.');
        }

        $coachExistsStmt = $pdo->prepare('SELECT id FROM coaches WHERE id = :id LIMIT 1');
        $coachExistsStmt->execute(['id' => $coachId]);
        if (!$coachExistsStmt->fetchColumn()) {
            throw new RuntimeException('Übungsleiter wurde nicht gefunden.');
        }

        $assignStmt = $pdo->prepare('INSERT IGNORE INTO group_coaches (group_id, coach_id) VALUES (:group_id, :coach_id)');
        $assignStmt->execute([
            'group_id' => $groupId,
            'coach_id' => $coachId,
        ]);

        audit_log('update', 'group_coach_assignment_add', $groupId, ['coach_id' => $coachId, 'source' => 'groups_geschaeftsstelle']);
        if ($assignStmt->rowCount() > 0) {
            set_flash('success', 'Übungsleiter wurde der Gruppe zugeordnet.');
        } else {
            set_flash('success', 'Übungsleiter ist dieser Gruppe bereits zugeordnet.');
        }
        redirect('groups.php?group_id=' . $groupId);
    } catch (Throwable $e) {
        set_flash('error', $e->getMessage());
        if ($groupId > 0 && in_array($groupId, $manualAllowedGroupIds, true)) {
            redirect('groups.php?group_id=' . $groupId);
        }
        redirect('groups.php');
    }
}

if (request_is_post() && (string) ($_POST['action'] ?? '') === 'remove_coach_from_group') {
    verify_csrf_or_fail();

    $groupId = (int) ($_POST['group_id'] ?? 0);

    try {
        if (!$canManageCoaches) {
            throw new RuntimeException('Keine Berechtigung zum Entfernen von Übungsleitern.');
        }
        if (!in_array($groupId, $manualAllowedGroupIds, true)) {
            throw new RuntimeException('Keine Berechtigung für diese Gruppe.');
        }

        $coachId = (int) ($_POST['coach_id'] ?? 0);
        if ($coachId < 1) {
            throw new RuntimeException('Ungültiger Übungsleiter.');
        }

        $deleteStmt = $pdo->prepare('DELETE FROM group_coaches WHERE group_id = :group_id AND coach_id = :coach_id');
        $deleteStmt->execute([
            'group_id' => $groupId,
            'coach_id' => $coachId,
        ]);

        audit_log('update', 'group_coach_assignment_remove', $groupId, ['coach_id' => $coachId, 'source' => 'groups_geschaeftsstelle']);
        set_flash('success', 'Übungsleiter wurde aus der Gruppe entfernt.');
        redirect('groups.php?group_id=' . $groupId);
    } catch (Throwable $e) {
        set_flash('error', $e->getMessage());
        if ($groupId > 0 && in_array($groupId, $manualAllowedGroupIds, true)) {
            redirect('groups.php?group_id=' . $groupId);
        }
        redirect('groups.php');
    }
}

function render_manual_athlete_dialog(array $manualGroups, array $manualErrors, ?array $manualDuplicate, bool $manualDialogOpen): void
{
    ?>
    <dialog id="manual-athlete-dialog" class="form-card">
        <h2>Manuelle Sportler-Aufnahme</h2>

        <?php foreach ($manualErrors as $manualError): ?>
            <div class="flash flash-error"><?php echo e($manualError); ?></div>
        <?php endforeach; ?>

        <form method="post">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="create_or_attach">
            <div class="two-col">
                <div>
                    <label for="manual_group_id">Gruppe *</label>
                    <select id="manual_group_id" name="group_id" required>
                        <?php foreach ($manualGroups as $manualGroup): ?>
                            <?php $selected = ((int) $manualGroup['id']) === (int) ($_POST['group_id'] ?? 0) ? 'selected' : ''; ?>
                            <option value="<?php echo e((string) $manualGroup['id']); ?>" <?php echo $selected; ?>>
                                <?php echo e((string) $manualGroup['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="manual_turn_id">TurnID (optional, max. 16)</label>
                    <input id="manual_turn_id" name="turn_id" value="<?php echo e((string) ($_POST['turn_id'] ?? '')); ?>">
                </div>
                <div>
                    <label for="manual_first_name">Vorname *</label>
                    <input id="manual_first_name" name="first_name" value="<?php echo e((string) ($_POST['first_name'] ?? '')); ?>" required>
                </div>
                <div>
                    <label for="manual_last_name">Nachname *</label>
                    <input id="manual_last_name" name="last_name" value="<?php echo e((string) ($_POST['last_name'] ?? '')); ?>" required>
                </div>
                <div>
                    <label for="manual_birthdate">Geburtsdatum *</label>
                    <input id="manual_birthdate" name="birthdate" type="date" value="<?php echo e((string) ($_POST['birthdate'] ?? '')); ?>" required>
                </div>
                <div>
                    <label for="manual_mobile">Mobilnummer</label>
                    <input id="manual_mobile" name="mobile" value="<?php echo e((string) ($_POST['mobile'] ?? '')); ?>">
                </div>
                <div>
                    <label for="manual_email">E-Mail</label>
                    <input id="manual_email" name="email" type="email" value="<?php echo e((string) ($_POST['email'] ?? '')); ?>">
                </div>
                <div>
                    <label for="manual_street">Straße + Hausnummer</label>
                    <input id="manual_street" name="street" value="<?php echo e((string) ($_POST['street'] ?? '')); ?>">
                </div>
                <div>
                    <label for="manual_zip">PLZ</label>
                    <input id="manual_zip" name="zip" value="<?php echo e((string) ($_POST['zip'] ?? '')); ?>">
                </div>
                <div>
                    <label for="manual_city">Ort</label>
                    <input id="manual_city" name="city" value="<?php echo e((string) ($_POST['city'] ?? '')); ?>">
                </div>
                <div>
                    <label for="manual_mother_name">Mama Name</label>
                    <input id="manual_mother_name" name="mother_name" value="<?php echo e((string) ($_POST['mother_name'] ?? '')); ?>">
                </div>
                <div>
                    <label for="manual_mother_mobile">Mama Handy</label>
                    <input id="manual_mother_mobile" name="mother_mobile" value="<?php echo e((string) ($_POST['mother_mobile'] ?? '')); ?>">
                </div>
                <div>
                    <label for="manual_father_name">Papa Name</label>
                    <input id="manual_father_name" name="father_name" value="<?php echo e((string) ($_POST['father_name'] ?? '')); ?>">
                </div>
                <div>
                    <label for="manual_father_mobile">Papa Handy</label>
                    <input id="manual_father_mobile" name="father_mobile" value="<?php echo e((string) ($_POST['father_mobile'] ?? '')); ?>">
                </div>
            </div>
            <div>
                <label for="manual_notes">Bemerkungen</label>
                <textarea id="manual_notes" name="notes"><?php echo e((string) ($_POST['notes'] ?? '')); ?></textarea>
            </div>

            <div class="inline-form" style="justify-content:flex-end">
                <button type="submit" <?php echo $manualGroups === [] ? 'disabled' : ''; ?>>Sportler anlegen und zuordnen</button>
                <button type="button" class="btn-secondary" onclick="appCloseDialog('manual-athlete-dialog')">Schließen</button>
            </div>
        </form>

        <?php if ($manualDuplicate !== null): ?>
            <div class="form-card" style="margin-top:14px">
                <h3>Duplikat erkannt</h3>
                <p>Sportler bereits angelegt, soll er verwendet werden?</p>
                <p>
                    <strong><?php echo e((string) $manualDuplicate['last_name'] . ', ' . $manualDuplicate['first_name']); ?></strong>
                    (<?php echo e((string) $manualDuplicate['birthdate']); ?>)
                </p>
                <form method="post" class="inline-form">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="create_or_attach">
                    <input type="hidden" name="group_id" value="<?php echo e((string) ($_POST['group_id'] ?? '0')); ?>">
                    <input type="hidden" name="existing_athlete_id" value="<?php echo e((string) $manualDuplicate['id']); ?>">
                    <button type="submit" <?php echo $manualGroups === [] ? 'disabled' : ''; ?>>Bestehenden Sportler verwenden</button>
                </form>
            </div>
        <?php endif; ?>
    </dialog>

    <?php if ($manualDialogOpen): ?>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                appOpenDialog('manual-athlete-dialog');
            });
        </script>
    <?php endif;
}

function athlete_edit_dialog_id(int $groupId, int $athleteId): string
{
    return 'athlete-edit-' . $groupId . '-' . $athleteId;
}

function athlete_edit_field_value(array $athlete, string $field, ?string $athleteEditDialogId, string $dialogId): string
{
    if ($athleteEditDialogId === $dialogId && isset($_POST[$field])) {
        return trim((string) $_POST[$field]);
    }
    return (string) ($athlete[$field] ?? '');
}

function render_athlete_edit_dialog(
    array $athlete,
    int $groupId,
    array $user,
    array $athleteEditErrors,
    ?string $athleteEditDialogId
): void {
    if (!in_array($user['role'], ['geschaeftsstelle', 'uebungsleiter'], true)) {
        return;
    }

    $athleteId = (int) $athlete['id'];
    $dialogId = athlete_edit_dialog_id($groupId, $athleteId);
    $isOpenDialog = $athleteEditDialogId === $dialogId;
    $clubMemberValue = $user['role'] === 'geschaeftsstelle'
        ? athlete_edit_field_value($athlete, 'club_member_id', $athleteEditDialogId, $dialogId)
        : (string) ($athlete['club_member_id'] ?? '');
    ?>
    <dialog id="<?php echo e($dialogId); ?>" class="form-card">
        <h3>Sportler bearbeiten</h3>

        <?php if ($isOpenDialog): ?>
            <?php foreach ($athleteEditErrors as $athleteEditError): ?>
                <div class="flash flash-error"><?php echo e($athleteEditError); ?></div>
            <?php endforeach; ?>
        <?php endif; ?>

        <form method="post">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="update_athlete">
            <input type="hidden" name="group_id" value="<?php echo e((string) $groupId); ?>">
            <input type="hidden" name="athlete_id" value="<?php echo e((string) $athleteId); ?>">

            <div class="two-col">
                <div>
                    <label for="edit_first_name_<?php echo e((string) $dialogId); ?>">Vorname *</label>
                    <input id="edit_first_name_<?php echo e((string) $dialogId); ?>" name="first_name" value="<?php echo e(athlete_edit_field_value($athlete, 'first_name', $athleteEditDialogId, $dialogId)); ?>" required>
                </div>
                <div>
                    <label for="edit_last_name_<?php echo e((string) $dialogId); ?>">Nachname *</label>
                    <input id="edit_last_name_<?php echo e((string) $dialogId); ?>" name="last_name" value="<?php echo e(athlete_edit_field_value($athlete, 'last_name', $athleteEditDialogId, $dialogId)); ?>" required>
                </div>
                <div>
                    <label for="edit_birthdate_<?php echo e((string) $dialogId); ?>">Geburtsdatum *</label>
                    <input id="edit_birthdate_<?php echo e((string) $dialogId); ?>" name="birthdate" type="date" value="<?php echo e(athlete_edit_field_value($athlete, 'birthdate', $athleteEditDialogId, $dialogId)); ?>" required>
                </div>
                <div>
                    <label for="edit_turn_id_<?php echo e((string) $dialogId); ?>">TurnID (optional)</label>
                    <input id="edit_turn_id_<?php echo e((string) $dialogId); ?>" name="turn_id" maxlength="16" value="<?php echo e(athlete_edit_field_value($athlete, 'turn_id', $athleteEditDialogId, $dialogId)); ?>">
                </div>
                <div>
                    <label for="edit_mobile_<?php echo e((string) $dialogId); ?>">Mobilnummer</label>
                    <input id="edit_mobile_<?php echo e((string) $dialogId); ?>" name="mobile" value="<?php echo e(athlete_edit_field_value($athlete, 'mobile', $athleteEditDialogId, $dialogId)); ?>">
                </div>
                <div>
                    <label for="edit_email_<?php echo e((string) $dialogId); ?>">E-Mail</label>
                    <input id="edit_email_<?php echo e((string) $dialogId); ?>" name="email" type="email" value="<?php echo e(athlete_edit_field_value($athlete, 'email', $athleteEditDialogId, $dialogId)); ?>">
                </div>
                <div>
                    <label for="edit_street_<?php echo e((string) $dialogId); ?>">Straße + Hausnummer</label>
                    <input id="edit_street_<?php echo e((string) $dialogId); ?>" name="street" value="<?php echo e(athlete_edit_field_value($athlete, 'street', $athleteEditDialogId, $dialogId)); ?>">
                </div>
                <div>
                    <label for="edit_zip_<?php echo e((string) $dialogId); ?>">PLZ</label>
                    <input id="edit_zip_<?php echo e((string) $dialogId); ?>" name="zip" value="<?php echo e(athlete_edit_field_value($athlete, 'zip', $athleteEditDialogId, $dialogId)); ?>">
                </div>
                <div>
                    <label for="edit_city_<?php echo e((string) $dialogId); ?>">Ort</label>
                    <input id="edit_city_<?php echo e((string) $dialogId); ?>" name="city" value="<?php echo e(athlete_edit_field_value($athlete, 'city', $athleteEditDialogId, $dialogId)); ?>">
                </div>
                <div>
                    <label for="edit_mother_name_<?php echo e((string) $dialogId); ?>">Mama Name</label>
                    <input id="edit_mother_name_<?php echo e((string) $dialogId); ?>" name="mother_name" value="<?php echo e(athlete_edit_field_value($athlete, 'mother_name', $athleteEditDialogId, $dialogId)); ?>">
                </div>
                <div>
                    <label for="edit_mother_mobile_<?php echo e((string) $dialogId); ?>">Mama Handy</label>
                    <input id="edit_mother_mobile_<?php echo e((string) $dialogId); ?>" name="mother_mobile" value="<?php echo e(athlete_edit_field_value($athlete, 'mother_mobile', $athleteEditDialogId, $dialogId)); ?>">
                </div>
                <div>
                    <label for="edit_father_name_<?php echo e((string) $dialogId); ?>">Papa Name</label>
                    <input id="edit_father_name_<?php echo e((string) $dialogId); ?>" name="father_name" value="<?php echo e(athlete_edit_field_value($athlete, 'father_name', $athleteEditDialogId, $dialogId)); ?>">
                </div>
                <div>
                    <label for="edit_father_mobile_<?php echo e((string) $dialogId); ?>">Papa Handy</label>
                    <input id="edit_father_mobile_<?php echo e((string) $dialogId); ?>" name="father_mobile" value="<?php echo e(athlete_edit_field_value($athlete, 'father_mobile', $athleteEditDialogId, $dialogId)); ?>">
                </div>
                <div>
                    <label for="edit_club_member_id_<?php echo e((string) $dialogId); ?>">VereinsMitgliedsID</label>
                    <input
                        id="edit_club_member_id_<?php echo e((string) $dialogId); ?>"
                        name="club_member_id"
                        value="<?php echo e($clubMemberValue); ?>"
                        <?php echo $user['role'] === 'geschaeftsstelle' ? '' : 'readonly'; ?>
                    >
                    <?php if ($user['role'] !== 'geschaeftsstelle'): ?>
                        <small>Kann nur durch Geschäftsstelle bearbeitet werden.</small>
                    <?php endif; ?>
                </div>
            </div>

            <div>
                <label for="edit_notes_<?php echo e((string) $dialogId); ?>">Bemerkungen</label>
                <textarea id="edit_notes_<?php echo e((string) $dialogId); ?>" name="notes"><?php echo e(athlete_edit_field_value($athlete, 'notes', $athleteEditDialogId, $dialogId)); ?></textarea>
            </div>

            <div class="inline-form" style="justify-content:flex-end">
                <button type="submit">Speichern</button>
                <button type="button" class="btn-secondary" onclick="appCloseDialog('<?php echo e($dialogId); ?>')">Schließen</button>
            </div>
        </form>
    </dialog>
    <?php
}

if ($user['role'] === 'geschaeftsstelle' && request_is_post()) {
    $action = (string) ($_POST['action'] ?? '');
    if (!in_array($action, ['create_group', 'delete_group'], true)) {
        $action = '';
    } else {
        verify_csrf_or_fail();
    }

    try {
        if ($action === 'create_group') {
            $name = trim((string) ($_POST['name'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));
            $whatsappJoinUrl = normalize_group_whatsapp_join_url((string) ($_POST['whatsapp_join_url'] ?? ''));
            if ($name === '') {
                throw new RuntimeException('Gruppenname ist Pflicht.');
            }

            $stmt = $pdo->prepare(
                'INSERT INTO training_groups (name, description, whatsapp_join_url)
                 VALUES (:name, :description, :whatsapp_join_url)'
            );
            $stmt->execute([
                'name' => $name,
                'description' => $description === '' ? null : $description,
                'whatsapp_join_url' => $whatsappJoinUrl,
            ]);
            audit_log('create', 'group', (int) $pdo->lastInsertId());
            set_flash('success', 'Gruppe angelegt.');
            redirect('groups.php');
        }

        if ($action === 'delete_group') {
            $groupId = (int) ($_POST['group_id'] ?? 0);
            if ($groupId < 1) {
                throw new RuntimeException('Ungültige Gruppe.');
            }

            $stmt = $pdo->prepare('SELECT COUNT(*) FROM athlete_group_memberships WHERE group_id = :group_id AND left_at IS NULL');
            $stmt->execute(['group_id' => $groupId]);
            $activeCount = (int) $stmt->fetchColumn();
            if ($activeCount > 0) {
                throw new RuntimeException('Löschen nicht möglich: Gruppe hat aktive Teilnehmer.');
            }

            $stmt = $pdo->prepare('DELETE FROM training_groups WHERE id = :id');
            $stmt->execute(['id' => $groupId]);
            audit_log('delete', 'group', $groupId);
            set_flash('success', 'Gruppe gelöscht.');
            redirect('groups.php');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($action === 'create_group') {
            $groupCrudDialogToOpen = 'group-create-dialog';
        } elseif ($action === 'delete_group') {
            $groupCrudDialogToOpen = 'group-delete-dialog';
        }
        $errors[] = $e->getMessage();
    }
}

$allowedGroupIds = allowed_group_ids_for_user($pdo, $user);
if ($allowedGroupIds === [] && $user['role'] !== 'geschaeftsstelle') {
    render_header('Gruppen', $user);
    echo '<div class="flash flash-error">Es sind aktuell keine Gruppen zugeordnet.</div>';
    render_footer();
    return;
}

$groups = [];
if ($allowedGroupIds !== []) {
    $placeholders = implode(',', array_fill(0, count($allowedGroupIds), '?'));
    $stmt = $pdo->prepare("SELECT id, name, description, whatsapp_join_url FROM training_groups WHERE id IN ({$placeholders}) ORDER BY name");
    $stmt->execute($allowedGroupIds);
    $groups = $stmt->fetchAll();
}

render_header($user['role'] === 'geschaeftsstelle' ? 'Gruppen' : 'Meine Gruppen', $user);

$selectedGroupId = (int) ($_GET['group_id'] ?? 0);
if ($selectedGroupId < 1 && request_is_post()) {
    $selectedGroupId = (int) ($_POST['group_id'] ?? 0);
}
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
        $selectedGroupId = (int) ($groups[0]['id'] ?? 0);
    }
}

$visibleGroups = [];
foreach ($groups as $groupItem) {
    if ((int) $groupItem['id'] === $selectedGroupId) {
        $visibleGroups[] = $groupItem;
        break;
    }
}
?>
<?php if ($showGroupPicker || $user['role'] === 'geschaeftsstelle'): ?>
    <div class="form-card" style="margin-bottom:14px">
        <form method="get" class="inline-form">
            <label for="group_id_filter">Gruppe anzeigen</label>
            <select id="group_id_filter" name="group_id" onchange="this.form.submit()">
                <?php if ($groups === []): ?>
                    <option value="0">Keine Gruppen vorhanden</option>
                <?php else: ?>
                    <?php foreach ($groups as $groupOption): ?>
                        <option value="<?php echo e((string) $groupOption['id']); ?>" <?php echo ((int) $groupOption['id'] === $selectedGroupId) ? 'selected' : ''; ?>>
                            <?php echo e((string) $groupOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                <?php endif; ?>
            </select>
            <?php if ($user['role'] === 'geschaeftsstelle'): ?>
                <div class="inline-form" style="margin-left:auto">
                    <button type="button" class="btn-secondary" onclick="appOpenDialog('group-create-dialog')">Neue Gruppe anlegen</button>
                    <button type="button" class="btn-secondary" onclick="appOpenDialog('group-delete-dialog')" <?php echo $selectedGroupId > 0 ? '' : 'disabled'; ?>>Gruppe löschen</button>
                </div>
            <?php endif; ?>
        </form>
    </div>
<?php endif; ?>

<?php if ($user['role'] === 'geschaeftsstelle'): ?>
    <dialog id="group-create-dialog" class="form-card" <?php echo $groupCrudDialogToOpen === 'group-create-dialog' ? 'open' : ''; ?>>
        <h3>Neue Gruppe anlegen</h3>
        <form method="post">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="create_group">
            <label for="create_group_name_top">Gruppenname *</label>
            <input id="create_group_name_top" name="name" value="<?php echo e((string) ($_POST['name'] ?? '')); ?>" required>
            <label for="create_group_description_top">Beschreibung</label>
            <textarea id="create_group_description_top" name="description"><?php echo e((string) ($_POST['description'] ?? '')); ?></textarea>
            <label for="create_group_whatsapp_top">WhatsApp-Beitritts-Link</label>
            <input
                id="create_group_whatsapp_top"
                name="whatsapp_join_url"
                type="url"
                placeholder="https://chat.whatsapp.com/..."
                value="<?php echo e((string) ($_POST['whatsapp_join_url'] ?? '')); ?>"
            >
            <div class="inline-form" style="justify-content:flex-end">
                <button type="submit">Anlegen</button>
                <button type="button" class="btn-secondary" onclick="appCloseDialog('group-create-dialog')">Schließen</button>
            </div>
        </form>
    </dialog>

    <dialog id="group-delete-dialog" class="form-card" <?php echo $groupCrudDialogToOpen === 'group-delete-dialog' ? 'open' : ''; ?>>
        <h3>Gruppe löschen</h3>
        <?php if ($selectedGroupId > 0): ?>
            <?php
            $selectedGroupName = '';
            foreach ($groups as $groupOption) {
                if ((int) $groupOption['id'] === $selectedGroupId) {
                    $selectedGroupName = (string) $groupOption['name'];
                    break;
                }
            }
            ?>
            <p>Ausgewählte Gruppe: <strong><?php echo e($selectedGroupName); ?></strong></p>
            <form method="post" onsubmit="return confirm('Gruppe wirklich löschen?');">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="delete_group">
                <input type="hidden" name="group_id" value="<?php echo e((string) $selectedGroupId); ?>">
                <div class="inline-form" style="justify-content:flex-end">
                    <button type="submit" class="btn-danger">Löschen</button>
                    <button type="button" class="btn-secondary" onclick="appCloseDialog('group-delete-dialog')">Schließen</button>
                </div>
            </form>
        <?php else: ?>
            <p class="muted">Keine Gruppe ausgewählt.</p>
            <div class="inline-form" style="justify-content:flex-end">
                <button type="button" class="btn-secondary" onclick="appCloseDialog('group-delete-dialog')">Schließen</button>
            </div>
        <?php endif; ?>
    </dialog>
<?php endif; ?>

<?php render_manual_athlete_dialog($manualGroups, $manualErrors, $manualDuplicate, $manualDialogOpen); ?>
<script>
    function openManualAthleteDialogForGroup(groupId) {
        var groupSelect = document.getElementById('manual_group_id');
        if (groupSelect) {
            groupSelect.value = String(groupId);
        }
        appOpenDialog('manual-athlete-dialog');
    }
</script>

<?php if ($groups === []): ?>
    <div class="form-card">
        <p class="muted">Noch keine Gruppe vorhanden.</p>
    </div>
<?php endif; ?>

<?php foreach ($visibleGroups as $group): ?>
    <section class="card" style="margin-bottom:14px">
        <div class="inline-form" style="justify-content:space-between;align-items:flex-start;gap:10px">
            <h2 style="margin:0"><?php echo e((string) $group['name']); ?></h2>
            <?php if (in_array($user['role'], ['uebungsleiter', 'geschaeftsstelle'], true)): ?>
                <button type="button" class="btn btn-secondary" onclick="appOpenDialog('<?php echo e('group-edit-' . (int) $group['id']); ?>')">
                    Gruppe bearbeiten
                </button>
            <?php endif; ?>
        </div>
        <p class="muted" style="margin-top:8px"><?php echo e((string) ($group['description'] ?? '')); ?></p>
        <?php if ((string) ($group['whatsapp_join_url'] ?? '') !== ''): ?>
            <p><a href="<?php echo e((string) $group['whatsapp_join_url']); ?>" target="_blank" rel="noopener">WhatsApp-Beitritts-Link öffnen</a></p>
        <?php endif; ?>
        <?php $groupDialogId = 'group-edit-' . (int) $group['id']; ?>
        <?php $isOpenGroupDialog = $groupEditDialogId === $groupDialogId; ?>
        <?php $athleteIntakeDialogId = 'athlete-intake-choice-' . (int) $group['id']; ?>
        <div class="inline-form" style="justify-content:flex-end;margin-bottom:10px">
            <button type="button" class="btn btn-intake" onclick="appOpenDialog('<?php echo e($athleteIntakeDialogId); ?>')">
                Sportler aufnehmen
            </button>
            <?php if ($user['role'] === 'uebungsleiter'): ?>
                <a class="btn btn-danger" href="groups-leave.php?group_id=<?php echo e((string) $group['id']); ?>">
                    Sportler austragen
                </a>
            <?php endif; ?>
        </div>

        <dialog id="<?php echo e($athleteIntakeDialogId); ?>" class="form-card intake-choice-dialog">
            <h3>Sportler aufnehmen</h3>
            <div class="intake-choice-grid">
                <button
                    type="button"
                    class="intake-choice-option"
                    onclick="appCloseDialog('<?php echo e($athleteIntakeDialogId); ?>'); openManualAthleteDialogForGroup(<?php echo e((string) $group['id']); ?>);"
                >
                    <strong>Manuelle Eingabe durch Übungsleiter</strong>
                    <small>Sportler direkt in dieser Gruppe anlegen und zuordnen.</small>
                </button>
                <a class="intake-choice-option" href="invitations.php">
                    <strong>Per Einladung durch Sportler/Eltern</strong>
                    <small>Einladungslink oder QR-Code erstellen.</small>
                </a>
            </div>
            <div class="inline-form" style="justify-content:flex-end">
                <button type="button" class="btn-secondary" onclick="appCloseDialog('<?php echo e($athleteIntakeDialogId); ?>')">Schließen</button>
            </div>
        </dialog>

        <?php if (in_array($user['role'], ['uebungsleiter', 'geschaeftsstelle'], true)): ?>
            <dialog id="<?php echo e($groupDialogId); ?>" class="form-card">
                <h3>Gruppe bearbeiten</h3>
                <?php if ($isOpenGroupDialog): ?>
                    <?php foreach ($groupEditErrors as $groupEditError): ?>
                        <div class="flash flash-error"><?php echo e($groupEditError); ?></div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <form method="post">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="update_selected_group">
                    <input type="hidden" name="group_id" value="<?php echo e((string) $group['id']); ?>">
                    <input type="hidden" name="selected_group_id" value="<?php echo e((string) $group['id']); ?>">
                    <label for="group_name_<?php echo e((string) $group['id']); ?>">Gruppenname *</label>
                    <input
                        id="group_name_<?php echo e((string) $group['id']); ?>"
                        name="name"
                        value="<?php echo e($isOpenGroupDialog && isset($_POST['name']) ? trim((string) $_POST['name']) : (string) $group['name']); ?>"
                        required
                    >
                    <label for="group_description_<?php echo e((string) $group['id']); ?>">Beschreibung</label>
                    <textarea id="group_description_<?php echo e((string) $group['id']); ?>" name="description"><?php echo e($isOpenGroupDialog && isset($_POST['description']) ? trim((string) $_POST['description']) : (string) ($group['description'] ?? '')); ?></textarea>
                    <label for="group_whatsapp_join_url_<?php echo e((string) $group['id']); ?>">WhatsApp-Beitritts-Link</label>
                    <input
                        id="group_whatsapp_join_url_<?php echo e((string) $group['id']); ?>"
                        name="whatsapp_join_url"
                        type="url"
                        placeholder="https://chat.whatsapp.com/..."
                        value="<?php echo e($isOpenGroupDialog && isset($_POST['whatsapp_join_url']) ? trim((string) $_POST['whatsapp_join_url']) : (string) ($group['whatsapp_join_url'] ?? '')); ?>"
                    >
                    <div class="inline-form" style="justify-content:flex-end">
                        <button type="submit">Speichern</button>
                        <button type="button" class="btn-secondary" onclick="appCloseDialog('<?php echo e($groupDialogId); ?>')">Schließen</button>
                    </div>
                </form>
            </dialog>
        <?php endif; ?>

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
                    <?php if (in_array($user['role'], ['uebungsleiter', 'geschaeftsstelle'], true)): ?>
                        <th>Adresse</th>
                        <th>E-Mail</th>
                        <th>Bemerkungen</th>
                        <th>Aktion</th>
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
                        <?php if (in_array($user['role'], ['uebungsleiter', 'geschaeftsstelle'], true)): ?>
                            <td><?php echo e((string) trim(($p['street'] ?? '') . ' ' . ($p['zip'] ?? '') . ' ' . ($p['city'] ?? ''))); ?></td>
                            <td><?php echo e((string) ($p['email'] ?? '')); ?></td>
                            <td><?php echo e((string) ($p['notes'] ?? '')); ?></td>
                            <td>
                                <button
                                    type="button"
                                    class="btn btn-secondary"
                                    onclick="appOpenDialog('<?php echo e(athlete_edit_dialog_id((int) $group['id'], (int) $p['id'])); ?>')"
                                >
                                    Bearbeiten
                                </button>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if (in_array($user['role'], ['uebungsleiter', 'geschaeftsstelle'], true)): ?>
            <?php foreach ($participants as $participant): ?>
                <?php render_athlete_edit_dialog($participant, (int) $group['id'], $user, $athleteEditErrors, $athleteEditDialogId); ?>
            <?php endforeach; ?>
        <?php endif; ?>

    </section>

    <?php
    $groupId = (int) $group['id'];
    $assistantCreateDialogId = 'assistant-create-' . $groupId;
    $assistantAssignDialogId = 'assistant-assign-' . $groupId;
    $isOpenAssistantCreateDialog = $assistantDialogToOpen === $assistantCreateDialogId;
    $isOpenAssistantAssignDialog = $assistantDialogToOpen === $assistantAssignDialogId;

    $assignedAssistantsStmt = $pdo->prepare(
        'SELECT a.id, a.first_name, a.last_name, a.birthdate, a.mobile, a.email
         FROM group_assistants ga
         INNER JOIN assistants a ON a.id = ga.assistant_id
         WHERE ga.group_id = :group_id
         ORDER BY a.last_name, a.first_name'
    );
    $assignedAssistantsStmt->execute(['group_id' => $groupId]);
    $assignedAssistants = $assignedAssistantsStmt->fetchAll();

    $availableAssistantsStmt = $pdo->prepare(
        'SELECT a.id, a.first_name, a.last_name
         FROM assistants a
         WHERE NOT EXISTS (
             SELECT 1
             FROM group_assistants ga
             WHERE ga.group_id = :group_id AND ga.assistant_id = a.id
         )
         ORDER BY a.last_name, a.first_name'
    );
    $availableAssistantsStmt->execute(['group_id' => $groupId]);
    $availableAssistants = $availableAssistantsStmt->fetchAll();
    ?>

        <section class="card" style="margin-bottom:14px">
            <div class="inline-form" style="justify-content:space-between">
                <h3 style="margin:0">Assistenten in dieser Gruppe</h3>
                <?php if ($canManageAssistants): ?>
                    <div class="inline-form">
                        <button type="button" class="btn btn-secondary" onclick="appOpenDialog('<?php echo e($assistantCreateDialogId); ?>')">Neu anlegen</button>
                        <button
                            type="button"
                            class="btn btn-secondary"
                            onclick="appOpenDialog('<?php echo e($assistantAssignDialogId); ?>')"
                            <?php echo $availableAssistants === [] ? 'disabled' : ''; ?>
                        >
                            Bestehenden zuordnen
                        </button>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($assignedAssistants === []): ?>
                <p class="muted">Keine Assistenten zugeordnet.</p>
            <?php else: ?>
                <div class="table-wrap" style="margin-top:8px">
                    <table>
                        <thead>
                        <tr>
                            <th>Name</th>
                            <th>Geburtsdatum</th>
                            <th>Kontakt</th>
                            <?php if ($canManageAssistants): ?>
                                <th>Aktion</th>
                            <?php endif; ?>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($assignedAssistants as $assistant): ?>
                            <tr>
                                <td><?php echo e((string) $assistant['last_name'] . ', ' . $assistant['first_name']); ?></td>
                                <td><?php echo e((string) $assistant['birthdate']); ?></td>
                                <td><?php echo e((string) ($assistant['mobile'] ?? '')); ?><br><?php echo e((string) ($assistant['email'] ?? '')); ?></td>
                                <?php if ($canManageAssistants): ?>
                                    <td>
                                        <form method="post" class="inline-form" onsubmit="return confirm('Assistent wirklich aus dieser Gruppe austragen?');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="remove_assistant_from_group">
                                            <input type="hidden" name="group_id" value="<?php echo e((string) $groupId); ?>">
                                            <input type="hidden" name="assistant_id" value="<?php echo e((string) $assistant['id']); ?>">
                                            <button type="submit" class="btn-danger">-</button>
                                        </form>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($canManageAssistants): ?>
            <dialog id="<?php echo e($assistantCreateDialogId); ?>" class="form-card" <?php echo $isOpenAssistantCreateDialog ? 'open' : ''; ?>>
                <h3>Neuen Assistenten anlegen und zuordnen</h3>
                <?php if ($isOpenAssistantCreateDialog): ?>
                    <?php foreach ($assistantManageErrors as $assistantManageError): ?>
                        <div class="flash flash-error"><?php echo e($assistantManageError); ?></div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <?php if ($isOpenAssistantCreateDialog && is_array($assistantDuplicate) && (int) $assistantDuplicate['group_id'] === $groupId): ?>
                    <div class="card" style="margin-bottom:10px">
                        <p style="margin:0 0 8px"><strong>Gefundener Assistent</strong></p>
                        <p style="margin:0 0 10px">
                            <?php echo e((string) $assistantDuplicate['last_name'] . ', ' . $assistantDuplicate['first_name']); ?>
                            (<?php echo e((string) $assistantDuplicate['birthdate']); ?>)
                        </p>
                        <form method="post" class="inline-form" style="justify-content:flex-end">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="assign_detected_assistant_to_group">
                            <input type="hidden" name="group_id" value="<?php echo e((string) $groupId); ?>">
                            <input type="hidden" name="assistant_id" value="<?php echo e((string) $assistantDuplicate['id']); ?>">
                            <button type="submit">Bestehenden Eintrag verwenden</button>
                        </form>
                    </div>
                <?php endif; ?>

                <form method="post">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="create_assistant_and_assign">
                    <input type="hidden" name="group_id" value="<?php echo e((string) $groupId); ?>">
                    <div class="two-col">
                        <div>
                            <label for="assistant_first_name_<?php echo e((string) $groupId); ?>">Vorname *</label>
                            <input id="assistant_first_name_<?php echo e((string) $groupId); ?>" name="first_name" value="<?php echo e($isOpenAssistantCreateDialog ? trim((string) ($_POST['first_name'] ?? '')) : ''); ?>" required>
                        </div>
                        <div>
                            <label for="assistant_last_name_<?php echo e((string) $groupId); ?>">Nachname *</label>
                            <input id="assistant_last_name_<?php echo e((string) $groupId); ?>" name="last_name" value="<?php echo e($isOpenAssistantCreateDialog ? trim((string) ($_POST['last_name'] ?? '')) : ''); ?>" required>
                        </div>
                        <div>
                            <label for="assistant_birthdate_<?php echo e((string) $groupId); ?>">Geburtsdatum *</label>
                            <input id="assistant_birthdate_<?php echo e((string) $groupId); ?>" name="birthdate" type="date" value="<?php echo e($isOpenAssistantCreateDialog ? trim((string) ($_POST['birthdate'] ?? '')) : ''); ?>" required>
                        </div>
                        <div>
                            <label for="assistant_mobile_<?php echo e((string) $groupId); ?>">Mobilnummer</label>
                            <input id="assistant_mobile_<?php echo e((string) $groupId); ?>" name="mobile" value="<?php echo e($isOpenAssistantCreateDialog ? trim((string) ($_POST['mobile'] ?? '')) : ''); ?>">
                        </div>
                        <div>
                            <label for="assistant_email_<?php echo e((string) $groupId); ?>">E-Mail</label>
                            <input id="assistant_email_<?php echo e((string) $groupId); ?>" name="email" type="email" value="<?php echo e($isOpenAssistantCreateDialog ? trim((string) ($_POST['email'] ?? '')) : ''); ?>">
                        </div>
                    </div>
                    <div>
                        <label for="assistant_notes_<?php echo e((string) $groupId); ?>">Bemerkungen</label>
                        <textarea id="assistant_notes_<?php echo e((string) $groupId); ?>" name="notes"><?php echo e($isOpenAssistantCreateDialog ? trim((string) ($_POST['notes'] ?? '')) : ''); ?></textarea>
                    </div>
                    <div class="inline-form" style="justify-content:flex-end">
                        <button type="submit">Anlegen und zuordnen</button>
                        <button type="button" class="btn-secondary" onclick="appCloseDialog('<?php echo e($assistantCreateDialogId); ?>')">Schließen</button>
                    </div>
                </form>
            </dialog>

            <dialog id="<?php echo e($assistantAssignDialogId); ?>" class="form-card" <?php echo $isOpenAssistantAssignDialog ? 'open' : ''; ?>>
                <h3>Bestehenden Assistenten zuordnen</h3>
                <?php if ($isOpenAssistantAssignDialog): ?>
                    <?php foreach ($assistantManageErrors as $assistantManageError): ?>
                        <div class="flash flash-error"><?php echo e($assistantManageError); ?></div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <form method="post">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="assign_existing_assistant_to_group">
                    <input type="hidden" name="group_id" value="<?php echo e((string) $groupId); ?>">
                    <label for="assistant_id_<?php echo e((string) $groupId); ?>">Assistent</label>
                    <select id="assistant_id_<?php echo e((string) $groupId); ?>" name="assistant_id" required>
                        <option value="">Bitte waehlen</option>
                        <?php foreach ($availableAssistants as $availableAssistant): ?>
                            <?php $selectedAssistant = $isOpenAssistantAssignDialog && (int) ($_POST['assistant_id'] ?? 0) === (int) $availableAssistant['id'] ? 'selected' : ''; ?>
                            <option value="<?php echo e((string) $availableAssistant['id']); ?>" <?php echo $selectedAssistant; ?>>
                                <?php echo e((string) $availableAssistant['last_name'] . ', ' . $availableAssistant['first_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="inline-form" style="justify-content:flex-end">
                        <button type="submit" <?php echo $availableAssistants === [] ? 'disabled' : ''; ?>>Zuordnen</button>
                        <button type="button" class="btn-secondary" onclick="appCloseDialog('<?php echo e($assistantAssignDialogId); ?>')">Schließen</button>
                    </div>
                </form>
            </dialog>
        <?php endif; ?>

    <?php
    $coachAssignDialogId = 'coach-assign-' . $groupId;
    $assignedCoachesStmt = $pdo->prepare(
        'SELECT c.id, c.first_name, c.last_name, c.birthdate, c.mobile, c.email
         FROM group_coaches gc
         INNER JOIN coaches c ON c.id = gc.coach_id
         WHERE gc.group_id = :group_id
         ORDER BY c.last_name, c.first_name'
    );
    $assignedCoachesStmt->execute(['group_id' => $groupId]);
    $assignedCoaches = $assignedCoachesStmt->fetchAll();

    $availableCoaches = [];
    if ($canManageCoaches) {
        $availableCoachesStmt = $pdo->prepare(
            'SELECT c.id, c.first_name, c.last_name
             FROM coaches c
             WHERE NOT EXISTS (
                 SELECT 1
                 FROM group_coaches gc
                 WHERE gc.group_id = :group_id AND gc.coach_id = c.id
             )
             ORDER BY c.last_name, c.first_name'
        );
        $availableCoachesStmt->execute(['group_id' => $groupId]);
        $availableCoaches = $availableCoachesStmt->fetchAll();
    }
    ?>

        <section class="card" style="margin-bottom:14px">
            <div class="inline-form" style="justify-content:space-between">
                <h3 style="margin:0">Übungsleiter in dieser Gruppe</h3>
                <?php if ($canManageCoaches): ?>
                    <button
                        type="button"
                        class="btn btn-secondary"
                        onclick="appOpenDialog('<?php echo e($coachAssignDialogId); ?>')"
                        <?php echo $availableCoaches === [] ? 'disabled' : ''; ?>
                    >
                        Bestehenden zuordnen
                    </button>
                <?php endif; ?>
            </div>

            <?php if ($assignedCoaches === []): ?>
                <p class="muted">Keine Übungsleiter zugeordnet.</p>
            <?php else: ?>
                <div class="table-wrap" style="margin-top:8px">
                    <table>
                        <thead>
                        <tr>
                            <th>Name</th>
                            <th>Geburtsdatum</th>
                            <th>Kontakt</th>
                            <?php if ($canManageCoaches): ?>
                                <th>Aktion</th>
                            <?php endif; ?>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($assignedCoaches as $coach): ?>
                            <tr>
                                <td><?php echo e((string) $coach['last_name'] . ', ' . $coach['first_name']); ?></td>
                                <td><?php echo e((string) $coach['birthdate']); ?></td>
                                <td><?php echo e((string) ($coach['mobile'] ?? '')); ?><br><?php echo e((string) ($coach['email'] ?? '')); ?></td>
                                <?php if ($canManageCoaches): ?>
                                    <td>
                                        <form method="post" class="inline-form" onsubmit="return confirm('Übungsleiter wirklich aus dieser Gruppe austragen?');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="remove_coach_from_group">
                                            <input type="hidden" name="group_id" value="<?php echo e((string) $groupId); ?>">
                                            <input type="hidden" name="coach_id" value="<?php echo e((string) $coach['id']); ?>">
                                            <button type="submit" class="btn-danger">-</button>
                                        </form>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($canManageCoaches): ?>
            <dialog id="<?php echo e($coachAssignDialogId); ?>" class="form-card">
                <h3>Bestehenden Übungsleiter zuordnen</h3>
                <?php if ($availableCoaches === []): ?>
                    <p class="muted">Alle Übungsleiter sind bereits zugeordnet.</p>
                <?php else: ?>
                    <form method="post">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="add_coach_to_group">
                        <input type="hidden" name="group_id" value="<?php echo e((string) $groupId); ?>">
                        <label for="coach_id_<?php echo e((string) $groupId); ?>">Übungsleiter</label>
                        <select id="coach_id_<?php echo e((string) $groupId); ?>" name="coach_id" required>
                            <option value="">Bitte wählen</option>
                            <?php foreach ($availableCoaches as $availableCoach): ?>
                                <option value="<?php echo e((string) $availableCoach['id']); ?>">
                                    <?php echo e((string) $availableCoach['last_name'] . ', ' . $availableCoach['first_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="inline-form" style="justify-content:flex-end">
                            <button type="submit">Zuordnen</button>
                            <button type="button" class="btn-secondary" onclick="appCloseDialog('<?php echo e($coachAssignDialogId); ?>')">Schließen</button>
                        </div>
                    </form>
                <?php endif; ?>
            </dialog>
        <?php endif; ?>
<?php endforeach; ?>
<?php if ($athleteEditDialogId !== null): ?>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            appOpenDialog('<?php echo e($athleteEditDialogId); ?>');
        });
    </script>
<?php endif; ?>
<?php if ($groupEditDialogId !== null): ?>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            appOpenDialog('<?php echo e($groupEditDialogId); ?>');
        });
    </script>
<?php endif; ?>
<?php if ($assistantDialogToOpen !== null): ?>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            appOpenDialog('<?php echo e($assistantDialogToOpen); ?>');
        });
    </script>
<?php endif; ?>
<?php render_footer(); ?>
