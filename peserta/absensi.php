<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';

require_participant();
$participantId = (int) $_SESSION['auth']['id'];

$stmt = database()->prepare(
    'SELECT al.*, es.nama_sesi, es.tanggal, es.waktu_mulai, e.nama_event
     FROM attendance_logs al
     JOIN event_sessions es ON es.id = al.event_session_id
     JOIN events e ON e.id = es.event_id
     WHERE al.participant_id = :participant_id
     ORDER BY al.attended_at DESC'
);
$stmt->execute(['participant_id' => $participantId]);
$logs = $stmt->fetchAll();

ob_start();
?>
<div class="page-heading"><div><h1>Riwayat Kehadiran</h1><p>Kehadiran valid hanya dapat dikonfirmasi oleh Admin.</p></div></div>
<div class="table-card">
    <div class="table-card-header"><strong>Absensi Saya</strong><span class="text-secondary small"><?= count($logs) ?> data</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Lomba</th><th>Sesi</th><th>Tanggal</th><th>Metode</th><th>Status</th></tr></thead>
            <tbody>
            <?php if (!$logs): ?><tr><td colspan="5" class="text-center py-4 text-secondary">Belum ada riwayat kehadiran.</td></tr><?php endif; ?>
            <?php foreach ($logs as $log): ?>
                <tr>
                    <td><strong><?= e($log['nama_event']) ?></strong></td>
                    <td><?= e($log['nama_sesi']) ?></td>
                    <td><?= e($log['tanggal']) ?> <?= e(substr($log['waktu_mulai'],0,5)) ?></td>
                    <td><span class="badge text-bg-light border"><?= e($log['metode']) ?></span></td>
                    <td><span class="badge <?= $log['status'] === 'valid' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= $log['status'] === 'valid' ? 'Hadir (Valid)' : 'Tidak Valid' ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php
$content = ob_get_clean();
render_participant_shell('Riwayat Kehadiran', $content);
