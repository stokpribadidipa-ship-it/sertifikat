<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../models/certificate.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? 'issue');

    if ($action === 'issue') {
        $registrationId = filter_input(INPUT_POST, 'registration_id', FILTER_VALIDATE_INT);
        $awardNote = trim((string) ($_POST['keterangan_penghargaan'] ?? ''));
        if (!$registrationId) {
            $_SESSION['flash_error'] = 'Pendaftaran tidak valid.';
            redirect('/admin/sertifikat/index.php');
        }
        try {
            $result = certificate_issue($registrationId, $awardNote !== '' ? $awardNote : null);
            $_SESSION['flash_success'] = $result['already_exists']
                ? 'Sertifikat untuk pendaftaran ini sudah tersedia.'
                : 'Sertifikat PDF berhasil diterbitkan (' . $result['certificate']['nomor_sertifikat'] . ').';
        } catch (Throwable $exception) {
            log_exception('Certificate issue failed', $exception);
            $_SESSION['flash_error'] = $exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : 'Sertifikat tidak dapat diterbitkan.';
        }
    } elseif ($action === 'update_certificate') {
        $certId = filter_input(INPUT_POST, 'certificate_id', FILTER_VALIDATE_INT);
        $awardNote = trim((string) ($_POST['keterangan_penghargaan'] ?? ''));
        $tanggalTerbit = trim((string) ($_POST['tanggal_terbit'] ?? ''));
        if (!$certId || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggalTerbit)) {
            $_SESSION['flash_error'] = 'Data pembaruan sertifikat tidak valid.';
        } else {
            database()->prepare(
                'UPDATE certificates SET keterangan_penghargaan = :award, tanggal_terbit = :tgl WHERE id = :id'
            )->execute([
                'award' => $awardNote !== '' ? $awardNote : null,
                'tgl' => $tanggalTerbit,
                'id' => $certId,
            ]);
            $_SESSION['flash_success'] = 'Data sertifikat berhasil diperbarui.';
        }
    } elseif ($action === 'delete_certificate') {
        $certId = filter_input(INPUT_POST, 'certificate_id', FILTER_VALIDATE_INT);
        if (!$certId) {
            $_SESSION['flash_error'] = 'ID sertifikat tidak valid.';
        } else {
            $cStmt = database()->prepare('SELECT file_pdf FROM certificates WHERE id = :id LIMIT 1');
            $cStmt->execute(['id' => $certId]);
            $filePdf = (string) ($cStmt->fetchColumn() ?: '');
            database()->prepare('DELETE FROM certificates WHERE id = :id')->execute(['id' => $certId]);
            if ($filePdf !== '') {
                $fullPath = dirname(__DIR__, 2) . '/' . ltrim($filePdf, '/');
                if (is_file($fullPath)) {
                    @unlink($fullPath);
                }
            }
            $_SESSION['flash_success'] = 'Sertifikat berhasil dibatalkan dan dihapus.';
        }
    }
    redirect('/admin/sertifikat/index.php');
}

