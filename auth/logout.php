<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    render_http_error_page(405, 'Metode tidak diizinkan', 'Logout harus dilakukan melalui tombol di dalam aplikasi.');
}
verify_csrf();

logout();
redirect('/auth/login.php');
