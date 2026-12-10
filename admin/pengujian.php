<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../tests/suite_18_criteria.php';

require_admin();

$stateFile = dirname(__DIR__) . '/storage/logs/test_suite_state.json';

function load_test_suite_state(string $stateFile): array
{
    $defaultCriteria = [
        ['no' => 1, 'title' => 'Registrasi peserta berhasil', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 2, 'title' => 'Kode peserta berhasil dibuat', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 3, 'title' => 'Login peserta menggunakan kode berhasil', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 4, 'title' => 'UID RFID dapat didaftarkan', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 5, 'title' => 'Login atau pengenalan peserta menggunakan RFID berhasil', 'status' => 'Perlu Pengujian Manual', 'note' => 'Memerlukan perangkat RFID reader fisik.'],
        ['no' => 6, 'title' => 'UID tidak terdaftar ditolak', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 7, 'title' => 'Login Admin berhasil', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 8, 'title' => 'Dashboard menampilkan statistik', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 9, 'title' => 'Data event dapat dikelola', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 10, 'title' => 'Data peserta dapat dikelola', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 11, 'title' => 'Verifikasi menggunakan kode berhasil', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 12, 'title' => 'Verifikasi menggunakan RFID berhasil', 'status' => 'Perlu Pengujian Manual', 'note' => 'Memerlukan perangkat RFID reader fisik.'],
        ['no' => 13, 'title' => 'Peserta yang sudah hadir tidak dapat dicatat ulang', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 14, 'title' => 'Status kehadiran berubah menjadi Hadir', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 15, 'title' => 'Nomor sertifikat unik', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 16, 'title' => 'Peserta belum hadir tidak dapat mengunduh sertifikat', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 17, 'title' => 'Sertifikat PDF berhasil dibuat', 'status' => 'Belum Diuji', 'note' => ''],
        ['no' => 18, 'title' => 'Nama peserta dan nomor sertifikat benar', 'status' => 'Belum Diuji', 'note' => ''],
    ];
    $defaultManual = [
        'rfid_login' => ['label' => 'Tap kartu RFID fisik pada halaman Login (HID reader)', 'status' => 'Perlu Pengujian Manual', 'note' => 'Belum ada perangkat RFID fisik yang dihubungkan dan diuji.'],
        'rfid_attendance' => ['label' => 'Tap kartu RFID fisik pada Verifikasi Kehadiran Admin', 'status' => 'Perlu Pengujian Manual', 'note' => 'Belum ada perangkat RFID fisik yang dihubungkan dan diuji.'],
        'rfid_unknown' => ['label' => 'Tap kartu RFID fisik yang belum terdaftar (harus ditolak)', 'status' => 'Perlu Pengujian Manual', 'note' => 'Belum ada perangkat RFID fisik yang dihubungkan dan diuji.'],
    ];

    if (!is_file($stateFile)) {
        return [
            'criteria' => $defaultCriteria,
            'security' => [],
            'manual_rfid' => $defaultManual,
            'executed_at' => null,
            'database' => null,
        ];
    }
    $decoded = json_decode((string) file_get_contents($stateFile), true);
    if (!is_array($decoded)) {
        return [
            'criteria' => $defaultCriteria,
            'security' => [],
            'manual_rfid' => $defaultManual,
            'executed_at' => null,
            'database' => null,
        ];
    }
    $decoded['manual_rfid'] = $decoded['manual_rfid'] ?? $defaultManual;
    return $decoded;
}

$state = load_test_suite_state($stateFile);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'run_automated') {
            $run = suite_run_18_criteria();
            $state['criteria'] = $run['criteria'];
            $state['security'] = $run['security'];
            $state['executed_at'] = $run['executed_at'];
            $state['database'] = $run['database'];
            file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $_SESSION['flash_success'] = 'Pengujian otomatis 18 kriteria dan keamanan selesai dijalankan pada database uji terisolasi (' . $run['database'] . ').';
        } elseif ($action === 'save_manual_rfid') {
            $allowedStatuses = ['Belum Diuji', 'Perlu Pengujian Manual', 'Berhasil', 'Gagal'];
            foreach (['rfid_login', 'rfid_attendance', 'rfid_unknown'] as $key) {
                $status = (string) ($_POST['status_' . $key] ?? 'Perlu Pengujian Manual');
                $note = trim((string) ($_POST['note_' . $key] ?? ''));
                if (!in_array($status, $allowedStatuses, true)) {
                    throw new InvalidArgumentException('Status pengujian manual tidak valid.');
                }
                $state['manual_rfid'][$key]['status'] = $status;
                $state['manual_rfid'][$key]['note'] = $note;
            }
            file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $_SESSION['flash_success'] = 'Catatan hasil pengujian manual perangkat RFID fisik diperbarui.';
        } else {
            throw new InvalidArgumentException('Aksi pengujian tidak dikenali.');
        }
    } catch (Throwable $exception) {
        log_exception('Application test suite failed', $exception);
        $_SESSION['flash_error'] = 'Pengujian gagal dijalankan: ' . $exception->getMessage();
    }
    redirect('/admin/pengujian.php');
}

$error = flash('flash_error');
$success = flash('flash_success');

