<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (!is_logged_in()) {
    redirect('/auth/login.php');
}

redirect($_SESSION['auth']['type'] === 'admin'
    ? '/admin/dashboard.php'
    : '/peserta/dashboard.php');