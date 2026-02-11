<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login();
$config = role_config((string) $user['role']);
if ($config === null) {
    http_response_code(400);
    exit('Unbekannte Rolle.');
}

$errors = [];
if (request_is_post()) {
    verify_csrf_or_fail();

    $oldPassword = (string) ($_POST['old_password'] ?? '');
    $newPassword = (string) ($_POST['new_password'] ?? '');
    $newPasswordConfirm = (string) ($_POST['new_password_confirm'] ?? '');

    if (!password_verify($oldPassword, (string) $user['password_hash'])) {
        $errors[] = 'Aktuelles Passwort ist falsch.';
    }
    if (strlen($newPassword) < 8) {
        $errors[] = 'Neues Passwort muss mindestens 8 Zeichen haben.';
    }
    if ($newPassword !== $newPasswordConfirm) {
        $errors[] = 'Passwortbestaetigung passt nicht.';
    }

    if ($errors === []) {
        $stmt = db()->prepare(
            sprintf('UPDATE %s SET password_hash = :password_hash, must_change_password = 0 WHERE id = :id', $config['table'])
        );
        $stmt->execute([
            'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
            'id' => $user['id'],
        ]);

        audit_log('update', 'password_' . $user['role'], (int) $user['id']);
        set_flash('success', 'Passwort wurde geaendert.');
        redirect('dashboard.php');
    }
}

render_header('Passwort aendern', $user);
?>
<div class="form-card">
    <h2>Passwort aendern</h2>
    <?php if (athlete_must_change_password($user)): ?>
        <div class="flash flash-error">Initialpasswort aktiv. Bitte jetzt neues Passwort setzen.</div>
    <?php endif; ?>

    <?php foreach ($errors as $error): ?>
        <div class="flash flash-error"><?php echo e($error); ?></div>
    <?php endforeach; ?>

    <form method="post">
        <?php echo csrf_field(); ?>
        <div>
            <label for="old_password">Aktuelles Passwort</label>
            <input id="old_password" name="old_password" type="password" required>
        </div>
        <div>
            <label for="new_password">Neues Passwort</label>
            <input id="new_password" name="new_password" type="password" minlength="8" required>
        </div>
        <div>
            <label for="new_password_confirm">Neues Passwort (wiederholen)</label>
            <input id="new_password_confirm" name="new_password_confirm" type="password" minlength="8" required>
        </div>
        <button type="submit">Speichern</button>
    </form>
</div>
<?php render_footer(); ?>
