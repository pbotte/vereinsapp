<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login(['uebungsleiter']);
$pdo = db();

$allowedGroupIds = allowed_group_ids_for_user($pdo, $user);
if ($allowedGroupIds === []) {
    render_header('Sportler austragen', $user);
    echo '<div class="flash flash-error">Es sind aktuell keine Gruppen zugeordnet.</div>';
    render_footer();
    return;
}

$placeholders = implode(',', array_fill(0, count($allowedGroupIds), '?'));
$groupStmt = $pdo->prepare("SELECT id, name, description FROM training_groups WHERE id IN ({$placeholders}) ORDER BY name");
$groupStmt->execute($allowedGroupIds);
$groups = $groupStmt->fetchAll();

$selectedGroupId = (int) ($_GET['group_id'] ?? 0);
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

$selectedGroup = null;
foreach ($groups as $groupItem) {
    if ((int) $groupItem['id'] === $selectedGroupId) {
        $selectedGroup = $groupItem;
        break;
    }
}

$participants = [];
if ($selectedGroup !== null) {
    $participantStmt = $pdo->prepare(
        'SELECT a.id, a.first_name, a.last_name, a.birthdate, a.mobile
         FROM athlete_group_memberships m
         INNER JOIN athletes a ON a.id = m.athlete_id
         WHERE m.group_id = :group_id AND m.left_at IS NULL
         ORDER BY a.last_name, a.first_name'
    );
    $participantStmt->execute(['group_id' => $selectedGroup['id']]);
    $participants = $participantStmt->fetchAll();
}

render_header('Sportler austragen', $user);
?>
<?php if ($showGroupPicker): ?>
    <div class="form-card" style="margin-bottom:14px">
        <form method="get" class="inline-form">
            <label for="group_id_filter">Gruppe anzeigen</label>
            <select id="group_id_filter" name="group_id">
                <?php foreach ($groups as $groupOption): ?>
                    <option value="<?php echo e((string) $groupOption['id']); ?>" <?php echo ((int) $groupOption['id'] === $selectedGroupId) ? 'selected' : ''; ?>>
                        <?php echo e((string) $groupOption['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn-secondary">Anzeigen</button>
        </form>
    </div>
<?php endif; ?>

<?php if ($selectedGroup !== null): ?>
    <section class="card">
        <h2><?php echo e((string) $selectedGroup['name']); ?></h2>
        <p class="muted"><?php echo e((string) ($selectedGroup['description'] ?? '')); ?></p>
        <p>Hier koennen Sportler aus dieser Gruppe ausgetragen werden.</p>

        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Name</th>
                    <th>Geburtsdatum</th>
                    <th>Alter</th>
                    <th>Kontakt</th>
                    <th>Aktion</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($participants as $participant): ?>
                    <tr>
                        <td><?php echo e((string) $participant['last_name'] . ', ' . $participant['first_name']); ?></td>
                        <td><?php echo e((string) $participant['birthdate']); ?></td>
                        <td><?php echo e((string) (calculate_age((string) $participant['birthdate']) ?? '-')); ?></td>
                        <td><?php echo e((string) ($participant['mobile'] ?? '')); ?></td>
                        <td>
                            <a
                                class="btn btn-danger"
                                href="athlete-leave.php?group_id=<?php echo e((string) $selectedGroup['id']); ?>&athlete_id=<?php echo e((string) $participant['id']); ?>"
                            >
                                Austragen
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
<?php render_footer(); ?>
