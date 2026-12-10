<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

$status = filter_input(INPUT_GET, 'code', FILTER_VALIDATE_INT);
if (!in_array($status, [403, 404, 500], true)) {
    $status = 404;
}

$pages = [
    403 => ['Akses ditolak', 'Anda tidak memiliki izin untuk membuka halaman ini.'],
    404 => ['Halaman tidak ditemukan', 'Halaman yang diminta tidak tersedia atau alamatnya salah.'],
    500 => ['Terjadi kesalahan', 'Aplikasi sedang mengalami kendala. Silakan coba kembali nanti.'],
];

app_log('warning', 'HTTP error page shown', [
    'status' => $status,
    'path' => (string) ($_SERVER['REDIRECT_URL'] ?? $_SERVER['REQUEST_URI'] ?? ''),
]);
render_http_error_page($status, $pages[$status][0], $pages[$status][1]);
