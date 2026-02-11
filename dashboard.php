<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login();
$role = (string) $user['role'];
$pdo = db();

$stats = [];
if ($role === 'geschaeftsstelle') {
    $stats['Sportler'] = (int) $pdo->query('SELECT COUNT(*) FROM athletes')->fetchColumn();
    $stats['Uebungsleiter'] = (int) $pdo->query('SELECT COUNT(*) FROM coaches')->fetchColumn();
    $stats['Assistenten'] = (int) $pdo->query('SELECT COUNT(*) FROM assistants')->fetchColumn();
    $stats['Gruppen'] = (int) $pdo->query('SELECT COUNT(*) FROM training_groups')->fetchColumn();
    $stats['Aktive Mitgliedschaften'] = (int) $pdo->query('SELECT COUNT(*) FROM athlete_group_memberships WHERE left_at IS NULL')->fetchColumn();
}

if ($role === 'uebungsleiter') {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM group_coaches WHERE coach_id = :id');
    $stmt->execute(['id' => $user['id']]);
    $stats['Meine Gruppen'] = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM athlete_group_memberships agm
         INNER JOIN group_coaches gc ON gc.group_id = agm.group_id
         WHERE gc.coach_id = :id AND agm.left_at IS NULL'
    );
    $stmt->execute(['id' => $user['id']]);
    $stats['Aktive Sportler in meinen Gruppen'] = (int) $stmt->fetchColumn();
}

if ($role === 'assistent') {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM group_assistants WHERE assistant_id = :id');
    $stmt->execute(['id' => $user['id']]);
    $stats['Meine Gruppen'] = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM athlete_group_memberships agm
         INNER JOIN group_assistants ga ON ga.group_id = agm.group_id
         WHERE ga.assistant_id = :id AND agm.left_at IS NULL'
    );
    $stmt->execute(['id' => $user['id']]);
    $stats['Aktive Sportler in meinen Gruppen'] = (int) $stmt->fetchColumn();
}

if ($role === 'sportler') {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM athlete_group_memberships WHERE athlete_id = :id AND left_at IS NULL');
    $stmt->execute(['id' => $user['id']]);
    $stats['Meine aktiven Gruppen'] = (int) $stmt->fetchColumn();
}

render_header('Dashboard', $user);
?>
<div class="grid">
    <?php foreach ($stats as $label => $value): ?>
        <article class="card">
            <h3><?php echo e($label); ?></h3>
            <div style="font-size:2rem;font-weight:700"><?php echo e((string) $value); ?></div>
        </article>
    <?php endforeach; ?>

    <?php if ($role === 'sportler'): ?>
        <article class="card">
            <h3>Sportler Funktionen</h3>
            <p>Eigene Daten bearbeiten, Gruppen einsehen, Passwort aendern und Konto loeschen.</p>
            <a class="btn" href="profile.php">Zu meinem Profil</a>
        </article>
    <?php endif; ?>

    <?php if ($role === 'uebungsleiter'): ?>
        <article class="card">
            <h3>Uebungsleiter Funktionen</h3>
            <p>Gruppenliste vollstaendig, Geburtstage, Einladungen/QR und manuelle Aufnahmen.</p>
            <a class="btn" href="groups.php">Zu den Gruppen</a>
        </article>
    <?php endif; ?>

    <?php if ($role === 'assistent'): ?>
        <article class="card">
            <h3>Assistenten Funktionen</h3>
            <p>Gruppenliste light, Geburtstage und Einladungen/QR.</p>
            <a class="btn" href="groups.php">Zu den Gruppen</a>
        </article>
    <?php endif; ?>

    <?php if ($role === 'geschaeftsstelle'): ?>
        <article class="card">
            <h3>Geschaeftsstelle Funktionen</h3>
            <p>Gruppen CRUD, Uebungsleiter/Assistenten CRUD, Teilnehmerlisten und Mitgliedsnummernpflege.</p>
            <a class="btn" href="groups.php">Gruppen verwalten</a>
        </article>
    <?php endif; ?>
</div>
<?php render_footer(); ?>
