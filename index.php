<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$cssVersion = file_exists(__DIR__ . '/assets/css/app.css') ? (string) filemtime(__DIR__ . '/assets/css/app.css') : '1';
$jsVersion = file_exists(__DIR__ . '/assets/js/app.js') ? (string) filemtime(__DIR__ . '/assets/js/app.js') : '1';

if (!app_is_installed()) {
    redirect('setup.php');
}

if (is_logged_in()) {
    redirect('dashboard.php');
}

$errors = [];
if (isset($_GET['deleted']) && $_GET['deleted'] === '1') {
    $errors[] = 'Konto wurde gelöscht.';
}

if (request_is_post()) {
    verify_csrf_or_fail();
    $role = (string) ($_POST['role'] ?? 'sportler');
    $firstName = trim((string) ($_POST['first_name'] ?? ''));
    $lastName = trim((string) ($_POST['last_name'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $ip = login_client_ip();

    if ($firstName === '' || $lastName === '' || $password === '') {
        $errors[] = 'Bitte Vorname, Nachname und Passwort eingeben.';
    } elseif (!isset(ROLE_CONFIG[$role])) {
        $errors[] = 'Ungültige Rolle.';
    } else {
        $pdo = db();
        $guard = login_guard_status($pdo, $role, $firstName, $lastName, $ip);
        if ((bool) $guard['blocked']) {
            usleep(2000000);
            $until = (string) ($guard['blocked_until'] ?? '');
            $errors[] = $until !== ''
                ? 'Zu viele fehlgeschlagene Login-Versuche. Bitte erneut ab ' . $until . '.'
                : 'Zu viele fehlgeschlagene Login-Versuche. Bitte später erneut versuchen.';
        } else {
            if (login_user($role, $firstName, $lastName, $password)) {
                login_guard_clear_identity($pdo, $role, $firstName, $lastName, $ip);
                if (random_int(1, 20) === 1) {
                    login_guard_cleanup($pdo);
                }
                $user = current_user();
                if ($user !== null) {
                    audit_log('login', $user['role'], (int) $user['id']);
                    if (user_must_change_password($user)) {
                        set_flash('warning', 'Bitte zunächst dein Passwort ändern.');
                        redirect('password.php');
                    }
                }
                redirect('dashboard.php');
            }

            usleep(2000000);
            login_guard_register_failure($pdo, $role, $firstName, $lastName, $ip);
            $guardAfterFailure = login_guard_status($pdo, $role, $firstName, $lastName, $ip);
            if ((bool) $guardAfterFailure['blocked']) {
                $until = (string) ($guardAfterFailure['blocked_until'] ?? '');
                $errors[] = $until !== ''
                    ? 'Login fehlgeschlagen. Konto temporär gesperrt bis ' . $until . '.'
                    : 'Login fehlgeschlagen. Konto temporär gesperrt.';
            } else {
                $errors[] = 'Login fehlgeschlagen.';
            }
        }
    }
}

$role = (string) ($_POST['role'] ?? 'sportler');
?><!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Turn-App</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?php echo e($cssVersion); ?>">
    <script src="assets/js/app.js?v=<?php echo e($jsVersion); ?>" defer></script>
</head>
<body>
<div class="auth-wrap">
    <div class="form-card">
        <h1>Turn-App Login</h1>
        <p class="muted">Bitte mit Rolle, Vorname, Nachname und Passwort anmelden.</p>

        <?php $flashes = consume_flashes(); ?>
        <?php if ($flashes !== []): ?>
            <div class="toast-stack" aria-live="polite" aria-atomic="true">
                <?php foreach ($flashes as $flash): ?>
                    <?php
                    $rawType = strtolower(trim((string) ($flash['type'] ?? 'success')));
                    if (in_array($rawType, ['error', 'danger'], true)) {
                        $toastType = 'error';
                    } elseif (in_array($rawType, ['warning', 'warn', 'hinweis', 'notice', 'info'], true)) {
                        $toastType = 'warning';
                    } else {
                        $toastType = 'success';
                    }
                    ?>
                    <div class="flash flash-<?php echo e($toastType); ?> toast" data-toast data-timeout="2000">
                        <?php echo e((string) $flash['message']); ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php foreach ($errors as $error): ?>
            <div class="flash flash-error"><?php echo e($error); ?></div>
        <?php endforeach; ?>

        <form method="post">
            <?php echo csrf_field(); ?>
            <div>
                <label for="role">Rolle</label>
                <select id="role" name="role">
                    <option value="sportler" <?php echo $role === 'sportler' ? 'selected' : ''; ?>>Sportler</option>
                    <option value="assistent" <?php echo $role === 'assistent' ? 'selected' : ''; ?>>Assistent</option>
                    <option value="uebungsleiter" <?php echo $role === 'uebungsleiter' ? 'selected' : ''; ?>>Übungsleiter</option>
                    <option value="geschaeftsstelle" <?php echo $role === 'geschaeftsstelle' ? 'selected' : ''; ?>>Geschäftsstelle</option>
                </select>
            </div>
            <div>
                <label for="first_name">Vorname</label>
                <input id="first_name" name="first_name" value="<?php echo e((string) ($_POST['first_name'] ?? '')); ?>" required>
            </div>
            <div>
                <label for="last_name">Nachname</label>
                <input id="last_name" name="last_name" value="<?php echo e((string) ($_POST['last_name'] ?? '')); ?>" required>
            </div>
            <div>
                <label for="password">Passwort</label>
                <input id="password" name="password" type="password" required>
            </div>
            <button type="submit">Anmelden</button>
        </form>

        <p class="muted">Hinweis: Das Initial-Passwort ist das Geburtsdatum im Format <code>TTMMJJJJ</code> (z. B. <code>17032012</code>).</p>
        <p class="muted">Einladungslink erhalten? <a href="invitation.php">Hier registrieren</a>.</p>
    </div>
</div>
</body>
</html>
