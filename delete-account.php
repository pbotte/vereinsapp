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
        $errors[] = 'Bitte beide Bestaetigungen aktivieren.';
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

render_header('Konto loeschen', $user);
?>
<div class="form-card">
    <h2>Eigenes Konto hart loeschen</h2>
    <p>Die Loeschung entfernt dein Konto und alle direkten Zuordnungen dauerhaft.</p>

    <?php foreach ($errors as $error): ?>
        <div class="flash flash-error"><?php echo e($error); ?></div>
    <?php endforeach; ?>

    <form method="post">
        <?php echo csrf_field(); ?>
        <label><input type="checkbox" name="confirm_one" value="ja"> Ich moechte mein Konto wirklich loeschen.</label>
        <label><input type="checkbox" name="confirm_two" value="ja"> Ich habe verstanden, dass das nicht rueckgaengig ist.</label>
        <div>
            <label for="password">Passwort zur Bestaetigung</label>
            <input id="password" name="password" type="password" required>
        </div>
        <button type="submit" class="btn-danger">Konto endgueltig loeschen</button>
    </form>
</div>
<?php render_footer(); ?>
