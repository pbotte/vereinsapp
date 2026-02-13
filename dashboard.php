<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function dashboard_icon_svg(string $icon): string
{
    switch ($icon) {
        case 'PR':
            return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="7" r="4"></circle><path d="M4 21a8 8 0 0 1 16 0"></path></svg>';
        case 'GR':
            return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="3" y="5" width="18" height="14" rx="2"></rect><path d="M3 10h18"></path><path d="M8 14h3"></path></svg>';
        case 'GK':
            return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="3" y="5" width="18" height="16" rx="2"></rect><path d="M16 3v4M8 3v4M3 11h18"></path></svg>';
        case 'AU':
            return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="10" cy="8" r="4"></circle><path d="M2 20a8 8 0 0 1 16 0"></path><path d="M17 11h5"></path></svg>';
        case 'AS':
            return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="9" cy="8" r="3"></circle><circle cx="17" cy="9" r="2.5"></circle><path d="M2 20a7 7 0 0 1 14 0"></path><path d="M14.5 20a5 5 0 0 1 7.5-4.3"></path></svg>';
        case 'PW':
            return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="8" cy="12" r="3"></circle><path d="M11 12h10M18 12v3M15 12v2"></path></svg>';
        case 'QR':
            return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3z"></path><path d="M14 14h3v3h-3zM19 14h2v2h-2zM17 19h4v2h-4z"></path></svg>';
        case 'TL':
            return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 6h13M8 12h13M8 18h13"></path><circle cx="4" cy="6" r="1"></circle><circle cx="4" cy="12" r="1"></circle><circle cx="4" cy="18" r="1"></circle></svg>';
        case 'LG':
            return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path><path d="M8 13h8M8 17h8"></path></svg>';
        case 'MG':
            return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 3h12l3 4-9 14L3 7z"></path><path d="M3 7h18"></path></svg>';
        case 'KL':
            return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 6h18"></path><path d="M8 6V4h8v2"></path><path d="M7 6l1 14h8l1-14"></path><path d="M10 10v7M14 10v7"></path></svg>';
        case 'UL':
            return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="8" cy="8" r="3"></circle><path d="M2 20a6 6 0 0 1 12 0"></path><path d="M14 8h8M18 4v8"></path></svg>';
        default:
            return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 12h16M12 4v16"></path></svg>';
    }
}

function dashboard_link_meta_for(string $href, string $label): array
{
    $exactMeta = [
        'staff.php?type=uebungsleiter' => ['icon' => 'UL', 'description' => 'Übungsleiter verwalten'],
        'staff.php?type=assistent' => ['icon' => 'AS', 'description' => 'Assistenten verwalten'],
    ];
    if (isset($exactMeta[$href])) {
        return $exactMeta[$href];
    }

    $path = basename((string) parse_url($href, PHP_URL_PATH));
    $pathMeta = [
        'profile.php' => ['icon' => 'PR', 'description' => 'Eigene Daten und Kontakte bearbeiten'],
        'groups.php' => ['icon' => 'GR', 'description' => 'Gruppen und Teilnehmer anzeigen'],
        'birthdays.php' => ['icon' => 'GK', 'description' => 'Geburtstage nach Gruppen einsehen'],
        'groups-leave.php' => ['icon' => 'AU', 'description' => 'Sportler aus Gruppen austragen'],
        'assistants.php' => ['icon' => 'AS', 'description' => 'Assistenten anlegen und bearbeiten'],
        'reset-passwords.php' => ['icon' => 'PW', 'description' => 'Von Sportlern und Assistenten'],
        'invitations.php' => ['icon' => 'QR', 'description' => 'Einladungslinks und QR-Codes verwalten'],
        'participants.php' => ['icon' => 'TL', 'description' => 'Teilnehmerlisten und Mitgliedsnummern'],
        'logs.php' => ['icon' => 'LG', 'description' => 'Protokolle und Bereinigung'],
        'my-groups.php' => ['icon' => 'MG', 'description' => 'Eigene Gruppen und Status einsehen'],
        'password.php' => ['icon' => 'PW', 'description' => 'Persönliches Passwort ändern'],
        'delete-account.php' => ['icon' => 'KL', 'description' => 'Eigenes Konto dauerhaft löschen'],
    ];

    if (isset($pathMeta[$path])) {
        return $pathMeta[$path];
    }

    return ['icon' => 'SE', 'description' => $label . ' öffnen'];
}