$statusCounts = ['Berhasil' => 0, 'Gagal' => 0, 'Perlu Pengujian Manual' => 0, 'Belum Diuji' => 0];
foreach ($state['criteria'] as $c) {
    $st = $c['status'] ?? 'Belum Diuji';
    if (isset($statusCounts[$st])) {
        $statusCounts[$st]++;
    }
}

$badgeFor = static function (string $status): string {
    return match ($status) {
        'Berhasil' => 'text-bg-success',
        'Gagal' => 'text-bg-danger',
        'Perlu Pengujian Manual' => 'text-bg-warning',
        default => 'text-bg-secondary',
    };
};

ob_start();
?>
<div class="page-heading">
    <div><h1>Pengujian Aplikasi (34 Kriteria)</h1><p>Modul pengujian otomatis terisolasi dan pencatatan pengujian manual perangkat RFID fisik.</p></div>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="run_automated">
        <button class="btn btn-primary" type="submit"><i class="bi bi-play-circle me-1"></i> Jalankan Uji Otomatis</button>
    </form>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<div class="alert alert-info small">
    <i class="bi bi-shield-check me-1"></i> Pengujian otomatis dijalankan pada database uji terisolasi (<code>event_certificate_schedule_smoke</code>) dengan rollback transaksi sehingga tidak mengubah data aplikasi utama. Simulasi database tidak menggantikan pengujian perangkat RFID fisik.
    <?php if (!empty($state['executed_at'])): ?>
        <div class="mt-1">Eksekusi terakhir: <strong><?= e($state['executed_at']) ?></strong></div>
    <?php endif; ?>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-check-circle text-success"></i><div><strong><?= $statusCounts['Berhasil'] ?></strong><span>Berhasil</span></div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-hand-index-thumb text-warning"></i><div><strong><?= $statusCounts['Perlu Pengujian Manual'] ?></strong><span>Perlu Uji Manual</span></div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-x-circle text-danger"></i><div><strong><?= $statusCounts['Gagal'] ?></strong><span>Gagal</span></div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-hourglass"></i><div><strong><?= $statusCounts['Belum Diuji'] ?></strong><span>Belum Diuji</span></div></div></div>
</div>

<div class="table-card mb-4">
    <div class="table-card-header"><strong>34 Kriteria Pengujian Wajib</strong><span class="text-secondary small"><?= count($state['criteria']) ?> item</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>No</th><th>Kriteria Pengujian</th><th>Status</th><th>Catatan / Error</th></tr></thead>
            <tbody>
            <?php foreach ($state['criteria'] as $row): ?>
                <tr>
                    <td><strong><?= (int) $row['no'] ?></strong></td>
                    <td><?= e($row['title']) ?></td>
                    <td><span class="badge <?= e($badgeFor((string) $row['status'])) ?>"><?= e($row['status']) ?></span></td>
                    <td class="small text-secondary"><?= e($row['note'] ?: '-') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="table-card mb-4">
    <div class="table-card-header"><strong>Pengujian Keamanan &amp; RBAC</strong><span class="text-secondary small"><?= count($state['security']) ?> pemeriksaan</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Aspek Keamanan</th><th>Status</th><th>Catatan</th></tr></thead>
            <tbody>
            <?php if (!$state['security']): ?>
                <tr><td colspan="3" class="text-center py-4 text-secondary">Klik "Jalankan Uji Otomatis" untuk menjalankan pemeriksaan keamanan.</td></tr>
            <?php endif; ?>
            <?php foreach ($state['security'] as $sec): ?>
                <tr>
                    <td><strong><?= e($sec['title']) ?></strong></td>
                    <td><span class="badge <?= e($badgeFor((string) $sec['status'])) ?>"><?= e($sec['status']) ?></span></td>
                    <td class="small text-secondary"><?= e($sec['note']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white fw-semibold"><i class="bi bi-credit-card-2-front me-1"></i> Pengujian Manual Perangkat RFID Fisik</div>
    <div class="card-body">
        <p class="small text-secondary">Gunakan bagian ini hanya setelah Anda menghubungkan reader RFID USB keyboard-HID secara fisik dan menempelkan kartu nyata pada halaman <a href="admin/rfid/index.php">Manajemen RFID</a>, <a href="auth/login.php">Login</a>, dan <a href="admin/absensi/index.php">Verifikasi Kehadiran</a>.</p>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_manual_rfid">
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead><tr><th>Skenario Uji Perangkat Fisik</th><th>Status</th><th>Catatan Pengujian</th></tr></thead>
                    <tbody>
                    <?php foreach ($state['manual_rfid'] as $key => $item): ?>
                        <tr>
                            <td><?= e($item['label']) ?></td>
                            <td style="min-width:200px">
                                <select class="form-select form-select-sm" name="status_<?= e($key) ?>">
                                    <?php foreach (['Belum Diuji', 'Perlu Pengujian Manual', 'Berhasil', 'Gagal'] as $opt): ?>
                                        <option value="<?= e($opt) ?>" <?= ($item['status'] ?? '') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td><input class="form-control form-control-sm" name="note_<?= e($key) ?>" value="<?= e($item['note'] ?? '') ?>" maxlength="255"></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <button class="btn btn-outline-primary" type="submit"><i class="bi bi-save me-1"></i> Simpan Catatan Uji Manual</button>
        </form>
    </div>
</div>
<?php
$content = ob_get_clean();
render_admin_shell('Pengujian Aplikasi', $content);
