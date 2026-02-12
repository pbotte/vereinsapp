<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login(['geschaeftsstelle']);
$pdo = db();
$errors = [];

$type = (string) ($_GET['type'] ?? 'uebungsleiter');
$types = [
    'uebungsleiter' => [
        'table' => 'coaches',
        'label' => 'Übungsleiter',
        'assignment_table' => 'group_coaches',
        'assignment_col' => 'coach_id',
        'has_parents' => false,
        'has_club_member_id' => true,
    ],
    'assistent' => [
        'table' => 'assistants',
        'label' => 'Assistent',
        'assignment_table' => 'group_assistants',
        'assignment_col' => 'assistant_id',
        'has_parents' => true,
        'has_club_member_id' => true,
    ],
    'geschaeftsstelle' => [
        'table' => 'offices',
        'label' => 'Geschäftsstelle',
        'assignment_table' => null,
        'assignment_col' => null,
        'has_parents' => false,
        'has_club_member_id' => false,
    ],
];

if (!isset($types[$type])) {
    $type = 'uebungsleiter';
}
$meta = $types[$type];

function generate_unique_office_username(PDO $pdo, string $firstName, string $lastName): string
{
    $rawBase = normalize_name($firstName . '.' . $lastName);
    $base = preg_replace('/[^a-z0-9._-]+/i', '', $rawBase);
    $base = trim((string) $base, '.-_');
    if ($base === '') {
        $base = 'office';
    }
    $base = substr($base, 0, 56);

    $checkStmt = $pdo->prepare('SELECT id FROM offices WHERE username = :username LIMIT 1');
    $candidate = $base;
    $suffix = 1;
    while (true) {
        $checkStmt->execute(['username' => $candidate]);
        if (!$checkStmt->fetchColumn()) {
            return $candidate;
        }
        $suffixText = '-' . $suffix;
        $candidate = substr($base, 0, 64 - strlen($suffixText)) . $suffixText;
        $suffix++;
    }
}

