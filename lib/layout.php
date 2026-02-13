<?php

declare(strict_types=1);

function navigation_items(?array $user): array
{
    if ($user === null) {
        return [];
    }

    $role = $user['role'];
    $items = [
        ['href' => 'dashboard.php', 'label' => 'Dashboard'],
    ];

    if (in_array($role, ['geschaeftsstelle', 'uebungsleiter', 'assistent'], true)) {
        $items[] = ['href' => 'groups.php', 'label' => 'Gruppen'];
    }

    if (in_array($role, ['uebungsleiter', 'assistent'], true)) {
        $items[] = ['href' => 'birthdays.php', 'label' => 'Geburtstagskinder'];
    }

    if (in_array($role, ['geschaeftsstelle', 'uebungsleiter', 'assistent'], true)) {
        $items[] = ['href' => 'invitations.php', 'label' => 'Einladungen'];
    }

    if ($role === 'uebungsleiter') {
        $items[] = ['href' => 'assistants.php', 'label' => 'Assistenten'];
        $items[] = ['href' => 'groups-leave.php', 'label' => 'Sportler austragen'];
        $items[] = ['href' => 'reset-passwords.php', 'label' => 'Passwort zurücksetzen'];
    }

    if ($role === 'geschaeftsstelle') {
        $items[] = ['href' => 'staff.php?type=geschaeftsstelle', 'label' => 'Mitarbeitende'];
        $items[] = ['href' => 'participants.php', 'label' => 'Teilnehmerlisten'];
        $items[] = ['href' => 'logs.php', 'label' => 'Protokoll'];
    }

    $items[] = ['href' => 'profile.php', 'label' => 'Profil'];

    if ($role === 'sportler') {
        $items[] = ['href' => 'my-groups.php', 'label' => 'Meine Gruppen'];
        $items[] = ['href' => 'password.php', 'label' => 'Passwort ändern'];
        $items[] = ['href' => 'delete-account.php', 'label' => 'Konto löschen'];
    }

    if ($role !== 'sportler') {
        $items[] = ['href' => 'password.php', 'label' => 'Passwort ändern'];
    }

    $items[] = ['href' => 'logout.php', 'label' => 'Logout'];

    return $items;
}

function render_header(string $title, ?array $user = null): void
{
    $user ??= current_user();
    $settings = app_settings();
    $clubName = (string) ($settings['club_name'] ?? 'Turn-App');
    $navItems = navigation_items($user);
    $currentPath = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $cssVersion = file_exists(APP_ROOT . '/assets/css/app.css') ? (string) filemtime(APP_ROOT . '/assets/css/app.css') : '1';
    $jsVersion = file_exists(APP_ROOT . '/assets/js/app.js') ? (string) filemtime(APP_ROOT . '/assets/js/app.js') : '1';

    echo '<!DOCTYPE html>';
    echo '<html lang="de">';
    echo '<head>';
    echo '<meta charset="UTF-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1.0">';
    echo '<title>' . e($title) . ' - ' . e($clubName) . '</title>';
    echo '<link rel="stylesheet" href="assets/css/app.css?v=' . e($cssVersion) . '">';
    echo '<script src="assets/js/app.js?v=' . e($jsVersion) . '" defer></script>';
    echo '</head>';
    echo '<body>';
    echo '<div class="app-shell">';
    echo '<aside id="sidebar" class="sidebar">';
    echo '<div class="sidebar-head">';
    echo '<div class="club-name">' . e($clubName) . '</div>';
    if ($user !== null) {
        echo '<div class="role-chip">' . e(role_label((string) $user['role'])) . '</div>';
    }
    echo '</div>';

    echo '<nav class="main-nav">';
    foreach ($navItems as $item) {
        $href = $item['href'];
        $linkPath = basename((string) parse_url($href, PHP_URL_PATH));
        $active = $currentPath === $linkPath ? ' active' : '';
        echo '<a class="nav-link' . $active . '" href="' . e($href) . '">' . e($item['label']) . '</a>';
    }
    echo '</nav>';
    echo '</aside>';

    echo '<div class="main-area">';
    echo '<header class="topbar">';
    echo '<button id="menuToggle" class="menu-toggle" type="button" aria-label="Menü einblenden">';
    echo '<span></span><span></span><span></span>';
    echo '</button>';
    echo '<h1>' . e($title) . '</h1>';
    if ($user !== null) {
        $displayName = trim((string) $user['first_name'] . ' ' . (string) $user['last_name']);
        if ($displayName === '') {
            $displayName = 'Profil';
        }
        echo '<a class="topbar-user topbar-user-link" href="profile.php" aria-label="Profil öffnen">' . e($displayName) . '</a>';
    }
    echo '</header>';

    echo '<main class="content">';
    $flashes = consume_flashes();
    if ($flashes !== []) {
        echo '<div class="toast-stack" aria-live="polite" aria-atomic="true">';
        foreach ($flashes as $flash) {
            $rawType = strtolower(trim((string) ($flash['type'] ?? 'success')));
            if (in_array($rawType, ['error', 'danger'], true)) {
                $type = 'error';
            } elseif (in_array($rawType, ['warning', 'warn', 'hinweis', 'notice', 'info'], true)) {
                $type = 'warning';
            } else {
                $type = 'success';
            }
            echo '<div class="flash flash-' . e($type) . ' toast" data-toast data-timeout="2000">' . e((string) $flash['message']) . '</div>';
        }
        echo '</div>';
    }
}

function render_footer(): void
{
    echo '</main>';
    echo '</div>';
    echo '</div>';
    echo '</body>';
    echo '</html>';
}
