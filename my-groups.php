<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login(['sportler']);
$stmt = db()->prepare(
    'SELECT g.id AS group_id, g.name, g.description, g.whatsapp_join_url, m.joined_at, m.left_at
     FROM athlete_group_memberships m
     INNER JOIN training_groups g ON g.id = m.group_id
     WHERE m.athlete_id = :athlete_id
     ORDER BY m.left_at IS NULL DESC, g.name ASC'
);
$stmt->execute(['athlete_id' => $user['id']]);
$memberships = $stmt->fetchAll();

$coachNamesByGroup = [];
if ($memberships !== []) {
    $groupIds = array_values(array_unique(array_map(static function (array $row): int {
        return (int) $row['group_id'];
    }, $memberships)));
    $placeholders = implode(',', array_fill(0, count($groupIds), '?'));
    $coachStmt = db()->prepare(
        "SELECT gc.group_id, c.first_name, c.last_name
         FROM group_coaches gc
         INNER JOIN coaches c ON c.id = gc.coach_id
         WHERE gc.group_id IN ({$placeholders})
         ORDER BY c.last_name, c.first_name"
    );
    $coachStmt->execute($groupIds);
    foreach ($coachStmt->fetchAll() as $coachRow) {
        $groupId = (int) $coachRow['group_id'];
        $coachNamesByGroup[$groupId][] = trim((string) $coachRow['first_name'] . ' ' . (string) $coachRow['last_name']);
    }
}

render_header('Meine Gruppen', $user);
?>
<div class="table-wrap">
    <table>
        <thead>
        <tr>
            <th>Gruppe</th>
            <th>Beschreibung</th>
            <th>Eintritt</th>
            <th>Austritt</th>
            <th>Status</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($memberships as $row): ?>
            <?php $isActive = $row['left_at'] === null; ?>
            <tr>
                <td>
                    <?php echo e((string) $row['name']); ?>
                    <?php if (trim((string) ($row['whatsapp_join_url'] ?? '')) !== ''): ?>
                        <br>
                        <small><a href="<?php echo e((string) $row['whatsapp_join_url']); ?>" target="_blank" rel="noopener">WhatsApp-Link</a></small>
                    <?php endif; ?>
                </td>
                <td><?php echo $isActive ? e((string) ($row['description'] ?? '')) : ''; ?></td>
                <td><?php echo e((string) $row['joined_at']); ?></td>
                <td><?php echo e((string) ($row['left_at'] ?? '')); ?></td>
                <td><?php echo $isActive ? 'Aktiv' : 'Inaktiv'; ?></td>
            </tr>
            <?php if ($isActive): ?>
                <tr>
                    <td colspan="5">
                        <small>
                            <strong>Übungsleiter:</strong>
                            <?php
                            $coachNames = $coachNamesByGroup[(int) $row['group_id']] ?? [];
                            echo e($coachNames === [] ? 'Keine Übungsleiter zugeordnet.' : implode(', ', $coachNames));
                            ?>
                        </small>
                    </td>
                </tr>
            <?php endif; ?>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php render_footer(); ?>
