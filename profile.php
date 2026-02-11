<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login();
$pdo = db();
$config = role_config((string) $user['role']);
if ($config === null) {
    http_response_code(400);
    exit('Unbekannte Rolle.');
}

$table = $config['table'];
$errors = [];

$commonFields = ['first_name', 'last_name', 'birthdate', 'street', 'zip', 'city', 'mobile', 'email', 'notes'];
$extraFields = [];
if (in_array($user['role'], ['sportler', 'assistent'], true)) {
    $extraFields = ['mother_name', 'mother_mobile', 'father_name', 'father_mobile'];
}
$editable = array_merge($commonFields, $extraFields);

if (request_is_post()) {
    verify_csrf_or_fail();

    $data = [];
    foreach ($editable as $field) {
        $data[$field] = trim((string) ($_POST[$field] ?? ''));
        if ($data[$field] === '') {
            $data[$field] = null;
        }
    }

    if (($data['first_name'] ?? null) === null || ($data['last_name'] ?? null) === null || ($data['birthdate'] ?? null) === null) {
        $errors[] = 'Vorname, Nachname und Geburtsdatum sind Pflicht.';
    }

    if ($errors === []) {
        $setSql = [];
        foreach ($editable as $field) {
            $setSql[] = "{$field} = :{$field}";
        }

        $sql = sprintf('UPDATE %s SET %s WHERE id = :id', $table, implode(', ', $setSql));
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge($data, ['id' => $user['id']]));

        audit_log('update', 'profile_' . $user['role'], (int) $user['id']);
        set_flash('success', 'Profil gespeichert.');
        redirect('profile.php');
    }
}

$user = require_login();

render_header('Profil', $user);
?>
<div class="form-card">
    <h2>Eigene Daten</h2>

    <?php foreach ($errors as $error): ?>
        <div class="flash flash-error"><?php echo e($error); ?></div>
    <?php endforeach; ?>

    <form method="post">
        <?php echo csrf_field(); ?>

        <div class="two-col">
            <div>
                <label for="first_name">Vorname *</label>
                <input id="first_name" name="first_name" value="<?php echo e((string) $user['first_name']); ?>" required>
            </div>
            <div>
                <label for="last_name">Nachname *</label>
                <input id="last_name" name="last_name" value="<?php echo e((string) $user['last_name']); ?>" required>
            </div>
            <div>
                <label for="birthdate">Geburtsdatum *</label>
                <input id="birthdate" name="birthdate" type="date" value="<?php echo e((string) $user['birthdate']); ?>" required>
            </div>

            <?php if ($user['role'] === 'geschaeftsstelle'): ?>
                <div>
                    <label>Benutzername</label>
                    <input value="<?php echo e((string) $user['username']); ?>" readonly>
                </div>
            <?php else: ?>
                <div>
                    <label>TurnID</label>
                    <input value="<?php echo e((string) $user['turn_id']); ?>" readonly>
                </div>
                <div>
                    <label>VereinsMitgliedsID</label>
                    <input value="<?php echo e((string) ($user['club_member_id'] ?? '')); ?>" readonly>
                    <small>Kann nur durch Geschaeftsstelle gesetzt werden.</small>
                </div>
            <?php endif; ?>

            <div>
                <label for="street">Strasse + Hausnummer</label>
                <input id="street" name="street" value="<?php echo e((string) ($user['street'] ?? '')); ?>">
            </div>
            <div>
                <label for="zip">PLZ</label>
                <input id="zip" name="zip" value="<?php echo e((string) ($user['zip'] ?? '')); ?>">
            </div>
            <div>
                <label for="city">Ort</label>
                <input id="city" name="city" value="<?php echo e((string) ($user['city'] ?? '')); ?>">
            </div>
            <div>
                <label for="mobile">Mobilnummer</label>
                <input id="mobile" name="mobile" value="<?php echo e((string) ($user['mobile'] ?? '')); ?>">
            </div>
            <div>
                <label for="email">E-Mail</label>
                <input id="email" name="email" type="email" value="<?php echo e((string) ($user['email'] ?? '')); ?>">
            </div>
        </div>

        <?php if (in_array($user['role'], ['sportler', 'assistent'], true)): ?>
            <h3>Elternkontakte (optional)</h3>
            <div class="two-col">
                <div>
                    <label for="mother_name">Mama Name</label>
                    <input id="mother_name" name="mother_name" value="<?php echo e((string) ($user['mother_name'] ?? '')); ?>">
                </div>
                <div>
                    <label for="mother_mobile">Mama Handy</label>
                    <input id="mother_mobile" name="mother_mobile" value="<?php echo e((string) ($user['mother_mobile'] ?? '')); ?>">
                </div>
                <div>
                    <label for="father_name">Papa Name</label>
                    <input id="father_name" name="father_name" value="<?php echo e((string) ($user['father_name'] ?? '')); ?>">
                </div>
                <div>
                    <label for="father_mobile">Papa Handy</label>
                    <input id="father_mobile" name="father_mobile" value="<?php echo e((string) ($user['father_mobile'] ?? '')); ?>">
                </div>
            </div>
        <?php endif; ?>

        <div>
            <label for="notes">Bemerkungen</label>
            <textarea id="notes" name="notes"><?php echo e((string) ($user['notes'] ?? '')); ?></textarea>
        </div>

        <button type="submit">Profil speichern</button>
    </form>
</div>
<?php render_footer(); ?>
