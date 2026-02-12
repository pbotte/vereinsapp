<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login(['sportler']);
$errors = [];

if (request_is_post()) {
    verify_csrf_or_fail();
    $confirmOne = (string) ($_POST['confirm_one'] ?? '');
    $confirmTwo = (string) ($_POST['confirm_two'] ?? '');
    $password = (string) ($_POST['password'] ?? '');

    if ($confirmOne !== 'ja' || $confirmTwo !== 'ja') {
        $errors[] = 'Bitte beide Bestätigungen aktivieren.';
    }
    if (!password_verify($password, (string) $user['password_hash'])) {
        $errors[] = 'Passwort ist falsch.';
    }

    if ($errors === []) {
        audit_log('delete', 'athlete', (int) $user['id'], ['self_delete' => true]);

        $stmt = db()->prepare('DELETE FROM athletes WHERE id = :id');
        $stmt->execute(['id' => $user['id']]);

        logout_user();
        redirect('index.php?deleted=1');
    }
}

render_header('Konto löschen', $user);
?>
<div class="form-card">
    <h2>Eigenes Konto für immer löschen</h2>
    <p>Die Löschung entfernt dein Konto und alle Eintragungen in Übungsgruppen dauerhaft.</p>

    <?php foreach ($errors as $error): ?>
        <div class="flash flash-error"><?php echo e($error); ?></div>
    <?php endforeach; ?>

    <form method="post">
        <?php echo csrf_field(); ?>
        <label><input type="checkbox" name="confirm_one" value="ja"> Ich möchte mein Konto wirklich löschen. Damit werde ich auch aus allen Gruppenlisten ausgetragen.</label>
        <label><input type="checkbox" name="confirm_two" value="ja"> Ich habe verstanden, dass das sich das nicht rückgängig machen lässt.</label>
        <div>
            <label for="password">Passwort zur Bestätigung</label>
            <input id="password" name="password" type="password" required>
        </div>
        <button type="submit" class="btn-danger">Konto endgültig löschen</button>
    </form>
</div>
<?php render_footer(); ?>
