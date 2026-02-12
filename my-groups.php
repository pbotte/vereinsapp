<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = require_login(['sportler']);
$stmt = db()->prepare(
    'SELECT g.name, g.description, g.whatsapp_join_url, m.joined_at, m.left_at
     FROM athlete_group_memberships m
     INNER JOIN training_groups g ON g.id = m.group_id
     WHERE m.athlete_id = :athlete_id
     ORDER BY m.left_at IS NULL DESC, g.name ASC'
);
$stmt->execute(['athlete_id' => $user['id']]);
$memberships = $stmt->fetchAll();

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
            <tr>
                <td>
                    <?php echo e((string) $row['name']); ?>
                    <?php if (trim((string) ($row['whatsapp_join_url'] ?? '')) !== ''): ?>
                        <br>
                        <small><a href="<?php echo e((string) $row['whatsapp_join_url']); ?>" target="_blank" rel="noopener">WhatsApp-Link</a></small>
                    <?php endif; ?>
                </td>
                <td><?php echo e((string) ($row['description'] ?? '')); ?></td>
                <td><?php echo e((string) $row['joined_at']); ?></td>
                <td><?php echo e((string) ($row['left_at'] ?? '')); ?></td>
                <td><?php echo $row['left_at'] === null ? 'Aktiv' : 'Inaktiv'; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php render_footer(); ?>