$verifyNumber = trim((string) ($_GET['verify_number'] ?? ''));
$verifyResult = null;
if ($verifyNumber !== '') {
    $vStmt = database()->prepare(
        'SELECT c.*, er.status AS registration_status,
                p.id AS participant_id, p.nama, p.nis, p.kelas, p.kode_peserta,
                e.nama_event
         FROM certificates c
         JOIN event_registrations er ON er.id = c.registration_id
         JOIN participants p ON p.id = er.participant_id
         JOIN events e ON e.id = er.event_id
         WHERE c.nomor_sertifikat = :nomor
         LIMIT 1'
    );
    $vStmt->execute(['nomor' => $verifyNumber]);
    $foundCert = $vStmt->fetch();
    if (!$foundCert) {
        $verifyResult = [
            'valid' => false,
            'message' => 'TIDAK VALID: Nomor sertifikat "' . $verifyNumber . '" tidak ditemukan dalam sistem.',
            'data' => null,
        ];
    } else {
        $vProgress = attendance_all_progress((int) $foundCert['participant_id'], 1);
        $pdfPath = dirname(__DIR__, 2) . '/' . ltrim((string) $foundCert['file_pdf'], '/');
        $pdfExists = is_file($pdfPath);
        $isValid = $vProgress['eligible'] && $foundCert['registration_status'] === 'approved' && $pdfExists;
        $verifyResult = [
            'valid' => $isValid,
            'message' => $isValid
                ? 'TERVERIFIKASI: Sertifikat asli dan memenuhi syarat kehadiran ' . $vProgress['progress'] . '.'
                : 'PERHATIAN: Sertifikat ditemukan, namun status pendaftaran/kehadiran/file PDF belum lengkap.',
            'data' => $foundCert,
            'progress' => $vProgress['progress'],
            'pdf_exists' => $pdfExists,
        ];
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$eventFilter = filter_input(INPUT_GET, 'event_id', FILTER_VALIDATE_INT) ?: null;
$eventsList = database()->query('SELECT id, nama_event FROM events ORDER BY nama_event')->fetchAll();
$stmt = database()->query(
    'SELECT er.id AS registration_id, er.status AS registration_status,
            p.id AS participant_id, p.nama, p.nis, p.kelas, p.kode_peserta,
            e.id AS event_id, e.nama_event, c.id AS certificate_id, c.nomor_sertifikat,
            c.keterangan_penghargaan, c.file_pdf, c.tanggal_terbit
     FROM event_registrations er
     JOIN participants p ON p.id = er.participant_id
     JOIN events e ON e.id = er.event_id
     LEFT JOIN certificates c ON c.registration_id = er.id
     ORDER BY p.nama, e.nama_event'
);
$registrations = $stmt->fetchAll();

$eligibleCount = 0;
$lockedCount = 0;
$issuedCount = 0;
$filteredRegistrations = [];
foreach ($registrations as $registration) {
    $progress = attendance_all_progress((int) $registration['participant_id'], 1, (int) $registration['event_id']);
    $registration['progress'] = $progress['progress'];
    $registration['eligible'] = $progress['eligible'] && $registration['registration_status'] === 'approved';
    if (!empty($registration['certificate_id'])) {
        $issuedCount++;
    }
    if ($registration['eligible']) {
        $eligibleCount++;
    } else {
        $lockedCount++;
    }
    if ($eventFilter && (int) $registration['event_id'] !== $eventFilter) {
        continue;
    }
    if ($search !== '') {
        $matches = stripos((string) $registration['nama'], $search) !== false
            || stripos((string) $registration['kode_peserta'], $search) !== false
            || stripos((string) $registration['nama_event'], $search) !== false
            || stripos((string) ($registration['nomor_sertifikat'] ?? ''), $search) !== false;
        if (!$matches) {
            continue;
        }
    }
    $filteredRegistrations[] = $registration;
}

$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading">
    <div><h1>Sertifikat Digital</h1><p>Penerbitan PDF A4 landscape, verifikasi nomor sertifikat, dan kontrol syarat minimal 1/1 pertemuan.</p></div>
    <a class="btn btn-outline-primary" href="admin/sertifikat/pengaturan.php"><i class="bi bi-gear me-1"></i> Pengaturan Sertifikat</a>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-md-4"><div class="stat-card"><i class="bi bi-file-earmark-check"></i><div><strong><?= $issuedCount ?></strong><span>Sertifikat Terbit</span></div></div></div>
    <div class="col-md-4"><div class="stat-card"><i class="bi bi-award"></i><div><strong><?= $eligibleCount ?></strong><span>Pendaftaran Memenuhi Syarat</span></div></div></div>
    <div class="col-md-4"><div class="stat-card"><i class="bi bi-lock"></i><div><strong><?= $lockedCount ?></strong><span>Pendaftaran Terkunci</span></div></div></div>
</div>

<div class="card border-0 shadow-sm mb-3">
    <div class="card-header bg-white fw-semibold"><i class="bi bi-patch-check me-1"></i> Verifikasi Nomor Sertifikat</div>
    <div class="card-body">
        <form method="get" class="row g-2 align-items-end">
            <div class="col-md-9">
                <label class="form-label" for="verify_number">Nomor sertifikat</label>
                <input class="form-control" id="verify_number" name="verify_number" value="<?= e($verifyNumber) ?>" placeholder="Contoh: CLASSMEET/2026/00001">
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-primary flex-fill" type="submit"><i class="bi bi-search me-1"></i> Verifikasi</button>
                <?php if ($verifyNumber !== ''): ?><a class="btn btn-outline-secondary" href="admin/sertifikat/index.php">Reset</a><?php endif; ?>
            </div>
        </form>
        <?php if ($verifyResult): ?>
            <div class="alert <?= $verifyResult['valid'] ? 'alert-success' : 'alert-danger' ?> mt-3 mb-0">
                <strong><?= e($verifyResult['message']) ?></strong>
                <?php if ($verifyResult['data']): ?>
                    <div class="small mt-2">
                        Peserta: <strong><?= e($verifyResult['data']['nama']) ?></strong> (<?= e($verifyResult['data']['kelas']) ?> · <?= e($verifyResult['data']['kode_peserta']) ?>) ·
                        Lomba: <strong><?= e($verifyResult['data']['nama_event']) ?></strong> ·
                        Terbit: <?= e($verifyResult['data']['tanggal_terbit']) ?> ·
                        Kehadiran ALL: <strong><?= e($verifyResult['progress']) ?></strong>
                        <?php if (!empty($verifyResult['data']['keterangan_penghargaan'])): ?>
                            · Penghargaan: <strong><?= e($verifyResult['data']['keterangan_penghargaan']) ?></strong>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<form class="card border-0 shadow-sm p-3 mb-3" method="get">
    <div class="row g-2">
        <div class="col-md-6"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Cari nama peserta, kode peserta, atau nomor sertifikat"></div>
        <div class="col-md-4">
            <select class="form-select" name="event_id">
                <option value="">Semua lomba</option>
                <?php foreach ($eventsList as $ev): ?>
                    <option value="<?= (int) $ev['id'] ?>" <?= $eventFilter === (int) $ev['id'] ? 'selected' : '' ?>><?= e($ev['nama_event']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2"><button class="btn btn-outline-primary w-100" type="submit"><i class="bi bi-search"></i> Filter</button></div>
    </div>
</form>

<div class="table-card">
    <div class="table-card-header"><strong>Pendaftaran &amp; Sertifikat</strong><span class="text-secondary small"><?= count($filteredRegistrations) ?> pendaftaran</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Peserta</th><th>Lomba &amp; Status</th><th>Progres ALL</th><th>Nomor Sertifikat &amp; Penghargaan</th><th class="text-end">Aksi</th></tr></thead>
            <tbody>
            <?php if (!$filteredRegistrations): ?><tr><td colspan="5" class="text-center py-4 text-secondary">Belum ada pendaftaran.</td></tr><?php endif; ?>
            <?php foreach ($filteredRegistrations as $registration): ?>
                <tr>
                    <td><strong><?= e($registration['nama']) ?></strong><div class="small text-secondary"><?= e($registration['kelas']) ?> | <?= e($registration['kode_peserta']) ?></div></td>
                    <td><?= e($registration['nama_event']) ?><div class="small text-secondary">Daftar: <?= e(ucfirst($registration['registration_status'])) ?></div></td>
                    <td><span class="badge <?= $registration['eligible'] ? 'text-bg-success' : 'text-bg-warning' ?>"><?= e($registration['progress']) ?></span></td>
                    <td>
                        <div><code><?= e($registration['nomor_sertifikat'] ?: '-') ?></code></div>
                        <?php if (!empty($registration['keterangan_penghargaan'])): ?>
                            <div class="small text-success"><?= e($registration['keterangan_penghargaan']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="text-end text-nowrap">
                        <?php if (!empty($registration['certificate_id'])): ?>
                            <a class="btn btn-sm btn-outline-secondary" target="_blank" href="admin/sertifikat/preview.php?id=<?= (int) $registration['certificate_id'] ?>"><i class="bi bi-printer"></i> Preview &amp; Cetak</a>
                            <a class="btn btn-sm btn-outline-primary" href="admin/sertifikat/download.php?id=<?= (int) $registration['certificate_id'] ?>"><i class="bi bi-download"></i> Unduh PDF</a>
                            <form method="post" class="d-inline ms-1" onsubmit="return confirm('Batalkan dan hapus sertifikat ini?')">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete_certificate"><input type="hidden" name="certificate_id" value="<?= (int) $registration['certificate_id'] ?>">
                                <button class="btn btn-sm btn-outline-danger" type="submit" title="Hapus Sertifikat"><i class="bi bi-trash"></i></button>
                            </form>
                        <?php elseif ($registration['eligible']): ?>
                            <form method="post" class="d-inline-flex gap-1 align-items-center">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="issue">
                                <input type="hidden" name="registration_id" value="<?= (int) $registration['registration_id'] ?>">
                                <input class="form-control form-control-sm" name="keterangan_penghargaan" placeholder="Penghargaan (opsional)" maxlength="100" style="width:155px">
                                <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-file-earmark-pdf"></i> Terbitkan</button>
                            </form>
                        <?php else: ?>
                            <button class="btn btn-sm btn-secondary" type="button" disabled><i class="bi bi-lock"></i> Terkunci</button>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php
$content = ob_get_clean();
render_admin_shell('Sertifikat Digital', $content);
