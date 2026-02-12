<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function format_birthdate_display(string $birthdate): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $birthdate);
    if (!$date) {
        return $birthdate;
    }

    return $date->format('d.m.Y');
}

function birthday_date_for_year(int $year, int $month, int $day): ?DateTimeImmutable
{
    $candidate = DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-%02d', $year, $month, $day));
    if ($candidate instanceof DateTimeImmutable) {
        return $candidate;
    }

    if ($month === 2 && $day === 29) {
        return DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-02-28', $year)) ?: null;
    }

    return null;
}

function birthday_relative_label(int $days, string $prefix): string
{
    if ($days === 0) {
        return 'Heute';
    }

    $word = $days === 1 ? 'Tag' : 'Tagen';
    return $prefix . ' ' . $days . ' ' . $word;
}

function birthday_status_for_today(string $birthdate, DateTimeImmutable $today): array
{
    $birthDate = DateTimeImmutable::createFromFormat('!Y-m-d', $birthdate);
    if (!$birthDate) {
        return [
            'bucket' => 2,
            'days' => 999999,
            'label' => '-',
        ];
    }

    $month = (int) $birthDate->format('m');
    $day = (int) $birthDate->format('d');
    $year = (int) $today->format('Y');
    $currentYearBirthday = birthday_date_for_year($year, $month, $day);
    if (!$currentYearBirthday) {
        return [
            'bucket' => 2,
            'days' => 999999,
            'label' => '-',
        ];
    }

    if ($currentYearBirthday > $today) {
        $daysUntil = (int) $today->diff($currentYearBirthday)->days;
        return [
            'bucket' => 2,
            'days' => $daysUntil,
            'label' => birthday_relative_label($daysUntil, 'in'),
        ];
    }

    $daysSince = (int) $currentYearBirthday->diff($today)->days;
    if ($daysSince === 0) {
        return [
            'bucket' => 1,
            'days' => 0,
            'label' => 'Heute',
        ];
    }
    if ($daysSince <= 14) {
        return [
            'bucket' => 0,
            'days' => $daysSince,
            'label' => birthday_relative_label($daysSince, 'vor'),
        ];
    }

    $nextYearBirthday = birthday_date_for_year($year + 1, $month, $day);
    if (!$nextYearBirthday) {
        return [
            'bucket' => 2,
            'days' => 999999,
            'label' => '-',
        ];
    }

    $daysUntil = (int) $today->diff($nextYearBirthday)->days;
    return [
        'bucket' => 2,
        'days' => $daysUntil,
        'label' => birthday_relative_label($daysUntil, 'in'),
    ];
}

function append_birthday_rows(array &$birthdayRows, array $participants, string $roleLabel, DateTimeImmutable $today): void
{
    foreach ($participants as $participant) {
        $status = birthday_status_for_today((string) $participant['birthdate'], $today);
        $birthdayRows[] = [
            'role_label' => $roleLabel,
            'last_name' => (string) $participant['last_name'],
            'first_name' => (string) $participant['first_name'],
            'birthdate' => (string) $participant['birthdate'],
            'age' => calculate_age((string) $participant['birthdate']),
            'status_label' => $status['label'],
            'sort_bucket' => (int) $status['bucket'],
            'sort_days' => (int) $status['days'],
        ];
    }
}

$user = require_login(['uebungsleiter', 'assistent']);
$pdo = db();
$allowedGroupIds = allowed_group_ids_for_user($pdo, $user);

