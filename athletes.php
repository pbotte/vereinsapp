<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login(['geschaeftsstelle', 'uebungsleiter', 'assistent']);
$pdo = db();
$errors = [];
$successInfo = null;
$duplicate = null;

$allowedGroupIds = allowed_group_ids_for_user($pdo, $user);
$groups = [];
if ($allowedGroupIds !== []) {
    $ph = implode(',', array_fill(0, count($allowedGroupIds), '?'));
    $stmt = $pdo->prepare("SELECT id, name FROM training_groups WHERE id IN ({$ph}) ORDER BY name");
    $stmt->execute($allowedGroupIds);
    $groups = $stmt->fetchAll();
}

if (request_is_post()) {
    verify_csrf_or_fail();

    try {
        $action = (string) ($_POST['action'] ?? 'create_or_attach');
        $groupId = (int) ($_POST['group_id'] ?? 0);
        if (!in_array($groupId, $allowedGroupIds, true)) {
            throw new RuntimeException('Keine Berechtigung fuer diese Gruppe.');
        }

        if ($action === 'leave_group') {
            $athleteId = (int) ($_POST['athlete_id'] ?? 0);
            if ($athleteId < 1) {
                throw new RuntimeException('Sportler fehlt fuer Austritt.');
            }

            $stmt = $pdo->prepare(
                'UPDATE athlete_group_memberships
                 SET left_at = CURDATE()
                 WHERE athlete_id = :athlete_id AND group_id = :group_id AND left_at IS NULL'
            );
            $stmt->execute(['athlete_id' => $athleteId, 'group_id' => $groupId]);

            audit_log('update', 'athlete_group_membership_leave', $athleteId, ['group_id' => $groupId]);
            set_flash('success', 'Sportler aus Gruppe ausgetragen.');
            redirect('athletes.php?group_id=' . $groupId);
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
            redirect('athletes.php');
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
            $duplicate = $found;
            set_flash('error', 'Duplikat erkannt: Sportler bereits angelegt, soll er verwendet werden?');
        } else {
            $turnIdInput = trim((string) ($_POST['turn_id'] ?? ''));
            $turnId = null;
            if ($turnIdInput !== '') {
                if (!is_valid_turn_id($turnIdInput)) {
                    throw new RuntimeException('TurnID ungueltig. Erlaubt sind 1-16 Zeichen [A-Za-z0-9].');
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

            $successInfo = [
                'turn_id' => $turnId,
                'initial_password' => birthdate_password($birthdate),
            ];
        }
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}

$selectedGroupId = (int) ($_GET['group_id'] ?? ($_POST['group_id'] ?? 0));
$groupMembers = [];
if ($selectedGroupId > 0 && in_array($selectedGroupId, $allowedGroupIds, true)) {
    $memberStmt = $pdo->prepare(
        'SELECT a.id, a.first_name, a.last_name, a.birthdate, a.mobile, a.turn_id
         FROM athlete_group_memberships m
         INNER JOIN athletes a ON a.id = m.athlete_id
         WHERE m.group_id = :group_id AND m.left_at IS NULL
         ORDER BY a.last_name, a.first_name'
    );
    $memberStmt->execute(['group_id' => $selectedGroupId]);
    $groupMembers = $memberStmt->fetchAll();
}

render_header('Sportler manuell aufnehmen', $user);
?>
<?php foreach ($errors as $error): ?>
    <div class="flash flash-error"><?php echo e($error); ?></div>
<?php endforeach; ?>

<?php if ($successInfo !== null): ?>
    <div class="flash flash-success">
        Sportler wurde angelegt.
        <?php if (!empty($successInfo['turn_id'])): ?>
            TurnID: <code><?php echo e((string) $successInfo['turn_id']); ?></code> |
        <?php endif; ?>
        Initialpasswort: <code><?php echo e((string) $successInfo['initial_password']); ?></code>
    </div>
<?php endif; ?>

<div class="form-card">
    <h2>Manuelle Sportler-Aufnahme</h2>
    <form method="post">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="create_or_attach">
        <div class="two-col">
            <div>
                <label for="group_id">Gruppe *</label>
                <select id="group_id" name="group_id" required>
                    <?php foreach ($groups as $group): ?>
                        <?php $selected = ((int) $group['id']) === (int) ($_POST['group_id'] ?? 0) ? 'selected' : ''; ?>
                        <option value="<?php echo e((string) $group['id']); ?>" <?php echo $selected; ?>><?php echo e((string) $group['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="turn_id">TurnID (optional, max. 16)</label>
                <input id="turn_id" name="turn_id" value="<?php echo e((string) ($_POST['turn_id'] ?? '')); ?>">
            </div>
            <div>
                <label for="first_name">Vorname *</label>
                <input id="first_name" name="first_name" value="<?php echo e((string) ($_POST['first_name'] ?? '')); ?>" required>
            </div>
            <div>
                <label for="last_name">Nachname *</label>
                <input id="last_name" name="last_name" value="<?php echo e((string) ($_POST['last_name'] ?? '')); ?>" required>
            </div>
            <div>
                <label for="birthdate">Geburtsdatum *</label>
                <input id="birthdate" name="birthdate" type="date" value="<?php echo e((string) ($_POST['birthdate'] ?? '')); ?>" required>
            </div>
            <div>
                <label for="mobile">Mobilnummer</label>
                <input id="mobile" name="mobile" value="<?php echo e((string) ($_POST['mobile'] ?? '')); ?>">
            </div>
            <div>
                <label for="email">E-Mail</label>
                <input id="email" name="email" type="email" value="<?php echo e((string) ($_POST['email'] ?? '')); ?>">
            </div>
            <div>
                <label for="street">Strasse + Hausnummer</label>
                <input id="street" name="street" value="<?php echo e((string) ($_POST['street'] ?? '')); ?>">
            </div>
            <div>
                <label for="zip">PLZ</label>
                <input id="zip" name="zip" value="<?php echo e((string) ($_POST['zip'] ?? '')); ?>">
            </div>
            <div>
                <label for="city">Ort</label>
                <input id="city" name="city" value="<?php echo e((string) ($_POST['city'] ?? '')); ?>">
            </div>
            <div>
                <label for="mother_name">Mama Name</label>
                <input id="mother_name" name="mother_name" value="<?php echo e((string) ($_POST['mother_name'] ?? '')); ?>">
            </div>
            <div>
                <label for="mother_mobile">Mama Handy</label>
                <input id="mother_mobile" name="mother_mobile" value="<?php echo e((string) ($_POST['mother_mobile'] ?? '')); ?>">
            </div>
            <div>
                <label for="father_name">Papa Name</label>
                <input id="father_name" name="father_name" value="<?php echo e((string) ($_POST['father_name'] ?? '')); ?>">
            </div>
            <div>
                <label for="father_mobile">Papa Handy</label>
                <input id="father_mobile" name="father_mobile" value="<?php echo e((string) ($_POST['father_mobile'] ?? '')); ?>">
            </div>
        </div>
        <div>
            <label for="notes">Bemerkungen</label>
            <textarea id="notes" name="notes"><?php echo e((string) ($_POST['notes'] ?? '')); ?></textarea>
        </div>

        <button type="submit">Sportler anlegen und zuordnen</button>
    </form>
</div>

<?php if ($duplicate): ?>
    <div class="form-card" style="margin-top:14px">
        <h3>Duplikat erkannt</h3>
        <p>Sportler bereits angelegt, soll er verwendet werden?</p>
        <p><strong><?php echo e((string) $duplicate['last_name'] . ', ' . $duplicate['first_name']); ?></strong> (<?php echo e((string) $duplicate['birthdate']); ?>)</p>
        <form method="post" class="inline-form">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="create_or_attach">
            <input type="hidden" name="group_id" value="<?php echo e((string) ($_POST['group_id'] ?? '0')); ?>">
            <input type="hidden" name="existing_athlete_id" value="<?php echo e((string) $duplicate['id']); ?>">
            <button type="submit">Bestehenden Sportler verwenden</button>
        </form>
    </div>
<?php endif; ?>

<div class="form-card" style="margin-top:14px">
    <h3>Aktive Mitglieder einer Gruppe</h3>
    <form method="get" class="inline-form">
        <label for="group_id_filter">Gruppe</label>
        <select id="group_id_filter" name="group_id">
            <?php foreach ($groups as $group): ?>
                <option value="<?php echo e((string) $group['id']); ?>" <?php echo ((int) $group['id'] === $selectedGroupId) ? 'selected' : ''; ?>>
                    <?php echo e((string) $group['name']); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn-secondary">Anzeigen</button>
    </form>

    <div class="table-wrap" style="margin-top:10px">
        <table>
            <thead>
            <tr>
                <th>Name</th>
                <th>Geburtsdatum</th>
                <th>Alter</th>
                <th>TurnID</th>
                <th>Mobil</th>
                <th>Aktion</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($groupMembers as $member): ?>
                <tr>
                    <td><?php echo e((string) $member['last_name'] . ', ' . $member['first_name']); ?></td>
                    <td><?php echo e((string) $member['birthdate']); ?></td>
                    <td><?php echo e((string) (calculate_age((string) $member['birthdate']) ?? '-')); ?></td>
                    <td><?php echo e((string) $member['turn_id']); ?></td>
                    <td><?php echo e((string) ($member['mobile'] ?? '')); ?></td>
                    <td>
                        <form method="post" class="inline-form" onsubmit="return confirm('Sportler aus dieser Gruppe austragen?');">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="leave_group">
                            <input type="hidden" name="group_id" value="<?php echo e((string) $selectedGroupId); ?>">
                            <input type="hidden" name="athlete_id" value="<?php echo e((string) $member['id']); ?>">
                            <button type="submit" class="btn-danger">Austritt setzen</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php render_footer(); ?>
