<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../models/schedule.php';

require_admin();
$scheduleSettings = schedule_settings();
$scheduleTimezone = new DateTimeZone((string) $scheduleSettings['timezone']);
$today = new DateTimeImmutable('today', $scheduleTimezone);
$progressRows = database()->query(
    'SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN total_kehadiran >= 5 THEN 1 ELSE 0 END) AS eligible,
        SUM(CASE WHEN total_kehadiran < 5 THEN 1 ELSE 0 END) AS ineligible
     FROM v_attendance_progress'
)->fetch();
$stats = [
    'lomba' => (int) database()->query('SELECT COUNT(*) FROM events')->fetchColumn(),
    'peserta' => (int) database()->query('SELECT COUNT(*) FROM participants')->fetchColumn(),
    'pendaftaran' => (int) database()->query('SELECT COUNT(*) FROM event_registrations')->fetchColumn(),
    'tim' => (int) database()->query('SELECT COUNT(*) FROM teams')->fetchColumn(),
    'sesi' => (int) database()->query('SELECT COUNT(*) FROM event_sessions')->fetchColumn(),
    'peserta_hadir' => (int) database()->query("SELECT COUNT(DISTINCT participant_id) FROM attendance_logs WHERE status='valid'")->fetchColumn(),
    'kehadiran' => (int) database()->query("SELECT COUNT(*) FROM attendance_logs WHERE status='valid'")->fetchColumn(),
    'eligible' => (int) ($progressRows['eligible'] ?? 0),
    'ineligible' => (int) ($progressRows['ineligible'] ?? 0),
    'sertifikat' => (int) database()->query('SELECT COUNT(*) FROM certificates')->fetchColumn(),
];
$scheduleStatsStmt = database()->prepare(
    'SELECT
        (SELECT COUNT(*) FROM event_schedules) AS total_schedules,
        (SELECT COUNT(*) FROM event_sessions) AS total_sessions,
        (SELECT COUNT(*) FROM event_schedules WHERE schedule_date = :today_schedule) AS schedules_today,
        (SELECT COUNT(*) FROM event_sessions WHERE tanggal = :today_session) AS sessions_today,
        (SELECT COUNT(*) FROM event_schedules WHERE schedule_date >= :upcoming_from AND status IN (\'published\',\'ongoing\')) AS upcoming_schedules,
        (SELECT COUNT(*) FROM event_sessions WHERE status = \'completed\') AS completed_sessions,
        (SELECT COUNT(*) FROM event_schedules WHERE status = \'draft\') AS draft_schedules'
);
$scheduleStatsStmt->execute([
    'today_schedule' => $today->format('Y-m-d'),
    'today_session' => $today->format('Y-m-d'),
    'upcoming_from' => $today->format('Y-m-d'),
]);
$scheduleStats = $scheduleStatsStmt->fetch();
$scheduleConflicts = schedule_collect_conflicts(
    database(),
    (string) $scheduleSettings['period_start_date'],
    (string) $scheduleSettings['period_end_date']
);
$upcomingStmt = database()->prepare(
    'SELECT sc.id, sc.title, sc.schedule_date, sc.start_time, sc.end_time, sc.status,
            e.nama_event,
            (SELECT COUNT(*) FROM event_sessions es WHERE es.event_schedule_id = sc.id) AS session_count
     FROM event_schedules sc
     LEFT JOIN events e ON e.id = sc.event_id
     WHERE sc.schedule_date >= :today
       AND sc.status IN (\'published\',\'ongoing\')
     ORDER BY sc.schedule_date, sc.start_time
     LIMIT 5'
);
$upcomingStmt->execute(['today' => $today->format('Y-m-d')]);
$upcomingSchedules = $upcomingStmt->fetchAll();
$activityRows = database()->query(
    'SELECT scl.summary, scl.created_at, a.nama AS admin_name,
            COALESCE(sc.title, es.nama_sesi, \'Jadwal dihapus\') AS item_name
     FROM schedule_change_logs scl
     LEFT JOIN admins a ON a.id = scl.admin_id
     LEFT JOIN event_schedules sc ON sc.id = scl.event_schedule_id
     LEFT JOIN event_sessions es ON es.id = scl.event_session_id
     ORDER BY scl.created_at DESC, scl.id DESC
     LIMIT 5'
)->fetchAll();
ob_start();
?>
<div class="page-heading">
    <div>
        <h1>Dashboard Admin</h1>
        <p>Kelola lomba, peserta, dan jadwal Classmeet.</p>
    </div>
</div>
<div class="row g-3 mb-4">
    <div class="col-md-3 col-sm-6">
        <div class="stat-card"><i class="bi bi-award"></i><div><strong><?= $stats['lomba'] ?></strong><span>Total Lomba</span></div></div>
    </div>
    <div class="col-md-3 col-sm-6">
        <div class="stat-card"><i class="bi bi-person-badge"></i><div><strong><?= $stats['peserta'] ?></strong><span>Total Peserta</span></div></div>
    </div>
    <div class="col-md-3 col-sm-6">
        <div class="stat-card"><i class="bi bi-card-checklist"></i><div><strong><?= $stats['pendaftaran'] ?></strong><span>Total Pendaftaran</span></div></div>
    </div>
    <div class="col-md-3 col-sm-6">
        <div class="stat-card"><i class="bi bi-people"></i><div><strong><?= $stats['tim'] ?></strong><span>Total Tim</span></div></div>
    </div>
    <div class="col-md-3 col-sm-6">
        <div class="stat-card"><i class="bi bi-person-check"></i><div><strong><?= $stats['peserta_hadir'] ?></strong><span>Peserta Hadir (<?= $stats['kehadiran'] ?> log)</span></div></div>
    </div>
    <div class="col-md-3 col-sm-6">
        <div class="stat-card"><i class="bi bi-check-circle"></i><div><strong><?= $stats['eligible'] ?></strong><span>Memenuhi 1/1</span></div></div>
    </div>
    <div class="col-md-3 col-sm-6">
        <div class="stat-card"><i class="bi bi-file-earmark-pdf"></i><div><strong><?= $stats['sertifikat'] ?></strong><span>Total Sertifikat</span></div></div>
    </div>
    <div class="col-md-3 col-sm-6">
        <div class="stat-card"><i class="bi bi-calendar-week"></i><div><strong><?= $stats['sesi'] ?></strong><span>Total Sesi</span></div></div>
    </div>
</div>
<section class="mt-4">
    <div class="page-heading"><div><h2 class="h4">Ringkasan Jadwal</h2><p>Angka diambil langsung dari jadwal dan sesi tersimpan.</p></div><a class="btn btn-outline-primary" href="admin/jadwal/index.php"><i class="bi bi-calendar-week me-1"></i> Buka Kalender</a></div>
    <div class="row g-3 mb-4">
        <div class="col-6 col-xl-3"><div class="schedule-stat"><span>Total jadwal</span><strong><?= (int) $scheduleStats['total_schedules'] ?></strong></div></div>
        <div class="col-6 col-xl-3"><div class="schedule-stat"><span>Total sesi</span><strong><?= (int) $scheduleStats['total_sessions'] ?></strong></div></div>
        <div class="col-6 col-xl-3"><div class="schedule-stat"><span>Jadwal hari ini</span><strong><?= (int) $scheduleStats['schedules_today'] ?></strong></div></div>
        <div class="col-6 col-xl-3"><div class="schedule-stat"><span>Sesi hari ini</span><strong><?= (int) $scheduleStats['sessions_today'] ?></strong></div></div>
        <div class="col-6 col-xl-3"><div class="schedule-stat"><span>Jadwal mendatang</span><strong><?= (int) $scheduleStats['upcoming_schedules'] ?></strong></div></div>
        <div class="col-6 col-xl-3"><div class="schedule-stat"><span>Sesi selesai</span><strong><?= (int) $scheduleStats['completed_sessions'] ?></strong></div></div>
        <div class="col-6 col-xl-3"><div class="schedule-stat"><span>Jadwal draft</span><strong><?= (int) $scheduleStats['draft_schedules'] ?></strong></div></div>
        <div class="col-6 col-xl-3"><div class="schedule-stat <?= $scheduleConflicts ? 'schedule-stat-warning' : '' ?>"><span>Pasangan sesi bentrok</span><strong><?= count($scheduleConflicts) ?></strong></div></div>
    </div>
    <?php if ($scheduleConflicts): ?>
        <div class="alert alert-danger">
            <strong><i class="bi bi-exclamation-triangle me-1"></i> Peringatan bentrok jadwal</strong>
            <ul class="mb-0 mt-2"><?php foreach (array_slice($scheduleConflicts, 0, 5) as $pair): ?><li><?= e($pair['first']['nama_sesi']) ?> ↔ <?= e($pair['second']['nama_sesi']) ?> — <?= e(schedule_format_date((string) $pair['first']['tanggal'], (string) $scheduleSettings['timezone'])) ?>, <?= e(implode(', ', $pair['reasons'])) ?>.</li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>
    <div class="row g-3">
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white fw-semibold"><i class="bi bi-calendar-event me-1"></i> Jadwal Terdekat</div>
                <div class="card-body">
                    <?php if (!$upcomingSchedules): ?><p class="text-secondary mb-0">Belum ada jadwal mendatang yang dipublikasikan.</p><?php endif; ?>
                    <?php foreach ($upcomingSchedules as $schedule): ?>
                        <div class="schedule-upcoming-row">
                            <div><strong><?= e($schedule['title']) ?></strong><div class="small text-secondary"><?= e(schedule_format_date((string) $schedule['schedule_date'], (string) $scheduleSettings['timezone'])) ?> · <?= e(schedule_format_time((string) $schedule['start_time'])) ?>–<?= e(schedule_format_time((string) $schedule['end_time'])) ?> WIB · <?= e($schedule['nama_event'] ?: 'Kegiatan umum') ?></div></div>
                            <span class="badge text-bg-light border"><?= (int) $schedule['session_count'] ?> sesi</span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white fw-semibold"><i class="bi bi-activity me-1"></i> Aktivitas Jadwal Terbaru</div>
                <div class="card-body">
                    <?php if (!$activityRows): ?><p class="text-secondary mb-0">Belum ada perubahan yang tercatat.</p><?php endif; ?>
                    <?php foreach ($activityRows as $activity): ?>
                        <div class="schedule-upcoming-row">
                            <div><strong><?= e($activity['item_name']) ?></strong><div class="small text-secondary"><?= e($activity['summary']) ?></div><small class="text-secondary"><?= e($activity['admin_name'] ?: 'Admin tidak tersedia') ?></small></div>
                            <small class="text-secondary text-nowrap"><?= e(date('d/m H:i', strtotime($activity['created_at']))) ?></small>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</section>
<div class="row g-3">
    <div class="col-md-4"><a class="management-card" href="admin/lomba/index.php"><i class="bi bi-award"></i><strong>Manajemen Lomba</strong><span>Status, kategori, dan batas anggota</span></a></div>
    <div class="col-md-4"><a class="management-card" href="admin/peserta/index.php"><i class="bi bi-person-badge"></i><strong>Manajemen Peserta</strong><span>Identitas utama dan akun peserta</span></a></div>
    <div class="col-md-4"><a class="management-card" href="admin/jadwal/index.php"><i class="bi bi-calendar-week"></i><strong>Jadwal &amp; Sesi</strong><span>Waktu dan status kegiatan</span></a></div>
</div>
<?php
$content = ob_get_clean();
render_admin_shell('Dashboard Admin', $content);
