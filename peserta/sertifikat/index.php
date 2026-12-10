<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../models/certificate.php';

require_participant();
$participantId = (int) $_SESSION['auth']['id'];
$progress = attendance_all_progress($participantId, 1);

$pStmt = database()->prepare('SELECT nama, kode_peserta, kelas FROM participants WHERE id = :id LIMIT 1');
$pStmt->execute(['id' => $participantId]);
$participant = $pStmt->fetch() ?: ['nama' => '', 'kode_peserta' => '', 'kelas' => ''];

$stmt = database()->prepare(
    'SELECT er.id AS registration_id, er.status AS registration_status, e.nama_event, e.tanggal_mulai,
            c.id AS certificate_id, c.nomor_sertifikat, c.keterangan_penghargaan, c.tanggal_terbit
     FROM event_registrations er
     JOIN events e ON e.id = er.event_id
     LEFT JOIN certificates c ON c.registration_id = er.id
     WHERE er.participant_id = :participant_id
     ORDER BY er.registered_at DESC'
);
$stmt->execute(['participant_id' => $participantId]);
$registrations = $stmt->fetchAll();

ob_start();
?>
<div class="page-heading"><div><h1>Sertifikat Saya</h1><p>Sertifikat dapat dilihat, diunduh (PDF), dan dicetak setelah total kehadiran ALL mencapai minimal 1/1.</p></div></div>

<div class="card border-0 shadow-sm mb-3">
    <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <strong class="fs-5"><?= e($participant['nama']) ?></strong>
            <div class="small text-secondary">Kode Peserta: <code><?= e($participant['kode_peserta']) ?></code> · Kelas: <?= e($participant['kelas']) ?></div>
        </div>
        <div class="text-end">
            <span class="badge <?= $progress['eligible'] ? 'text-bg-success' : 'text-bg-warning' ?> fs-6"><?= e($progress['status']) ?></span>
            <div class="small text-secondary mt-1">Progres Kehadiran ALL: <strong><?= e($progress['progress']) ?></strong></div>
        </div>
    </div>
</div>

<?php if (!$progress['eligible']): ?>
    <div class="alert alert-warning small">
        <i class="bi bi-lock me-1"></i> Tombol <strong>Lihat Sertifikat</strong>, <strong>Unduh PDF</strong>, dan <strong>Cetak Sertifikat</strong> dinonaktifkan karena kehadiran ALL Anda baru <strong><?= e($progress['progress']) ?></strong> (minimal 1/1).
    </div>
<?php endif; ?>

<div class="table-card">
    <div class="table-card-header"><strong>Sertifikat per Pendaftaran</strong><span class="text-secondary small"><?= count($registrations) ?> lomba</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Lomba</th><th>Nomor Sertifikat</th><th>Tanggal Terbit</th><th>Status Kelayakan</th><th class="text-end">Aksi</th></tr></thead>
            <tbody>
            <?php if (!$registrations): ?><tr><td colspan="5" class="text-center py-4 text-secondary">Belum ada pendaftaran lomba.</td></tr><?php endif; ?>
            <?php foreach ($registrations as $registration): ?>
                <tr>
                    <td>
                        <strong><?= e($registration['nama_event']) ?></strong>
                        <?php if (!empty($registration['keterangan_penghargaan'])): ?>
                            <div class="small text-success"><?= e($registration['keterangan_penghargaan']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><code><?= e($registration['nomor_sertifikat'] ?: '-') ?></code></td>
                    <td><?= e($registration['tanggal_terbit'] ?: '-') ?></td>
                    <td>
                        <?php if (!$progress['eligible']): ?>
                            <span class="badge text-bg-warning">Belum 1/1</span>
                        <?php elseif ($registration['certificate_id']): ?>
                            <span class="badge text-bg-success">Siap Diunduh</span>
                        <?php else: ?>
                            <span class="badge text-bg-secondary">Menunggu Terbit Admin</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end text-nowrap">
                        <?php if ($progress['eligible'] && $registration['certificate_id']): ?>
                            <a class="btn btn-sm btn-outline-secondary" target="_blank" href="peserta/sertifikat/preview.php?id=<?= (int) $registration['certificate_id'] ?>"><i class="bi bi-eye"></i> Lihat Sertifikat</a>
                            <a class="btn btn-sm btn-primary" href="peserta/sertifikat/download.php?id=<?= (int) $registration['certificate_id'] ?>"><i class="bi bi-download"></i> Unduh PDF</a>
                            <a class="btn btn-sm btn-outline-primary" target="_blank" href="peserta/sertifikat/preview.php?id=<?= (int) $registration['certificate_id'] ?>&print=1"><i class="bi bi-printer"></i> Cetak Sertifikat</a>
                        <?php else: ?>
                            <button class="btn btn-sm btn-outline-secondary" type="button" disabled><i class="bi bi-eye"></i> Lihat Sertifikat</button>
                            <button class="btn btn-sm btn-secondary" type="button" disabled><i class="bi bi-download"></i> Unduh PDF</button>
                            <button class="btn btn-sm btn-outline-secondary" type="button" disabled><i class="bi bi-printer"></i> Cetak Sertifikat</button>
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
render_participant_shell('Sertifikat Saya', $content);
