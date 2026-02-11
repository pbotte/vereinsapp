<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login(['geschaeftsstelle']);
$pdo = db();
$errors = [];

if (request_is_post()) {
    verify_csrf_or_fail();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'update_member_id') {
            $athleteId = (int) ($_POST['athlete_id'] ?? 0);
            $clubMemberId = trim((string) ($_POST['club_member_id'] ?? ''));
            if ($athleteId < 1) {
                throw new RuntimeException('Sportler fehlt.');
            }

            $stmt = $pdo->prepare('UPDATE athletes SET club_member_id = :club_member_id WHERE id = :id');
            $stmt->execute([
                'club_member_id' => $clubMemberId === '' ? null : $clubMemberId,
                'id' => $athleteId,
            ]);
            audit_log('update', 'athlete_club_member_id', $athleteId, ['club_member_id' => $clubMemberId]);
            set_flash('success', 'VereinsMitgliedsID gespeichert.');

            $qs = '';
            if (isset($_POST['group_filter']) && $_POST['group_filter'] !== '') {
                $qs = '?group_id=' . rawurlencode((string) $_POST['group_filter']);
            }
            redirect('participants.php' . $qs);
        }
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}

$groupFilter = (int) ($_GET['group_id'] ?? 0);
$groups = $pdo->query('SELECT id, name FROM training_groups ORDER BY name')->fetchAll();

$where = '';
$params = [];
if ($groupFilter > 0) {
    $where = 'WHERE g.id = :group_id';
    $params['group_id'] = $groupFilter;
}

$athleteSql =
    'SELECT g.name AS group_name, a.id AS athlete_id, a.turn_id, a.club_member_id, a.first_name, a.last_name, a.birthdate,
            a.mobile, a.email, m.joined_at
     FROM athlete_group_memberships m
     INNER JOIN training_groups g ON g.id = m.group_id
     INNER JOIN athletes a ON a.id = m.athlete_id
     ' . $where . ' ' . ($where === '' ? 'WHERE' : 'AND') . ' m.left_at IS NULL
     ORDER BY g.name, a.last_name, a.first_name';
$athleteStmt = $pdo->prepare($athleteSql);
$athleteStmt->execute($params);
$athletes = $athleteStmt->fetchAll();

$coachSql =
    'SELECT g.name AS group_name, c.turn_id, c.club_member_id, c.first_name, c.last_name, c.birthdate, c.mobile, c.email
     FROM group_coaches gc
     INNER JOIN training_groups g ON g.id = gc.group_id
     INNER JOIN coaches c ON c.id = gc.coach_id
     ' . $where . '
     ORDER BY g.name, c.last_name, c.first_name';
$coachStmt = $pdo->prepare($coachSql);
$coachStmt->execute($params);
$coaches = $coachStmt->fetchAll();

$assistantSql =
    'SELECT g.name AS group_name, a.turn_id, a.club_member_id, a.first_name, a.last_name, a.birthdate, a.mobile, a.email
     FROM group_assistants ga
     INNER JOIN training_groups g ON g.id = ga.group_id
     INNER JOIN assistants a ON a.id = ga.assistant_id
     ' . $where . '
     ORDER BY g.name, a.last_name, a.first_name';
$assistantStmt = $pdo->prepare($assistantSql);
$assistantStmt->execute($params);
$assistants = $assistantStmt->fetchAll();

render_header('Alle Teilnehmerlisten', $user);
?>
<?php foreach ($errors as $error): ?>
    <div class="flash flash-error"><?php echo e($error); ?></div>
<?php endforeach; ?>
<div class="form-card">
    <h2>Filter</h2>
    <form method="get" class="inline-form">
        <label for="group_id">Gruppe</label>
        <select id="group_id" name="group_id">
            <option value="0">Alle Gruppen</option>
            <?php foreach ($groups as $group): ?>
                <option value="<?php echo e((string) $group['id']); ?>" <?php echo $groupFilter === (int) $group['id'] ? 'selected' : ''; ?>>
                    <?php echo e((string) $group['name']); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn-secondary">Anzeigen</button>
    </form>
</div>

<section class="form-card" style="margin-top:14px">
    <h2>Aktive Sportler pro Gruppe</h2>
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Gruppe</th>
                <th>Name</th>
                <th>TurnID</th>
                <th>MitgliedsID</th>
                <th>Geburtsdatum</th>
                <th>Kontakt</th>
                <th>Eintritt</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($athletes as $a): ?>
                <tr>
                    <td><?php echo e((string) $a['group_name']); ?></td>
                    <td><?php echo e((string) $a['last_name'] . ', ' . $a['first_name']); ?></td>
                    <td><?php echo e((string) $a['turn_id']); ?></td>
                    <td>
                        <form method="post" class="inline-form">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="update_member_id">
                            <input type="hidden" name="athlete_id" value="<?php echo e((string) $a['athlete_id']); ?>">
                            <input type="hidden" name="group_filter" value="<?php echo e((string) $groupFilter); ?>">
                            <input name="club_member_id" value="<?php echo e((string) ($a['club_member_id'] ?? '')); ?>" placeholder="Mitgliedsnummer">
                            <button type="submit" class="btn-secondary">Speichern</button>
                        </form>
                    </td>
                    <td><?php echo e((string) $a['birthdate']); ?></td>
                    <td><?php echo e((string) ($a['mobile'] ?? '')); ?><br><?php echo e((string) ($a['email'] ?? '')); ?></td>
                    <td><?php echo e((string) $a['joined_at']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="form-card" style="margin-top:14px">
    <h2>Uebungsleiter pro Gruppe</h2>
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Gruppe</th>
                <th>Name</th>
                <th>TurnID</th>
                <th>MitgliedsID</th>
                <th>Geburtsdatum</th>
                <th>Kontakt</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($coaches as $c): ?>
                <tr>
                    <td><?php echo e((string) $c['group_name']); ?></td>
                    <td><?php echo e((string) $c['last_name'] . ', ' . $c['first_name']); ?></td>
                    <td><?php echo e((string) $c['turn_id']); ?></td>
                    <td><?php echo e((string) ($c['club_member_id'] ?? '')); ?></td>
                    <td><?php echo e((string) $c['birthdate']); ?></td>
                    <td><?php echo e((string) ($c['mobile'] ?? '')); ?><br><?php echo e((string) ($c['email'] ?? '')); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="form-card" style="margin-top:14px">
    <h2>Assistenten pro Gruppe</h2>
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Gruppe</th>
                <th>Name</th>
                <th>TurnID</th>
                <th>MitgliedsID</th>
                <th>Geburtsdatum</th>
                <th>Kontakt</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($assistants as $a): ?>
                <tr>
                    <td><?php echo e((string) $a['group_name']); ?></td>
                    <td><?php echo e((string) $a['last_name'] . ', ' . $a['first_name']); ?></td>
                    <td><?php echo e((string) $a['turn_id']); ?></td>
                    <td><?php echo e((string) ($a['club_member_id'] ?? '')); ?></td>
                    <td><?php echo e((string) $a['birthdate']); ?></td>
                    <td><?php echo e((string) ($a['mobile'] ?? '')); ?><br><?php echo e((string) ($a['email'] ?? '')); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php render_footer(); ?>