function dashboard_quick_links(array $user): array
{
    $links = [];
    foreach (navigation_items($user) as $item) {
        $href = (string) ($item['href'] ?? '');
        if ($href === '' || $href === 'dashboard.php' || $href === 'logout.php') {
            continue;
        }

        $label = (string) ($item['label'] ?? $href);
        $meta = dashboard_link_meta_for($href, $label);
        $links[] = [
            'href' => $href,
            'label' => $label,
            'icon' => (string) $meta['icon'],
            'description' => (string) $meta['description'],
        ];
    }

    return $links;
}

function dashboard_birthday_date_for_year(int $year, int $month, int $day): ?DateTimeImmutable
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

function dashboard_signed_days_diff(DateTimeImmutable $from, DateTimeImmutable $to): int
{
    if ($to >= $from) {
        return (int) $from->diff($to)->days;
    }
    return -((int) $to->diff($from)->days);
}

function dashboard_birthday_delta_days(string $birthdate, DateTimeImmutable $today): ?int
{
    $birthDate = DateTimeImmutable::createFromFormat('!Y-m-d', $birthdate);
    if (!$birthDate) {
        return null;
    }

    $month = (int) $birthDate->format('m');
    $day = (int) $birthDate->format('d');
    $year = (int) $today->format('Y');
    $candidates = [];

    foreach ([$year - 1, $year, $year + 1] as $candidateYear) {
        $candidateDate = dashboard_birthday_date_for_year($candidateYear, $month, $day);
        if ($candidateDate instanceof DateTimeImmutable) {
            $candidates[] = dashboard_signed_days_diff($today, $candidateDate);
        }
    }

    if ($candidates === []) {
        return null;
    }

    usort($candidates, static function (int $a, int $b): int {
        $absCompare = abs($a) <=> abs($b);
        if ($absCompare !== 0) {
            return $absCompare;
        }
        return $a <=> $b;
    });

    return $candidates[0];
}

function dashboard_birthdays_within_days_count(PDO $pdo, string $role, int $userId, int $windowDays = 7): int
{
    if (!in_array($role, ['uebungsleiter', 'assistent'], true)) {
        return 0;
    }

    if ($role === 'uebungsleiter') {
        $stmt = $pdo->prepare(
            'SELECT DISTINCT a.id, a.birthdate
             FROM athlete_group_memberships agm
             INNER JOIN group_coaches gc ON gc.group_id = agm.group_id
             INNER JOIN athletes a ON a.id = agm.athlete_id
             WHERE gc.coach_id = :id AND agm.left_at IS NULL'
        );
    } else {
        $stmt = $pdo->prepare(
            'SELECT DISTINCT a.id, a.birthdate
             FROM athlete_group_memberships agm
             INNER JOIN group_assistants ga ON ga.group_id = agm.group_id
             INNER JOIN athletes a ON a.id = agm.athlete_id
             WHERE ga.assistant_id = :id AND agm.left_at IS NULL'
        );
    }
    $stmt->execute(['id' => $userId]);
    $athletes = $stmt->fetchAll();

    $today = new DateTimeImmutable('today');
    $count = 0;
    foreach ($athletes as $athlete) {
        $deltaDays = dashboard_birthday_delta_days((string) $athlete['birthdate'], $today);
        if ($deltaDays !== null && abs($deltaDays) <= $windowDays) {
            $count++;
        }
    }

    return $count;
}

$user = require_login();
$role = (string) $user['role'];
$pdo = db();

