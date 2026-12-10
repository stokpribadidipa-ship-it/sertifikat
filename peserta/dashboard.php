<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../models/attendance.php';
require_once __DIR__ . '/../models/schedule.php';

require_participant();
$participantId = (int) $_SESSION['auth']['id'];
$stmt = database()->prepare('SELECT COUNT(*) FROM event_registrations WHERE participant_id = :id');
$stmt->execute(['id' => $participantId]);
$registrationCount = (int) $stmt->fetchColumn();
$stmt = database()->prepare('SELECT COUNT(*) FROM team_members WHERE participant_id = :id');
$stmt->execute(['id' => $participantId]);
$teamCount = (int) $stmt->fetchColumn();
$participantStmt = database()->prepare('SELECT * FROM participants WHERE id = :id');
$participantStmt->execute(['id' => $participantId]);
$participant = $participantStmt->fetch();
$progress = attendance_all_progress($participantId, 1);
$percent = min(100, $progress['count'] * 20);
$stmt = database()->prepare(
    'SELECT COUNT(*) FROM certificates c
     JOIN event_registrations er ON er.id = c.registration_id
     WHERE er.participant_id = :id'
);
$stmt->execute(['id' => $participantId]);
$certificateCount = (int) $stmt->fetchColumn();
$eventStmt = database()->prepare(
    'SELECT DISTINCT e.nama_event
     FROM event_registrations er
     JOIN events e ON e.id=er.event_id
     WHERE er.participant_id=:id
     ORDER BY e.nama_event'
);
$eventStmt->execute(['id' => $participantId]);
$events = $eventStmt->fetchAll();
$teamStmt = database()->prepare(
    'SELECT DISTINCT t.nama_tim
     FROM team_members tm
     JOIN teams t ON t.id=tm.team_id
     WHERE tm.participant_id=:id
     ORDER BY t.nama_tim'
);
$teamStmt->execute(['id' => $participantId]);
$teams = $teamStmt->fetchAll();
$scheduleSettings = schedule_settings();
$participantSessions = schedule_participant_sessions(database(), $participantId, 5);
$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading"><div><h1>Beranda Peserta</h1><p>Kelola pendaftaran lomba, jadwal, kehadiran minimal 1/1, dan sertifikat Anda.</p></div><a class="btn btn-outline-primary" href="peserta/kartu.php"><i class="bi bi-person-vcard me-1"></i> Kartu Peserta</a></div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="row g-3 mb-4">
    <div class="col-md-4"><div class="stat-card"><i class="bi bi-card-checklist"></i><div><strong><?= $registrationCount ?></strong><span>Pendaftaran</span></div></div></div>
    <div class="col-md-4"><div class="stat-card"><i class="bi bi-people"></i><div><strong><?= $teamCount ?></strong><span>Keanggotaan Tim</span></div></div></div>
    <div class="col-md-4"><div class="stat-card"><i class="bi bi-file-earmark-pdf"></i><div><strong><?= $certificateCount ?></strong><span>Sertifikat Diterbitkan</span></div></div></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body p-4">
                <h2 class="h5"><?= e($participant['nama']) ?></h2>
                <p class="text-secondary mb-2"><?= e($participant['kode_peserta']) ?> | Kelas <?= e($participant['kelas']) ?></p>
                <p class="small mb-3">Status RFID:
                    <span class="badge <?= $participant['rfid_uid'] && $participant['rfid_status'] === 'active' ? 'text-bg-success' : 'text-bg-secondary' ?>">
                        <?= $participant['rfid_uid'] && $participant['rfid_status'] === 'active' ? 'Aktif' : 'Belum aktif' ?>
                    </span>
                </p>
                <div class="d-flex justify-content-between mb-2"><strong>Progres Kehadiran ALL</strong><strong><?= e($progress['progress']) ?></strong></div>
                <div class="progress mb-3" style="height:14px"><div class="progress-bar <?= $progress['eligible'] ? 'bg-success' : 'bg-warning' ?>" style="width:<?= $percent ?>%"></div></div>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span class="badge <?= $progress['eligible'] ? 'text-bg-success' : 'text-bg-warning' ?>"><?= e($progress['status']) ?></span>
                    <a class="btn btn-sm btn-outline-primary" href="peserta/sertifikat/index.php"><i class="bi bi-file-earmark-pdf me-1"></i> Status Sertifikat (<?= $certificateCount ?> terbit)</a>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body p-4">
                <h2 class="h6">Lomba Diikuti</h2>
                <?php if (!$events): ?><p class="text-secondary small mb-0">Belum ada lomba.</p><?php endif; ?>
                <?php foreach ($events as $event): ?><span class="badge text-bg-light border mb-1 me-1"><?= e($event['nama_event']) ?></span><?php endforeach; ?>
                <h2 class="h6 mt-3">Informasi Tim</h2>
                <?php if (!$teams): ?><p class="text-secondary small mb-0">Belum ada tim.</p><?php endif; ?>
                <?php foreach ($teams as $team): ?><span class="badge text-bg-light border mb-1 me-1"><?= e($team['nama_tim']) ?></span><?php endforeach; ?>
            </div>
        </div>
    </div>
</div>
<div class="row g-3">
    <div class="col-md-4"><a class="management-card" href="peserta/pendaftaran/index.php"><i class="bi bi-award"></i><strong>Lomba Saya</strong><span>Lihat pendaftaran dan status lomba Anda</span></a></div>
    <div class="col-md-4"><a class="management-card" href="peserta/jadwal.php"><i class="bi bi-calendar-week"></i><strong>Jadwal Saya</strong><span>Lihat sesi terbit yang terkait dengan Anda</span></a></div>
    <div class="col-md-4"><a class="management-card" href="peserta/tim/index.php"><i class="bi bi-people"></i><strong>Informasi Tim</strong><span>Lihat tim dan anggota yang berhak diakses</span></a></div>
</div>
<section class="card border-0 shadow-sm mt-4">
    <div class="card-header bg-white d-flex justify-content-between align-items-center gap-2">
        <strong><i class="bi bi-calendar-event me-1"></i> Jadwal Terdekat Saya</strong>
        <a class="btn btn-sm btn-outline-primary" href="peserta/jadwal.php">Semua jadwal</a>
    </div>
    <div class="card-body">
        <?php if (!$participantSessions): ?><p class="text-secondary mb-0">Belum ada sesi yang dipublikasikan untuk akun Anda atau tim yang Anda ikuti.</p><?php endif; ?>
        <?php foreach ($participantSessions as $session): ?>
            <div class="schedule-upcoming-row">
                <div><strong><?= e($session['nama_event']) ?> — <?= e($session['nama_sesi']) ?></strong><div class="small text-secondary"><?= e(schedule_format_date((string) $session['tanggal'], (string) $scheduleSettings['timezone'])) ?> · <?= e(schedule_format_time((string) $session['waktu_mulai'])) ?>–<?= e(schedule_format_time((string) $session['waktu_selesai'])) ?> WIB · <?= e($session['location_name'] ?: 'Lokasi belum ditentukan') ?></div></div>
                <span class="badge text-bg-primary"><?= e(ucfirst($session['status'])) ?></span>
            </div>
        <?php endforeach; ?>
    </div>
</section>
<?php
$content = ob_get_clean();
render_participant_shell('Dashboard Peserta', $content);
