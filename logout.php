<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$user = current_user();
if ($user !== null) {
    audit_log('logout', $user['role'], (int) $user['id']);
}

logout_user();
redirect('index.php');