$stats = [];
if ($role === 'geschaeftsstelle') {
    $stats['Sportler'] = (int) $pdo->query('SELECT COUNT(*) FROM athletes')->fetchColumn();
    $stats['Übungsleiter'] = (int) $pdo->query('SELECT COUNT(*) FROM coaches')->fetchColumn();
    $stats['Assistenten'] = (int) $pdo->query('SELECT COUNT(*) FROM assistants')->fetchColumn();
    $stats['Gruppen'] = (int) $pdo->query('SELECT COUNT(*) FROM training_groups')->fetchColumn();
    $stats['Aktive Mitgliedschaften'] = (int) $pdo->query('SELECT COUNT(*) FROM athlete_group_memberships WHERE left_at IS NULL')->fetchColumn();
}

if ($role === 'uebungsleiter') {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM group_coaches WHERE coach_id = :id');
    $stmt->execute(['id' => $user['id']]);
    $stats['Meine Gruppen'] = (int) $stmt->fetchColumn();

    $stats['Geburtstagskinder'] = dashboard_birthdays_within_days_count($pdo, $role, (int) $user['id'], 7);
}

if ($role === 'assistent') {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM group_assistants WHERE assistant_id = :id');
    $stmt->execute(['id' => $user['id']]);
    $stats['Meine Gruppen'] = (int) $stmt->fetchColumn();

    $stats['Geburtstagskinder'] = dashboard_birthdays_within_days_count($pdo, $role, (int) $user['id'], 7);
}

if ($role === 'sportler') {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM athlete_group_memberships WHERE athlete_id = :id AND left_at IS NULL');
    $stmt->execute(['id' => $user['id']]);
    $stats['Meine aktiven Gruppen'] = (int) $stmt->fetchColumn();
}

$quickLinks = dashboard_quick_links($user);
$welcomeFirstName = trim((string) ($user['first_name'] ?? ''));
if ($welcomeFirstName === '') {
    $welcomeFirstName = trim((string) ($user['name'] ?? ''));
}

render_header('Dashboard', $user);
?>
<div class="grid dashboard-stats-grid">
    <article class="card dashboard-welcome-card">
        <h3>Willkommen, <?php echo e($welcomeFirstName); ?></h3>
        <div class="dashboard-welcome-role"><?php echo e(role_label($role)); ?></div>
    </article>
    <?php foreach ($stats as $label => $value): ?>
        <?php
        $statHref = null;
        $statHint = null;
        if ($label === 'Meine Gruppen') {
            $statHref = 'groups.php';
        } elseif ($label === 'Geburtstagskinder') {
            $statHref = 'birthdays.php';
            $statHint = '+-7 Tage';
        }
        ?>
        <?php if ($statHref !== null): ?>
            <a class="dashboard-stat-link" href="<?php echo e($statHref); ?>">
        <?php endif; ?>
        <article class="card<?php echo $statHref !== null ? ' dashboard-stat-card-clickable' : ''; ?>">
            <h3><?php echo e($label); ?></h3>
            <div style="font-size:2rem;font-weight:700"><?php echo e((string) $value); ?></div>
            <?php if ($statHint !== null): ?>
                <div class="muted" style="margin-top:4px;font-size:0.9rem"><?php echo e($statHint); ?></div>
            <?php endif; ?>
        </article>
        <?php if ($statHref !== null): ?>
            </a>
        <?php endif; ?>
    <?php endforeach; ?>
</div>

<?php if ($quickLinks !== []): ?>
    <section class="form-card dashboard-links-wrap" style="margin-top:14px">
        <h2>Schnellzugriff auf Unterseiten</h2>
        <p class="muted">Alle für dein Konto verfügbaren Bereiche im direkten Zugriff.</p>
        <div class="dashboard-links-grid">
            <?php foreach ($quickLinks as $link): ?>
                <a class="dashboard-link-card" href="<?php echo e($link['href']); ?>">
                    <span class="dashboard-link-icon"><?php echo dashboard_icon_svg((string) $link['icon']); ?></span>
                    <span class="dashboard-link-body">
                        <strong><?php echo e($link['label']); ?></strong>
                        <small><?php echo e($link['description']); ?></small>
                    </span>
                    <span class="dashboard-link-arrow">></span>
                </a>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
<?php render_footer(); ?>
