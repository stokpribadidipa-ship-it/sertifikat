<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../models/attendance.php';

require_participant();
$participantId = (int) $_SESSION['auth']['id'];
$progress = attendance_all_progress($participantId, 1);
$percent = min(100, $progress['count'] * 20);

$stmt = database()->prepare(
    'SELECT DISTINCT es.id, es.nama_sesi, es.tanggal, es.waktu_mulai,
            e.nama_event
     FROM attendance_logs al
     JOIN event_sessions es ON es.id = al.event_session_id
     JOIN events e ON e.id = es.event_id
     WHERE al.participant_id = :participant_id
       AND al.status = \'valid\'
     ORDER BY es.tanggal DESC, es.waktu_mulai DESC'
);
$stmt->execute(['participant_id' => $participantId]);
$attendance = $stmt->fetchAll();

ob_start();
?>
<div class="page-heading"><div><h1>Progres Sertifikat</h1><p>Kehadiran dihitung lintas seluruh kategori lomba menggunakan identitas utama Anda.</p></div></div>
<div class="row g-3 mb-3">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body p-4">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h2 class="h5 mb-0">Progres Kehadiran ALL</h2>
                    <strong><?= e($progress['progress']) ?></strong>
                </div>
                <div class="progress mb-3" style="height:16px" role="progressbar">
                    <div class="progress-bar <?= $progress['eligible'] ? 'bg-success' : 'bg-warning' ?>" style="width:<?= $percent ?>%"></div>
                </div>
                <div class="alert <?= $progress['eligible'] ? 'alert-success' : 'alert-warning' ?> mb-0">
                    <strong><?= e($progress['status']) ?></strong>
                    <?php if (!$progress['eligible']): ?>
                        <div class="small mt-1">Tambahkan <?= 5 - $progress['count'] ?> kehadiran valid lagi untuk memenuhi syarat sertifikat.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="stat-card h-100"><i class="bi <?= $progress['eligible'] ? 'bi-award' : 'bi-hourglass-split' ?>"></i><div><strong><?= $progress['count'] ?></strong><span>Kehadiran Valid</span></div></div>
    </div>
</div>
<div class="table-card">
    <div class="table-card-header"><strong>Sesi Kehadiran Valid</strong><span class="text-secondary small"><?= count($attendance) ?> sesi</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Lomba</th><th>Sesi</th><th>Tanggal</th><th>Waktu</th></tr></thead>
            <tbody>
            <?php if (!$attendance): ?><tr><td colspan="4" class="text-center py-4 text-secondary">Belum ada kehadiran valid.</td></tr><?php endif; ?>
            <?php foreach ($attendance as $item): ?>
                <tr><td><strong><?= e($item['nama_event']) ?></strong></td><td><?= e($item['nama_sesi']) ?></td><td><?= e($item['tanggal']) ?></td><td><?= e(substr($item['waktu_mulai'],0,5)) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php
$content = ob_get_clean();
render_participant_shell('Progres Sertifikat', $content);