if (request_is_post()) {
    verify_csrf_or_fail();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create' || $action === 'update') {
            $firstName = trim((string) ($_POST['first_name'] ?? ''));
            $lastName = trim((string) ($_POST['last_name'] ?? ''));
            $birthdate = trim((string) ($_POST['birthdate'] ?? ''));

            if ($firstName === '' || $lastName === '' || $birthdate === '') {
                throw new RuntimeException('Vorname, Nachname und Geburtsdatum sind Pflicht.');
            }

            $id = (int) ($_POST['id'] ?? 0);

            $payload = [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'birthdate' => $birthdate,
                'street' => trim((string) ($_POST['street'] ?? '')) ?: null,
                'zip' => trim((string) ($_POST['zip'] ?? '')) ?: null,
                'city' => trim((string) ($_POST['city'] ?? '')) ?: null,
                'mobile' => trim((string) ($_POST['mobile'] ?? '')) ?: null,
                'email' => trim((string) ($_POST['email'] ?? '')) ?: null,
                'notes' => trim((string) ($_POST['notes'] ?? '')) ?: null,
            ];
            if ($meta['has_club_member_id']) {
                $clubMemberId = trim((string) ($_POST['club_member_id'] ?? ''));
                $payload['club_member_id'] = $clubMemberId !== '' ? $clubMemberId : null;
            }
            if ($meta['has_parents']) {
                $payload['mother_name'] = trim((string) ($_POST['mother_name'] ?? '')) ?: null;
                $payload['mother_mobile'] = trim((string) ($_POST['mother_mobile'] ?? '')) ?: null;
                $payload['father_name'] = trim((string) ($_POST['father_name'] ?? '')) ?: null;
                $payload['father_mobile'] = trim((string) ($_POST['father_mobile'] ?? '')) ?: null;
            }

            if ($action === 'create') {
                if ($meta['has_parents']) {
                    $stmt = $pdo->prepare(
                        sprintf(
                            'INSERT INTO %s (
                                club_member_id, password_hash, must_change_password,
                                first_name, last_name, birthdate, street, zip, city, mobile, email, notes,
                                mother_name, mother_mobile, father_name, father_mobile
                            ) VALUES (
                                :club_member_id, :password_hash, 1,
                                :first_name, :last_name, :birthdate, :street, :zip, :city, :mobile, :email, :notes,
                                :mother_name, :mother_mobile, :father_name, :father_mobile
                            )',
                            $meta['table']
                        )
                    );
                } elseif ($meta['table'] === 'offices') {
                    $stmt = $pdo->prepare(
                        'INSERT INTO offices (
                            username, password_hash, must_change_password,
                            first_name, last_name, birthdate, street, zip, city, mobile, email, notes
                        ) VALUES (
                            :username, :password_hash, 0,
                            :first_name, :last_name, :birthdate, :street, :zip, :city, :mobile, :email, :notes
                        )'
                    );
                    $payload['username'] = generate_unique_office_username($pdo, $firstName, $lastName);
                } else {
                    $stmt = $pdo->prepare(
                        sprintf(
                            'INSERT INTO %s (
                                club_member_id, password_hash, must_change_password,
                                first_name, last_name, birthdate, street, zip, city, mobile, email, notes
                            ) VALUES (
                                :club_member_id, :password_hash, 1,
                                :first_name, :last_name, :birthdate, :street, :zip, :city, :mobile, :email, :notes
                            )',
                            $meta['table']
                        )
                    );
                }

                $payload['password_hash'] = password_hash(birthdate_password($birthdate), PASSWORD_DEFAULT);
                $stmt->execute($payload);
                $newId = (int) $pdo->lastInsertId();
                audit_log('create', $type, $newId);

                set_flash(
                    'success',
                    $meta['label']
                    . ' angelegt.'
                    . ' Initialpasswort: ' . birthdate_password($birthdate)
                );
                redirect('staff.php?type=' . $type);
            }

            if ($action === 'update') {
                if ($id < 1) {
                    throw new RuntimeException('Datensatz fehlt für Update.');
                }

                if ($meta['has_parents']) {
                    $stmt = $pdo->prepare(
                        sprintf(
                            'UPDATE %s SET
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
                             WHERE id = :id',
                            $meta['table']
                        )
                    );
                } elseif ($meta['table'] === 'offices') {
                    $stmt = $pdo->prepare(
                        'UPDATE offices SET
                            first_name = :first_name,
                            last_name = :last_name,
                            birthdate = :birthdate,
                            street = :street,
                            zip = :zip,
                            city = :city,
                            mobile = :mobile,
                            email = :email,
                            notes = :notes
                         WHERE id = :id'
                    );
                } else {
                    $stmt = $pdo->prepare(
                        sprintf(
                            'UPDATE %s SET
                                club_member_id = :club_member_id,
                                first_name = :first_name,
                                last_name = :last_name,
                                birthdate = :birthdate,
                                street = :street,
                                zip = :zip,
                                city = :city,
                                mobile = :mobile,
                                email = :email,
                                notes = :notes
                             WHERE id = :id',
                            $meta['table']
                        )
                    );
                }
                $payload['id'] = $id;
                $stmt->execute($payload);
                audit_log('update', $type, $id);

                set_flash('success', $meta['label'] . ' aktualisiert.');
                redirect('staff.php?type=' . $type);
            }
        }

        if ($action === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id < 1) {
                throw new RuntimeException('Datensatz fehlt für Löschung.');
            }

            if ($meta['assignment_table'] !== null && $meta['assignment_col'] !== null) {
                $checkStmt = $pdo->prepare(
                    sprintf('SELECT COUNT(*) FROM %s WHERE %s = :id', $meta['assignment_table'], $meta['assignment_col'])
                );
                $checkStmt->execute(['id' => $id]);
                $inGroup = (int) $checkStmt->fetchColumn();
                if ($inGroup > 0) {
                    throw new RuntimeException('Löschen nicht erlaubt: Datensatz ist noch Gruppen zugeordnet.');
                }
            }

            if ($meta['table'] === 'offices') {
                if ($id === (int) $user['id']) {
                    throw new RuntimeException('Das eigene Geschäftsstelle-Konto kann hier nicht gelöscht werden.');
                }
                $countStmt = $pdo->query('SELECT COUNT(*) FROM offices');
                $officeCount = (int) $countStmt->fetchColumn();
                if ($officeCount <= 1) {
                    throw new RuntimeException('Mindestens ein Geschäftsstelle-Konto muss bestehen bleiben.');
                }
            }

            $stmt = $pdo->prepare(sprintf('DELETE FROM %s WHERE id = :id', $meta['table']));
            $stmt->execute(['id' => $id]);
            audit_log('delete', $type, $id);
            set_flash('success', $meta['label'] . ' gelöscht.');
            redirect('staff.php?type=' . $type);
        }
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}

$editId = (int) ($_GET['edit'] ?? 0);
$editRecord = null;
if ($editId > 0) {
    $stmt = $pdo->prepare(sprintf('SELECT * FROM %s WHERE id = :id', $meta['table']));
    $stmt->execute(['id' => $editId]);
    $editRecord = $stmt->fetch() ?: null;
}

$listStmt = $pdo->query(
    sprintf(
        'SELECT id, first_name, last_name, birthdate, mobile, email%s
         FROM %s
         ORDER BY last_name, first_name',
        $meta['has_club_member_id'] ? ', club_member_id' : '',
        $meta['table']
    )
);
$records = $listStmt->fetchAll();

render_header($meta['label'] . ' CRUD', $user);
?>
<?php foreach ($errors as $error): ?>
    <div class="flash flash-error"><?php echo e($error); ?></div>
<?php endforeach; ?>
<div class="inline-form" style="margin-bottom:14px">
    <a class="btn <?php echo $type === 'uebungsleiter' ? '' : 'btn-secondary'; ?>" href="staff.php?type=uebungsleiter">Übungsleiter</a>
    <a class="btn <?php echo $type === 'assistent' ? '' : 'btn-secondary'; ?>" href="staff.php?type=assistent">Assistenten</a>
    <a class="btn <?php echo $type === 'geschaeftsstelle' ? '' : 'btn-secondary'; ?>" href="staff.php?type=geschaeftsstelle">Geschäftsstelle</a>
