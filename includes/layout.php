<?php

function render_header(string $title): void
{
    ?>
    <!doctype html>
    <html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <base href="<?= e(base_url()) ?>">
        <title><?= e($title) ?> - EVENT SCHOOL</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
        <link href="assets/css/app.css?v=<?= (int) filemtime(__DIR__ . '/../assets/css/app.css') ?>" rel="stylesheet">
    </head>
    <body class="app-body">
    <?php
}

function render_footer(): void
{
    ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    (() => {
        const sidebar = document.getElementById('appSidebar');
        if (!sidebar) {
            return;
        }

        sidebar.querySelectorAll('a.sidebar-link, a.sidebar-sub-link').forEach((link) => {
            link.addEventListener('click', () => {
                if (window.matchMedia('(max-width: 991.98px)').matches) {
                    bootstrap.Offcanvas.getOrCreateInstance(sidebar).hide();
                }
            });
        });
    })();
    (() => {
        document.querySelectorAll('form[method="post"]').forEach((form) => {
            form.addEventListener('submit', (event) => {
                const btn = event.submitter || form.querySelector('button[type="submit"]');
                if (btn && !btn.disabled && !form.classList.contains('logout-form')) {
                    setTimeout(() => {
                        btn.dataset.originalHtml = btn.innerHTML;
                        btn.disabled = true;
                        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Memproses...';
                    }, 0);
                }
            });
        });
    })();
    </script>
    </body>
    </html>
    <?php
}

function app_current_route(): string
{
    $script = parse_url((string) ($_SERVER['SCRIPT_NAME'] ?? ''), PHP_URL_PATH);
    $route = trim(is_string($script) ? $script : '', '/');
    $base = trim(base_url(), '/');

    if ($base !== '' && str_starts_with($route, $base . '/')) {
        $route = substr($route, strlen($base) + 1);
    }

    return $route;
}