if ($allowedGroupIds === []) {
    render_header('Geburtstagskinder', $user);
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
    if (!isset($_GET['group_id'])) {
        $selectedGroupId = (int) ($groups[0]['id'] ?? 0);
    } else {
        $isValidSelection = $selectedGroupId === 0;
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
}

$selectedGroup = null;
foreach ($groups as $groupItem) {
    if ((int) $groupItem['id'] === $selectedGroupId) {
        $selectedGroup = $groupItem;
        break;
    }
}

$birthdayRows = [];
if ($selectedGroup !== null || ($showGroupPicker && $selectedGroupId === 0)) {
    $today = new DateTimeImmutable('today');
    if ($showGroupPicker && $selectedGroupId === 0) {
        $allGroupPlaceholders = implode(',', array_fill(0, count($allowedGroupIds), '?'));
        $athleteStmt = $pdo->prepare(
            "SELECT a.id, a.first_name, a.last_name, a.birthdate
             FROM athlete_group_memberships m
             INNER JOIN athletes a ON a.id = m.athlete_id
             WHERE m.left_at IS NULL AND m.group_id IN ({$allGroupPlaceholders})
             GROUP BY a.id, a.first_name, a.last_name, a.birthdate
             ORDER BY a.last_name, a.first_name"
        );
        $athleteStmt->execute($allowedGroupIds);
        append_birthday_rows($birthdayRows, $athleteStmt->fetchAll(), 'Sportler', $today);

        $assistantStmt = $pdo->prepare(
            "SELECT a.id, a.first_name, a.last_name, a.birthdate
             FROM group_assistants ga
             INNER JOIN assistants a ON a.id = ga.assistant_id
             WHERE ga.group_id IN ({$allGroupPlaceholders})
             GROUP BY a.id, a.first_name, a.last_name, a.birthdate
             ORDER BY a.last_name, a.first_name"
        );
        $assistantStmt->execute($allowedGroupIds);
        append_birthday_rows($birthdayRows, $assistantStmt->fetchAll(), 'Assistent', $today);

        $coachStmt = $pdo->prepare(
            "SELECT c.id, c.first_name, c.last_name, c.birthdate
             FROM group_coaches gc
             INNER JOIN coaches c ON c.id = gc.coach_id
             WHERE gc.group_id IN ({$allGroupPlaceholders})
             GROUP BY c.id, c.first_name, c.last_name, c.birthdate
             ORDER BY c.last_name, c.first_name"
        );
        $coachStmt->execute($allowedGroupIds);
        append_birthday_rows($birthdayRows, $coachStmt->fetchAll(), 'Uebungsleiter', $today);
    } else {
        $athleteStmt = $pdo->prepare(
            'SELECT a.id, a.first_name, a.last_name, a.birthdate
             FROM athlete_group_memberships m
             INNER JOIN athletes a ON a.id = m.athlete_id
             WHERE m.group_id = :group_id AND m.left_at IS NULL
             ORDER BY a.last_name, a.first_name'
        );
        $athleteStmt->execute(['group_id' => $selectedGroup['id']]);
        append_birthday_rows($birthdayRows, $athleteStmt->fetchAll(), 'Sportler', $today);

        $assistantStmt = $pdo->prepare(
            'SELECT a.id, a.first_name, a.last_name, a.birthdate
             FROM group_assistants ga
             INNER JOIN assistants a ON a.id = ga.assistant_id
             WHERE ga.group_id = :group_id
             ORDER BY a.last_name, a.first_name'
        );
        $assistantStmt->execute(['group_id' => $selectedGroup['id']]);
        append_birthday_rows($birthdayRows, $assistantStmt->fetchAll(), 'Assistent', $today);

        $coachStmt = $pdo->prepare(
            'SELECT c.id, c.first_name, c.last_name, c.birthdate
             FROM group_coaches gc
             INNER JOIN coaches c ON c.id = gc.coach_id
             WHERE gc.group_id = :group_id
             ORDER BY c.last_name, c.first_name'
        );
        $coachStmt->execute(['group_id' => $selectedGroup['id']]);
        append_birthday_rows($birthdayRows, $coachStmt->fetchAll(), 'Uebungsleiter', $today);
    }

    usort($birthdayRows, static function (array $a, array $b): int {
        if ($a['sort_bucket'] !== $b['sort_bucket']) {
            return $a['sort_bucket'] <=> $b['sort_bucket'];
        }
        if ($a['sort_days'] !== $b['sort_days']) {
            if ($a['sort_bucket'] === 0) {
                return $b['sort_days'] <=> $a['sort_days'];
            }
            return $a['sort_days'] <=> $b['sort_days'];
        }
        $lastNameCompare = strcmp($a['last_name'], $b['last_name']);
        if ($lastNameCompare !== 0) {
            return $lastNameCompare;
        }
        return strcmp($a['first_name'], $b['first_name']);
    });
}

render_header('Geburtstagskinder', $user);
?>
<?php if ($showGroupPicker): ?>
    <div class="form-card" style="margin-bottom:14px">
        <form method="get" class="inline-form">
            <label for="group_id_filter">Gruppe anzeigen</label>
            <select id="group_id_filter" name="group_id">
                <option value="0" <?php echo $selectedGroupId === 0 ? 'selected' : ''; ?>>Alle meine Gruppen</option>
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

<?php if ($selectedGroup !== null || ($showGroupPicker && $selectedGroupId === 0)): ?>
    <section class="card">
        <?php if ($showGroupPicker && $selectedGroupId === 0): ?>
            <h2>Alle meine Gruppen</h2>
        <?php else: ?>
            <h2><?php echo e((string) $selectedGroup['name']); ?></h2>
            <p class="muted"><?php echo e((string) ($selectedGroup['description'] ?? '')); ?></p>
        <?php endif; ?>
        <p class="muted">Sortierung: zuerst letzte 14 Tage, dann heute, danach naechste Geburtstage.</p>

        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Rolle</th>
                    <th>Name</th>
                    <th>Geburtsdatum</th>
                    <th>Alter</th>
                    <th>Geburtstag</th>
                </tr>
                </thead>
                <tbody>
                <?php if ($birthdayRows === []): ?>
                    <tr>
                        <td colspan="5">Keine Personen in dieser Gruppe.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($birthdayRows as $row): ?>
                        <tr>
                            <td><?php echo e($row['role_label']); ?></td>
                            <td><?php echo e($row['last_name'] . ', ' . $row['first_name']); ?></td>
                            <td><?php echo e(format_birthdate_display($row['birthdate'])); ?></td>
                            <td><?php echo e($row['age'] === null ? '-' : (string) $row['age']); ?></td>
                            <td><?php echo e($row['status_label']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
<?php render_footer(); ?>