</div>

<div class="form-card">
    <h2><?php echo e($editRecord ? $meta['label'] . ' bearbeiten' : $meta['label'] . ' anlegen'); ?></h2>
    <form method="post">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="<?php echo $editRecord ? 'update' : 'create'; ?>">
        <?php if ($editRecord): ?>
            <input type="hidden" name="id" value="<?php echo e((string) $editRecord['id']); ?>">
        <?php endif; ?>

        <div class="two-col">
            <?php if ($meta['has_club_member_id']): ?>
                <div>
                    <label for="club_member_id">VereinsMitgliedsID</label>
                    <input id="club_member_id" name="club_member_id" value="<?php echo e((string) ($editRecord['club_member_id'] ?? '')); ?>">
                </div>
            <?php endif; ?>
            <div>
                <label for="first_name">Vorname *</label>
                <input id="first_name" name="first_name" value="<?php echo e((string) ($editRecord['first_name'] ?? '')); ?>" required>
            </div>
            <div>
                <label for="last_name">Nachname *</label>
                <input id="last_name" name="last_name" value="<?php echo e((string) ($editRecord['last_name'] ?? '')); ?>" required>
            </div>
            <div>
                <label for="birthdate">Geburtsdatum *</label>
                <input id="birthdate" name="birthdate" type="date" value="<?php echo e((string) ($editRecord['birthdate'] ?? '')); ?>" required>
            </div>
            <div>
                <label for="mobile">Mobilnummer</label>
                <input id="mobile" name="mobile" value="<?php echo e((string) ($editRecord['mobile'] ?? '')); ?>">
            </div>
            <div>
                <label for="email">E-Mail</label>
                <input id="email" name="email" type="email" value="<?php echo e((string) ($editRecord['email'] ?? '')); ?>">
            </div>
            <div>
                <label for="street">Straße + Hausnummer</label>
                <input id="street" name="street" value="<?php echo e((string) ($editRecord['street'] ?? '')); ?>">
            </div>
            <div>
                <label for="zip">PLZ</label>
                <input id="zip" name="zip" value="<?php echo e((string) ($editRecord['zip'] ?? '')); ?>">
            </div>
            <div>
                <label for="city">Ort</label>
                <input id="city" name="city" value="<?php echo e((string) ($editRecord['city'] ?? '')); ?>">
            </div>

            <?php if ($meta['has_parents']): ?>
                <div>
                    <label for="mother_name">Mama Name</label>
                    <input id="mother_name" name="mother_name" value="<?php echo e((string) ($editRecord['mother_name'] ?? '')); ?>">
                </div>
                <div>
                    <label for="mother_mobile">Mama Handy</label>
                    <input id="mother_mobile" name="mother_mobile" value="<?php echo e((string) ($editRecord['mother_mobile'] ?? '')); ?>">
                </div>
                <div>
                    <label for="father_name">Papa Name</label>
                    <input id="father_name" name="father_name" value="<?php echo e((string) ($editRecord['father_name'] ?? '')); ?>">
                </div>
                <div>
                    <label for="father_mobile">Papa Handy</label>
                    <input id="father_mobile" name="father_mobile" value="<?php echo e((string) ($editRecord['father_mobile'] ?? '')); ?>">
                </div>
            <?php endif; ?>
        </div>

        <div>
            <label for="notes">Bemerkungen</label>
            <textarea id="notes" name="notes"><?php echo e((string) ($editRecord['notes'] ?? '')); ?></textarea>
        </div>

        <button type="submit"><?php echo $editRecord ? 'Änderungen speichern' : 'Anlegen'; ?></button>
        <?php if ($editRecord): ?>
            <a class="btn btn-secondary" href="staff.php?type=<?php echo e($type); ?>">Abbrechen</a>
        <?php endif; ?>
    </form>
</div>

<div class="table-wrap" style="margin-top:14px">
    <table>
        <thead>
        <tr>
            <th>Name</th>
            <?php if ($meta['has_club_member_id']): ?>
                <th>MitgliedsID</th>
            <?php endif; ?>
            <th>Geburtsdatum</th>
            <th>Kontakt</th>
            <th>Aktionen</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($records as $record): ?>
            <tr>
                <td><?php echo e((string) $record['last_name'] . ', ' . $record['first_name']); ?></td>
                <?php if ($meta['has_club_member_id']): ?>
                    <td><?php echo e((string) ($record['club_member_id'] ?? '')); ?></td>
                <?php endif; ?>
                <td><?php echo e((string) $record['birthdate']); ?></td>
                <td>
                    <?php echo e((string) ($record['mobile'] ?? '')); ?><br>
                    <?php echo e((string) ($record['email'] ?? '')); ?>
                </td>
                <td>
                    <a class="btn btn-secondary" href="staff.php?type=<?php echo e($type); ?>&edit=<?php echo e((string) $record['id']); ?>">Bearbeiten</a>
                    <form method="post" class="inline-form" onsubmit="return confirm('Wirklich löschen?');">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?php echo e((string) $record['id']); ?>">
                        <button type="submit" class="btn-danger">Löschen</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php render_footer(); ?>