function render_role_sidebar(string $role): void
{
    $isAdmin = $role === 'admin';
    $menu = $isAdmin
        ? [
            ['label' => 'Dashboard', 'href' => 'admin/dashboard.php', 'icon' => 'bi-speedometer2'],
            ['label' => 'Manajemen Lomba', 'href' => 'admin/lomba/index.php', 'icon' => 'bi-award'],
            ['label' => 'Manajemen Peserta', 'href' => 'admin/peserta/index.php', 'icon' => 'bi-person-badge', 'children' => [
                ['label' => 'Data Peserta', 'href' => 'admin/peserta/index.php'],
                ['label' => 'Pendaftaran Peserta', 'href' => 'admin/pendaftaran/index.php'],
                ['label' => 'Manajemen Tim', 'href' => 'admin/tim/index.php'],
            ]],
            ['label' => 'Jadwal & Sesi', 'href' => 'admin/jadwal/index.php', 'icon' => 'bi-calendar-week', 'children' => [
                ['label' => 'Kalender & Jadwal', 'href' => 'admin/jadwal/index.php'],
                ['label' => 'Manajemen Sesi', 'href' => 'admin/jadwal/sesi.php'],
                ['label' => 'Pengelolaan Lokasi', 'href' => 'admin/jadwal/lokasi.php'],
                ['label' => 'Pengaturan Jadwal', 'href' => 'admin/jadwal/pengaturan.php'],
            ]],
            ['label' => 'Manajemen RFID', 'href' => 'admin/rfid/index.php', 'icon' => 'bi-credit-card-2-front'],
            ['label' => 'Kehadiran & Progres ALL', 'href' => 'admin/absensi/index.php', 'icon' => 'bi-person-check', 'children' => [
                ['label' => 'Verifikasi Kode', 'href' => 'admin/absensi/index.php'],
                ['label' => 'Absensi RFID', 'href' => 'admin/absensi/rfid.php'],
                ['label' => 'Riwayat Kehadiran', 'href' => 'admin/absensi/riwayat.php'],
                ['label' => 'Progres ALL', 'href' => 'admin/absensi/progres.php'],
            ]],
            ['label' => 'Sertifikat', 'href' => 'admin/sertifikat/index.php', 'icon' => 'bi-file-earmark-pdf', 'children' => [
                ['label' => 'Daftar Sertifikat', 'href' => 'admin/sertifikat/index.php'],
                ['label' => 'Pengaturan Sertifikat', 'href' => 'admin/sertifikat/pengaturan.php'],
            ]],
        ]
        : [
            ['label' => 'Dashboard', 'href' => 'peserta/dashboard.php', 'icon' => 'bi-house'],
            ['label' => 'Profil Saya', 'href' => 'peserta/profil.php', 'icon' => 'bi-person-circle', 'children' => [
                ['label' => 'Data Profil', 'href' => 'peserta/profil.php'],
                ['label' => 'Kartu Peserta', 'href' => 'peserta/kartu.php'],
            ]],
            ['label' => 'Daftar Lomba', 'href' => 'peserta/lomba/index.php', 'icon' => 'bi-grid'],
            ['label' => 'Lomba Saya', 'href' => 'peserta/pendaftaran/index.php', 'icon' => 'bi-award'],
            ['label' => 'Tim Saya', 'href' => 'peserta/tim/index.php', 'icon' => 'bi-people'],
            ['label' => 'RFID Saya', 'href' => 'peserta/rfid.php', 'icon' => 'bi-credit-card-2-front'],
            ['label' => 'Jadwal Lomba', 'href' => 'peserta/jadwal.php', 'icon' => 'bi-calendar-week'],
            ['label' => 'Kehadiran Saya', 'href' => 'peserta/absensi.php', 'icon' => 'bi-clock-history', 'children' => [
                ['label' => 'Riwayat Kehadiran', 'href' => 'peserta/absensi.php'],
                ['label' => 'Progres Kehadiran ALL', 'href' => 'peserta/progres.php'],
            ]],
            ['label' => 'Sertifikat', 'href' => 'peserta/sertifikat/index.php', 'icon' => 'bi-file-earmark-pdf'],
        ];
    $currentRoute = app_current_route();
    ?>
    <aside class="app-sidebar offcanvas-lg offcanvas-start" id="appSidebar" tabindex="-1" aria-label="Navigasi utama">
            <div class="offcanvas-header d-lg-none">
                <strong><?= $isAdmin ? 'Menu Admin' : 'Menu Peserta' ?></strong>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas" aria-label="Tutup menu"></button>
            </div>
            <div class="offcanvas-body">
                <a class="sidebar-brand" href="<?= $isAdmin ? 'admin/dashboard.php' : 'peserta/dashboard.php' ?>">
                    <span class="brand-icon bg-transparent p-0" style="width: 48px; height: 48px;"><img src="assets/img/logo-sterida.png" alt="Logo SMK PGRI 2 Ponorogo" style="width: 100%; height: 100%; object-fit: contain;"></span>
                    <span><strong>EVENT SCHOOL</strong><small><?= $isAdmin ? 'Admin Panel' : 'Peserta' ?></small></span>
                </a>
                <div class="sidebar-account">
                    <span class="sidebar-account-label"><?= $isAdmin ? 'Administrator' : 'Akun Peserta' ?></span>
                    <strong><?= e($_SESSION['auth']['name'] ?? '') ?></strong>
                </div>
                <nav class="sidebar-nav">
                    <?php foreach ($menu as $idx => $item):
                        $children = $item['children'] ?? [];
                        $active = $currentRoute === $item['href'];
                        foreach ($children as $child) {
                            $active = $active || $currentRoute === $child['href'];
                        }
                        $collapseId = 'sidebarSubmenu' . $idx;
                        ?>
                        <div class="sidebar-group">
                            <?php if ($children): ?>
                                <button type="button" class="sidebar-link sidebar-toggle<?= $active ? ' active' : '' ?>"
                                    data-bs-toggle="collapse" data-bs-target="#<?= e($collapseId) ?>"
                                    aria-expanded="<?= $active ? 'true' : 'false' ?>" aria-controls="<?= e($collapseId) ?>">
                                    <i class="bi <?= e($item['icon']) ?>"></i>
                                    <span class="flex-grow-1"><?= e($item['label']) ?></span>
                                    <i class="bi bi-chevron-down sidebar-chevron" aria-hidden="true"></i>
                                </button>
                                <div class="collapse<?= $active ? ' show' : '' ?>" id="<?= e($collapseId) ?>">
                                    <div class="sidebar-subnav">
                                        <?php foreach ($children as $child): ?>
                                            <a class="sidebar-sub-link<?= $currentRoute === $child['href'] ? ' active' : '' ?>" href="<?= e($child['href']) ?>"<?= $currentRoute === $child['href'] ? ' aria-current="page"' : '' ?>>
                                                <?= e($child['label']) ?>
                                            </a>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php else: ?>
                                <a class="sidebar-link<?= $active ? ' active' : '' ?>" href="<?= e($item['href']) ?>"<?= $active ? ' aria-current="page"' : '' ?>>
                                    <i class="bi <?= e($item['icon']) ?>"></i><span><?= e($item['label']) ?></span>
                                </a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </nav>
                <div class="sidebar-footer">
                    <?php if ($isAdmin): ?>
                        <a class="sidebar-utility-link<?= $currentRoute === 'admin/profil.php' ? ' active' : '' ?>" href="admin/profil.php"><i class="bi bi-person-circle"></i><span>Profil Admin</span></a>
                        <a class="sidebar-utility-link<?= $currentRoute === 'admin/pengujian.php' ? ' active' : '' ?>" href="admin/pengujian.php"><i class="bi bi-clipboard2-check"></i><span>Pengujian Aplikasi</span></a>
                        <a class="sidebar-utility-link<?= $currentRoute === 'admin/logs.php' ? ' active' : '' ?>" href="admin/logs.php"><i class="bi bi-activity"></i><span>Monitoring Error</span></a>
                    <?php endif; ?>
                    <form class="logout-form" method="post" action="auth/logout.php">
                        <?= csrf_field() ?>
                        <button type="submit" class="sidebar-utility-link"><i class="bi bi-box-arrow-right"></i><span>Logout</span></button>
                    </form>
                </div>
            </div>
        </aside>
    <?php
}

function render_workspace_shell(string $role, string $title, string $content): void
{
    render_header($title);
    $isAdmin = $role === 'admin';
    ?>
    <div class="app-layout">
        <?php render_role_sidebar($role); ?>
        <main class="app-main">
            <header class="app-topbar">
                <button class="btn btn-light app-menu-toggle d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#appSidebar" aria-controls="appSidebar" aria-label="Buka menu">
                    <i class="bi bi-list"></i>
                </button>
                <div class="app-topbar-context">
                    <strong>Classmeet SMK PGRI 2 Ponorogo</strong>
                    <span><?= $isAdmin ? 'Panel Administrasi' : 'Portal Peserta' ?></span>
                </div>
                <span class="badge rounded-pill text-bg-success"><?= e($_SESSION['auth']['name'] ?? '') ?></span>
            </header>
            <div class="app-content"><?= $content ?></div>
        </main>
    </div>
    <?php
    render_footer();
}

function render_admin_shell(string $title, string $content): void
{
    render_workspace_shell('admin', $title, $content);
}

function render_participant_shell(string $title, string $content): void
{
    render_workspace_shell('participant', $title, $content);
}
