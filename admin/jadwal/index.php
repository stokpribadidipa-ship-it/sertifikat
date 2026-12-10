<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../models/schedule.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);

    try {
        $pdo = database();
        $settings = schedule_settings($pdo);
        $adminId = (int) $_SESSION['auth']['id'];

        if ($action === 'delete') {
            if (!$id || $id < 1) {
                throw new InvalidArgumentException('ID jadwal tidak valid.');
            }
            $pdo->beginTransaction();
            $delete = $pdo->prepare('DELETE FROM event_schedules WHERE id = :id');
            $delete->execute(['id' => $id]);
            if ($delete->rowCount() !== 1) {
                throw new InvalidArgumentException('Jadwal tidak ditemukan.');
            }
            $pdo->commit();
            $_SESSION['flash_success'] = 'Jadwal dihapus. Sesi dan data kehadiran yang sudah ada tetap dipertahankan sebagai sesi tanpa jadwal induk.';
        } elseif (in_array($action, ['create', 'update'], true)) {
            $title = trim((string) ($_POST['title'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));
            $date = trim((string) ($_POST['schedule_date'] ?? ''));
            $start = schedule_parse_time(trim((string) ($_POST['start_time'] ?? '')));
            $end = schedule_parse_time(trim((string) ($_POST['end_time'] ?? '')));
            $status = (string) ($_POST['status'] ?? '');
            $eventInput = trim((string) ($_POST['event_id'] ?? ''));
            $locationInput = trim((string) ($_POST['location_id'] ?? ''));
            $eventId = $eventInput === '' ? null : filter_var($eventInput, FILTER_VALIDATE_INT);
            $locationId = $locationInput === '' ? null : filter_var($locationInput, FILTER_VALIDATE_INT);

            if ($title === '' || mb_strlen($title, 'UTF-8') > 150 || mb_strlen($description, 'UTF-8') > 5000) {
                throw new InvalidArgumentException('Judul wajib diisi (maksimal 150 karakter); deskripsi maksimal 5.000 karakter.');
            }
            if (($eventInput !== '' && (!$eventId || $eventId < 1))
                || ($locationInput !== '' && (!$locationId || $locationId < 1))
            ) {
                throw new InvalidArgumentException('Pilihan lomba atau lokasi tidak valid.');
            }
            if (!in_array($status, ['draft', 'open', 'closed', 'ongoing', 'finished'], true)) {
                throw new InvalidArgumentException('Status jadwal tidak valid.');
            }

            schedule_validate_window($date, $start, $end, $settings);
            if ($eventId !== null) {
                $eventCheck = $pdo->prepare('SELECT id FROM events WHERE id = :id');
                $eventCheck->execute(['id' => $eventId]);
                if (!$eventCheck->fetchColumn()) {
                    throw new InvalidArgumentException('Lomba yang dipilih tidak ditemukan.');
                }
            }

            $pdo->beginTransaction();
            $old = null;
            $children = [];
            if ($action === 'update') {
                if (!$id || $id < 1) {
                    throw new InvalidArgumentException('ID jadwal tidak valid.');
                }
                $oldStmt = $pdo->prepare(
                    'SELECT * FROM event_schedules WHERE id = :id FOR UPDATE'
                );
                $oldStmt->execute(['id' => $id]);
                $old = $oldStmt->fetch();
                if (!$old) {
                    throw new InvalidArgumentException('Jadwal tidak ditemukan.');
                }
                $childStmt = $pdo->prepare(
                    'SELECT id, event_id, tanggal, waktu_mulai, waktu_selesai, location_id, lokasi
                     FROM event_sessions
                     WHERE event_schedule_id = :id
                     ORDER BY id
                     FOR UPDATE'
                );
                $childStmt->execute(['id' => $id]);
                $children = $childStmt->fetchAll();
            }

            $locationName = '';
            if ($locationId !== null) {
                $locationCheck = $pdo->prepare(
                    'SELECT id, name, is_active FROM event_locations WHERE id = :id'
                );
                $locationCheck->execute(['id' => $locationId]);
                $location = $locationCheck->fetch();
                $sameLocation = $old && (int) ($old['location_id'] ?? 0) === $locationId;
                if (!$location || (!$location['is_active'] && !$sameLocation)) {
                    throw new InvalidArgumentException('Lokasi tidak ditemukan atau sudah dinonaktifkan.');
                }
                $locationName = (string) $location['name'];
            }

            $datesToLock = [$date];
            if ($old) {
                $datesToLock[] = (string) $old['schedule_date'];
            }
            $datesToLock = array_values(array_unique($datesToLock));
            sort($datesToLock);
            foreach ($datesToLock as $dateToLock) {
                schedule_lock_date($pdo, $dateToLock);
            }

            if ($status !== 'cancelled') {
                $scheduleConflicts = schedule_find_schedule_conflicts($pdo, [
                    'date' => $date,
                    'start_time' => $start,
                    'end_time' => $end,
                    'location_id' => $locationId,
                    'location_name' => $locationName,
                    'exclude_schedule_id' => $id,
                ]);
                if ($scheduleConflicts) {
                    throw new InvalidArgumentException(schedule_conflict_message($scheduleConflicts, (string) $settings['timezone']));
                }
            }

            foreach ($children as $child) {
                if ($eventId !== null && (int) $child['event_id'] !== $eventId) {
                    throw new InvalidArgumentException('Jadwal tidak dapat dipindah ke lomba lain karena sudah memiliki sesi terkait.');
                }
                if ($status !== 'cancelled') {
                    $resources = schedule_session_resources($pdo, (int) $child['id']);
                    $conflicts = schedule_find_session_conflicts($pdo, [
                        'date' => $date,
                        'start_time' => $child['waktu_mulai'],
                        'end_time' => $child['waktu_selesai'],
                        'location_id' => $child['location_id'],
                        'location_name' => $child['lokasi'] ?? '',
                        'participant_ids' => $resources['participant_ids'],
                        'team_ids' => $resources['team_ids'],
                        'exclude_session_id' => (int) $child['id'],
                    ]);
                    $scheduleConflicts = schedule_find_parent_schedule_conflicts($pdo, [
                        'date' => $date,
                        'start_time' => $child['waktu_mulai'],
                        'end_time' => $child['waktu_selesai'],
                        'location_id' => $child['location_id'],
                        'location_name' => $child['lokasi'] ?? '',
                        'exclude_schedule_id' => $id,
                    ]);
                    $conflicts = array_merge($conflicts, $scheduleConflicts);
                    if ($conflicts) {
                        throw new InvalidArgumentException(schedule_conflict_message($conflicts, (string) $settings['timezone']));
                    }
                }
                schedule_validate_window(
                    $date,
                    (string) $child['waktu_mulai'],
                    (string) $child['waktu_selesai'],
                    $settings,
                    ['schedule_date' => $date, 'start_time' => $start, 'end_time' => $end]
                );
            }

            if ($action === 'create') {
                $stmt = $pdo->prepare(
                    'INSERT INTO event_schedules
                     (event_id, location_id, title, description, schedule_date, start_time, end_time, status, created_by, updated_by)
                     VALUES
                     (:event_id, :location_id, :title, :description, :schedule_date, :start_time, :end_time, :status, :created_by, :updated_by)'
                );
                $stmt->execute([
                    'event_id' => $eventId,
                    'location_id' => $locationId,
                    'title' => $title,
                    'description' => $description !== '' ? $description : null,
                    'schedule_date' => $date,
                    'start_time' => $start,
                    'end_time' => $end,
                    'status' => $status,
                    'created_by' => $adminId,
                    'updated_by' => $adminId,
                ]);
                $newId = (int) $pdo->lastInsertId();
                schedule_record_change($pdo, $newId, null, $adminId, 'Rancangan jadwal dibuat oleh Admin.');
                $_SESSION['flash_success'] = 'Rancangan jadwal berhasil dibuat.';
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE event_schedules
                     SET event_id = :event_id, location_id = :location_id, title = :title,
                         description = :description, schedule_date = :schedule_date,
                         start_time = :start_time, end_time = :end_time, status = :status,
                         updated_by = :admin_id
                     WHERE id = :id'
                );
                $stmt->execute([
                    'event_id' => $eventId,
                    'location_id' => $locationId,
                    'title' => $title,
                    'description' => $description !== '' ? $description : null,
                    'schedule_date' => $date,
                    'start_time' => $start,
                    'end_time' => $end,
                    'status' => $status,
                    'admin_id' => $adminId,
                    'id' => $id,
                ]);
                $changes = [];
                if ($old['schedule_date'] !== $date) {
                    $move = $pdo->prepare(
                        'UPDATE event_sessions SET tanggal = :date WHERE event_schedule_id = :schedule_id'
                    );
                    $move->execute(['date' => $date, 'schedule_id' => $id]);
                    $changes[] = 'tanggal ' . schedule_format_date((string) $old['schedule_date'], (string) $settings['timezone']) .
                        ' → ' . schedule_format_date($date, (string) $settings['timezone']);
                }
                if ($old['start_time'] !== $start || $old['end_time'] !== $end) {
                    $changes[] = 'rentang waktu ' . schedule_format_time((string) $old['start_time']) . '–' .
                        schedule_format_time((string) $old['end_time']) . ' → ' .
                        schedule_format_time($start) . '–' . schedule_format_time($end);
                }
                if ((int) ($old['location_id'] ?? 0) !== (int) ($locationId ?? 0)) {
                    $changes[] = 'lokasi jadwal diperbarui';
                }
                if ($old['status'] !== $status) {
                    $changes[] = 'status ' . $old['status'] . ' → ' . $status;
                }
                if ($old['title'] !== $title) {
                    $changes[] = 'judul diperbarui';
                }
                if ($changes) {
                    schedule_record_change($pdo, (int) $id, null, $adminId, implode('; ', $changes) . '.');
                }
                $_SESSION['flash_success'] = 'Jadwal berhasil diperbarui.';
            }
            $pdo->commit();
        } else {
            throw new InvalidArgumentException('Aksi jadwal tidak dikenali.');
        }
    } catch (InvalidArgumentException $exception) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['flash_error'] = $exception->getMessage();
    } catch (PDOException $exception) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        log_exception('Event schedule update failed', $exception);
        $_SESSION['flash_error'] = 'Jadwal tidak dapat disimpan. Periksa bentrok dan data yang masih terkait.';
    } catch (Throwable $exception) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        log_exception('Event schedule update failed', $exception);
        $_SESSION['flash_error'] = 'Terjadi kesalahan saat mengelola jadwal.';
    }

    redirect('/admin/jadwal/index.php');
}

$pdo = database();
$settings = schedule_settings($pdo);
$timezone = new DateTimeZone((string) $settings['timezone']);
$today = new DateTimeImmutable('today', $timezone);
$anchorInput = trim((string) ($_GET['anchor'] ?? $today->format('Y-m-d')));
try {
    $anchor = schedule_parse_date($anchorInput, (string) $settings['timezone']);
} catch (InvalidArgumentException $exception) {
    $anchor = $today;
}
$calendarView = (string) ($_GET['view'] ?? 'week');
if (!in_array($calendarView, ['week', 'month'], true)) {
    $calendarView = 'week';
}
$eventFilter = filter_input(INPUT_GET, 'event_id', FILTER_VALIDATE_INT) ?: null;
$locationFilter = filter_input(INPUT_GET, 'location_id', FILTER_VALIDATE_INT) ?: null;
$statusFilter = (string) ($_GET['status'] ?? '');
if (!in_array($statusFilter, ['draft', 'open', 'closed', 'ongoing', 'finished'], true)) {
    $statusFilter = '';
}
$detailId = filter_input(INPUT_GET, 'detail', FILTER_VALIDATE_INT) ?: null;
$editId = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT) ?: null;
$editSchedule = null;
if ($editId) {
    $editStmt = $pdo->prepare('SELECT * FROM event_schedules WHERE id = :id');
    $editStmt->execute(['id' => $editId]);
    $editSchedule = $editStmt->fetch() ?: null;
}

$events = $pdo->query('SELECT id, nama_event, jenis_pendaftaran FROM events ORDER BY nama_event')->fetchAll();
$locations = $pdo->query('SELECT id, name, is_active FROM event_locations ORDER BY is_active DESC, name')->fetchAll();
$statsStmt = $pdo->prepare(
    'SELECT
        (SELECT COUNT(*) FROM event_schedules) AS total_schedules,
        (SELECT COUNT(*) FROM event_sessions) AS total_sessions,
        (SELECT COUNT(*) FROM event_schedules WHERE schedule_date = :today_schedule) AS schedules_today,
        (SELECT COUNT(*) FROM event_sessions WHERE tanggal = :today_session) AS sessions_today,
        (SELECT COUNT(*) FROM event_schedules WHERE schedule_date >= :upcoming_from AND status IN (\'published\',\'ongoing\')) AS upcoming_schedules,
        (SELECT COUNT(*) FROM event_sessions WHERE status = \'completed\') AS completed_sessions,
        (SELECT COUNT(*) FROM event_schedules WHERE status = \'draft\') AS draft_schedules'
);
$statsStmt->execute([
    'today_schedule' => $today->format('Y-m-d'),
    'today_session' => $today->format('Y-m-d'),
    'upcoming_from' => $today->format('Y-m-d'),
]);
$globalStats = $statsStmt->fetch();
$conflictPairs = schedule_collect_conflicts(
    $pdo,
    (string) $settings['period_start_date'],
    (string) $settings['period_end_date']
);
$globalStats['schedule_conflicts'] = count($conflictPairs);

if ($calendarView === 'week') {
    $rangeStart = $anchor->modify('monday this week');
    $rangeEnd = $rangeStart->modify('+6 days');
} else {
    $monthStart = $anchor->modify('first day of this month');
    $monthEnd = $anchor->modify('last day of this month');
    $rangeStart = $monthStart->modify('monday this week');
    $rangeEnd = $monthEnd->modify('sunday this week');
}
$rangeStartValue = $rangeStart->format('Y-m-d');
$rangeEndValue = $rangeEnd->format('Y-m-d');

$scheduleWhere = ['sc.schedule_date BETWEEN :range_start AND :range_end'];
$scheduleParams = ['range_start' => $rangeStartValue, 'range_end' => $rangeEndValue];
if ($eventFilter) {
    $scheduleWhere[] = 'sc.event_id = :event_id';
    $scheduleParams['event_id'] = $eventFilter;
}
if ($locationFilter) {
    $scheduleWhere[] = '(sc.location_id = :schedule_location OR EXISTS (
        SELECT 1 FROM event_sessions filtered_es
        WHERE filtered_es.event_schedule_id = sc.id AND filtered_es.location_id = :session_location
    ))';
    $scheduleParams['schedule_location'] = $locationFilter;
    $scheduleParams['session_location'] = $locationFilter;
}
if ($statusFilter !== '') {
    $scheduleWhere[] = 'sc.status = :status';
    $scheduleParams['status'] = $statusFilter;
}
$scheduleStmt = $pdo->prepare(
    'SELECT sc.*, e.nama_event, el.name AS location_name
     FROM event_schedules sc
     LEFT JOIN events e ON e.id = sc.event_id
     LEFT JOIN event_locations el ON el.id = sc.location_id
     WHERE ' . implode(' AND ', $scheduleWhere) . '
     ORDER BY sc.schedule_date, sc.start_time, sc.id'
);
$scheduleStmt->execute($scheduleParams);
$calendarSchedules = $scheduleStmt->fetchAll();

$sessionWhere = [
    'es.tanggal BETWEEN :range_start AND :range_end',
    'es.event_schedule_id IS NOT NULL',
];
$sessionParams = ['range_start' => $rangeStartValue, 'range_end' => $rangeEndValue];
if ($eventFilter) {
    $sessionWhere[] = 'es.event_id = :event_id';
    $sessionParams['event_id'] = $eventFilter;
}
if ($locationFilter) {
    $sessionWhere[] = 'es.location_id = :location_id';
    $sessionParams['location_id'] = $locationFilter;
}
$calendarSessionStmt = $pdo->prepare(
    'SELECT es.*, e.nama_event, el.name AS location_name
     FROM event_sessions es
     JOIN events e ON e.id = es.event_id
     LEFT JOIN event_locations el ON el.id = es.location_id
     WHERE ' . implode(' AND ', $sessionWhere) . '
     ORDER BY es.tanggal, es.waktu_mulai, es.id'
);
$calendarSessionStmt->execute($sessionParams);
$calendarSessions = $calendarSessionStmt->fetchAll();

$legacyWhere = ['es.tanggal BETWEEN :range_start AND :range_end', 'es.event_schedule_id IS NULL'];
$legacyParams = ['range_start' => $rangeStartValue, 'range_end' => $rangeEndValue];
if ($eventFilter) {
    $legacyWhere[] = 'es.event_id = :event_id';
    $legacyParams['event_id'] = $eventFilter;
}
if ($locationFilter) {
    $legacyWhere[] = 'es.location_id = :location_id';
    $legacyParams['location_id'] = $locationFilter;
}
$legacyStmt = $pdo->prepare(
    'SELECT es.*, e.nama_event, el.name AS location_name
     FROM event_sessions es
     JOIN events e ON e.id = es.event_id
     LEFT JOIN event_locations el ON el.id = es.location_id
     WHERE ' . implode(' AND ', $legacyWhere) . '
     ORDER BY es.tanggal, es.waktu_mulai, es.id'
);
$legacyStmt->execute($legacyParams);
$legacySessions = $legacyStmt->fetchAll();

$schedulesByDate = [];
foreach ($calendarSchedules as $schedule) {
    $schedulesByDate[$schedule['schedule_date']][] = $schedule;
}
$sessionsByDate = [];
foreach (array_merge($calendarSessions, $legacySessions) as $session) {
    $sessionsByDate[$session['tanggal']][] = $session;
}
$weekDates = [];
for ($day = $rangeStart; $day <= $rangeEnd; $day = $day->modify('+1 day')) {
    $weekDates[] = $day;
}

$detailSchedule = null;
$detailSessions = [];
$detailChanges = [];
if ($detailId) {
    $detailStmt = $pdo->prepare(
        'SELECT sc.*, e.nama_event, el.name AS location_name
         FROM event_schedules sc
         LEFT JOIN events e ON e.id = sc.event_id
         LEFT JOIN event_locations el ON el.id = sc.location_id
         WHERE sc.id = :id'
    );
    $detailStmt->execute(['id' => $detailId]);
    $detailSchedule = $detailStmt->fetch() ?: null;
    if ($detailSchedule) {
        $childStmt = $pdo->prepare(
            'SELECT es.*, e.nama_event, el.name AS location_name
             FROM event_sessions es
             JOIN events e ON e.id = es.event_id
             LEFT JOIN event_locations el ON el.id = es.location_id
             WHERE es.event_schedule_id = :id
             ORDER BY es.tanggal, es.waktu_mulai'
        );
        $childStmt->execute(['id' => $detailId]);
        $detailSessions = $childStmt->fetchAll();
        $changesStmt = $pdo->prepare(
            'SELECT scl.summary, scl.created_at, a.nama AS admin_name
             FROM schedule_change_logs scl
             LEFT JOIN admins a ON a.id = scl.admin_id
             WHERE scl.event_schedule_id = :id
             ORDER BY scl.created_at DESC
             LIMIT 10'
        );
        $changesStmt->execute(['id' => $detailId]);
        $detailChanges = $changesStmt->fetchAll();
    }
}

$error = flash('flash_error');
$success = flash('flash_success');
$monthTitle = schedule_format_date($anchor->modify('first day of this month')->format('Y-m-d'), (string) $settings['timezone']);
$rangeTitle = $calendarView === 'week'
    ? schedule_format_date($rangeStartValue, (string) $settings['timezone']) . ' – ' . schedule_format_date($rangeEndValue, (string) $settings['timezone'])
    : $monthTitle;
$editSchedule = $editSchedule ?: [
    'id' => '',
    'event_id' => '',
    'location_id' => '',
    'title' => '',
    'description' => '',
    'schedule_date' => $anchor->format('Y-m-d'),
    'start_time' => $settings['day_start_time'],
    'end_time' => $settings['day_end_time'],
    'status' => 'draft',
];
ob_start();
?>
<div class="page-heading schedule-page-heading">
    <div><h1>Jadwal &amp; Sesi Classmeet</h1><p>Jadwal adalah rentang kegiatan; sesi adalah bagian kegiatan dengan waktu dan lokasi tertentu.</p></div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-outline-primary" href="admin/jadwal/sesi.php"><i class="bi bi-clock-history me-1"></i> Kelola Sesi</a>
        <a class="btn btn-outline-primary" href="admin/jadwal/lokasi.php"><i class="bi bi-geo-alt me-1"></i> Lokasi</a>
        <a class="btn btn-outline-primary" href="admin/jadwal/pengaturan.php"><i class="bi bi-gear me-1"></i> Pengaturan</a>
    </div>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="alert alert-warning d-flex gap-2 align-items-start">
    <i class="bi bi-info-circle-fill mt-1"></i>
    <div><strong>Rancangan awal, belum disahkan.</strong> Jadwal 10–17 Desember 2026 tersimpan sebagai draft. Hanya jadwal yang dipublikasikan dapat ditampilkan kepada peserta.</div>
</div>

<div class="row g-3 mb-4 schedule-stat-grid">
    <div class="col-6 col-xl-3"><div class="schedule-stat"><span>Total jadwal</span><strong><?= (int) $globalStats['total_schedules'] ?></strong></div></div>
    <div class="col-6 col-xl-3"><div class="schedule-stat"><span>Total sesi</span><strong><?= (int) $globalStats['total_sessions'] ?></strong></div></div>
    <div class="col-6 col-xl-3"><div class="schedule-stat"><span>Jadwal hari ini</span><strong><?= (int) $globalStats['schedules_today'] ?></strong></div></div>
    <div class="col-6 col-xl-3"><div class="schedule-stat"><span>Sesi hari ini</span><strong><?= (int) $globalStats['sessions_today'] ?></strong></div></div>
    <div class="col-6 col-xl-3"><div class="schedule-stat"><span>Jadwal mendatang</span><strong><?= (int) $globalStats['upcoming_schedules'] ?></strong></div></div>
    <div class="col-6 col-xl-3"><div class="schedule-stat"><span>Sesi selesai</span><strong><?= (int) $globalStats['completed_sessions'] ?></strong></div></div>
    <div class="col-6 col-xl-3"><div class="schedule-stat"><span>Jadwal draft</span><strong><?= (int) $globalStats['draft_schedules'] ?></strong></div></div>
    <div class="col-6 col-xl-3"><div class="schedule-stat <?= $globalStats['schedule_conflicts'] ? 'schedule-stat-warning' : '' ?>"><span>Pasangan sesi bentrok</span><strong><?= (int) $globalStats['schedule_conflicts'] ?></strong></div></div>
</div>

<div class="row g-3 mb-4">
    <div class="col-xl-5">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-calendar-plus me-1"></i> <?= $editSchedule['id'] ? 'Edit Jadwal' : 'Buat Jadwal' ?></div>
            <div class="card-body">
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="<?= $editSchedule['id'] ? 'update' : 'create' ?>">
                    <input type="hidden" name="id" value="<?= (int) ($editSchedule['id'] ?: 0) ?>">
                    <label class="form-label" for="scheduleTitle">Nama kegiatan / lomba</label>
                    <input class="form-control mb-3" id="scheduleTitle" name="title" value="<?= e($editSchedule['title']) ?>" maxlength="150" required>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="scheduleEvent">Kategori lomba</label>
                            <select class="form-select" id="scheduleEvent" name="event_id">
                                <option value="">Kegiatan umum / multi-lomba</option>
                                <?php foreach ($events as $event): ?>
                                    <option value="<?= (int) $event['id'] ?>" <?= (int) $editSchedule['event_id'] === (int) $event['id'] ? 'selected' : '' ?>><?= e($event['nama_event']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="scheduleLocation">Lokasi utama (opsional)</label>
                            <select class="form-select" id="scheduleLocation" name="location_id">
                                <option value="">Belum ditentukan</option>
                                <?php foreach ($locations as $location): ?>
                                    <option value="<?= (int) $location['id'] ?>" <?= (int) $editSchedule['location_id'] === (int) $location['id'] ? 'selected' : '' ?> <?= !$location['is_active'] && (int) $editSchedule['location_id'] !== (int) $location['id'] ? 'disabled' : '' ?>>
                                        <?= e($location['name']) ?><?= !$location['is_active'] ? ' (nonaktif)' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4"><label class="form-label" for="scheduleDate">Tanggal</label><input class="form-control" id="scheduleDate" name="schedule_date" type="date" min="<?= e($settings['period_start_date']) ?>" max="<?= e($settings['period_end_date']) ?>" value="<?= e($editSchedule['schedule_date']) ?>" required></div>
                        <div class="col-md-4"><label class="form-label" for="scheduleStart">Mulai</label><input class="form-control" id="scheduleStart" name="start_time" type="time" min="<?= e(substr($settings['day_start_time'], 0, 5)) ?>" max="<?= e(substr($settings['day_end_time'], 0, 5)) ?>" value="<?= e(substr($editSchedule['start_time'], 0, 5)) ?>" required></div>
                        <div class="col-md-4"><label class="form-label" for="scheduleEnd">Selesai</label><input class="form-control" id="scheduleEnd" name="end_time" type="time" min="<?= e(substr($settings['day_start_time'], 0, 5)) ?>" max="<?= e(substr($settings['day_end_time'], 0, 5)) ?>" value="<?= e(substr($editSchedule['end_time'], 0, 5)) ?>" required></div>
                        <div class="col-12">
                            <label class="form-label" for="scheduleStatus">Status</label>
                            <select class="form-select" id="scheduleStatus" name="status" required>
                                <?php foreach (['draft' => 'Draft', 'open' => 'Open', 'closed' => 'Closed', 'ongoing' => 'Ongoing', 'finished' => 'Finished'] as $value => $label): ?>
                                    <option value="<?= e($value) ?>" <?= $editSchedule['status'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12"><label class="form-label" for="scheduleDescription">Catatan</label><textarea class="form-control" id="scheduleDescription" name="description" rows="2" maxlength="5000"><?= e($editSchedule['description'] ?? '') ?></textarea></div>
                    </div>
                    <div class="d-flex gap-2 mt-3">
                        <button class="btn btn-primary" type="submit"><i class="bi bi-save me-1"></i> Simpan</button>
                        <?php if ($editSchedule['id']): ?><a class="btn btn-outline-secondary" href="admin/jadwal/index.php">Batal edit</a><?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-xl-7">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
                <strong><i class="bi bi-calendar3 me-1"></i> Kalender Jadwal</strong>
                <div class="btn-group btn-group-sm" role="group" aria-label="Tampilan kalender">
                    <a class="btn <?= $calendarView === 'week' ? 'btn-primary' : 'btn-outline-primary' ?>" href="admin/jadwal/index.php?<?= http_build_query(['view' => 'week', 'anchor' => $anchor->format('Y-m-d'), 'event_id' => $eventFilter, 'location_id' => $locationFilter, 'status' => $statusFilter]) ?>">Minggu</a>
                    <a class="btn <?= $calendarView === 'month' ? 'btn-primary' : 'btn-outline-primary' ?>" href="admin/jadwal/index.php?<?= http_build_query(['view' => 'month', 'anchor' => $anchor->format('Y-m-d'), 'event_id' => $eventFilter, 'location_id' => $locationFilter, 'status' => $statusFilter]) ?>">Bulan</a>
                </div>
            </div>
            <div class="card-body">
                <form method="get" class="row g-2 align-items-end mb-3">
                    <input type="hidden" name="view" value="<?= e($calendarView) ?>">
                    <div class="col-sm-6 col-lg-3"><label class="form-label small" for="calendarAnchor">Tanggal</label><input class="form-control form-control-sm" id="calendarAnchor" name="anchor" type="date" value="<?= e($anchor->format('Y-m-d')) ?>"></div>
                    <div class="col-sm-6 col-lg-3"><label class="form-label small" for="calendarEvent">Lomba</label><select class="form-select form-select-sm" id="calendarEvent" name="event_id"><option value="">Semua</option><?php foreach ($events as $event): ?><option value="<?= (int) $event['id'] ?>" <?= $eventFilter === (int) $event['id'] ? 'selected' : '' ?>><?= e($event['nama_event']) ?></option><?php endforeach; ?></select></div>
                    <div class="col-sm-6 col-lg-3"><label class="form-label small" for="calendarLocation">Lokasi</label><select class="form-select form-select-sm" id="calendarLocation" name="location_id"><option value="">Semua</option><?php foreach ($locations as $location): ?><option value="<?= (int) $location['id'] ?>" <?= $locationFilter === (int) $location['id'] ? 'selected' : '' ?>><?= e($location['name']) ?></option><?php endforeach; ?></select></div>
                    <div class="col-sm-6 col-lg-3"><label class="form-label small" for="calendarStatus">Status</label><select class="form-select form-select-sm" id="calendarStatus" name="status"><option value="">Semua</option><?php foreach (['draft','open','closed','ongoing','finished'] as $status): ?><option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option><?php endforeach; ?></select></div>
                    <div class="col-12 d-flex gap-2"><button class="btn btn-sm btn-outline-primary" type="submit"><i class="bi bi-funnel me-1"></i> Filter</button><a class="btn btn-sm btn-outline-secondary" href="admin/jadwal/index.php">Reset</a></div>
                </form>
                <?php
                $step = $calendarView === 'week' ? '7 days' : '1 month';
                $previous = $anchor->modify('-' . $step)->format('Y-m-d');
                $next = $anchor->modify('+' . $step)->format('Y-m-d');
                $navParams = ['view' => $calendarView, 'event_id' => $eventFilter, 'location_id' => $locationFilter, 'status' => $statusFilter];
                ?>
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <a class="btn btn-sm btn-light" href="admin/jadwal/index.php?<?= http_build_query($navParams + ['anchor' => $previous]) ?>" aria-label="Periode sebelumnya"><i class="bi bi-chevron-left"></i></a>
                    <strong class="small text-center"><?= e($rangeTitle) ?></strong>
                    <a class="btn btn-sm btn-light" href="admin/jadwal/index.php?<?= http_build_query($navParams + ['anchor' => $next]) ?>" aria-label="Periode berikutnya"><i class="bi bi-chevron-right"></i></a>
                </div>
                <div class="schedule-calendar <?= $calendarView === 'month' ? 'schedule-calendar-month' : 'schedule-calendar-week' ?>">
                    <?php foreach (['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'] as $dayLabel): ?><div class="schedule-calendar-heading"><?= e($dayLabel) ?></div><?php endforeach; ?>
                    <?php foreach ($weekDates as $day): ?>
                        <?php $dayValue = $day->format('Y-m-d'); ?>
                        <?php $weekdayShort = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'][(int) $day->format('N') - 1]; ?>
                        <section class="schedule-calendar-day <?= $day->format('m') !== $anchor->format('m') ? 'is-outside-month' : '' ?> <?= $dayValue === $today->format('Y-m-d') ? 'is-today' : '' ?>">
                            <header><span><?= e($day->format('j')) ?></span><small><?= e($weekdayShort . ' ' . $day->format('d/m')) ?></small></header>
                            <div class="schedule-calendar-items">
                                <?php foreach ($schedulesByDate[$dayValue] ?? [] as $schedule): ?>
                                    <a class="schedule-calendar-item schedule-status-<?= e($schedule['status']) ?>" href="admin/jadwal/index.php?<?= http_build_query(['view' => $calendarView, 'anchor' => $anchor->format('Y-m-d'), 'detail' => (int) $schedule['id'], 'event_id' => $eventFilter, 'location_id' => $locationFilter, 'status' => $statusFilter]) ?>#schedule-detail">
                                        <strong><?= e($schedule['title']) ?></strong>
                                        <span><?= e(substr($schedule['start_time'], 0, 5)) ?>–<?= e(substr($schedule['end_time'], 0, 5)) ?></span>
                                        <small><?= e($schedule['nama_event'] ?: 'Kegiatan umum') ?></small>
                                    </a>
                                <?php endforeach; ?>
                                <?php foreach ($sessionsByDate[$dayValue] ?? [] as $session): ?>
                                    <?php if ($statusFilter !== '' && $session['status'] !== $statusFilter) { continue; } ?>
                                    <a class="schedule-calendar-item schedule-session-item" href="<?= $session['event_schedule_id'] ? 'admin/jadwal/index.php?' . e(http_build_query(['view' => $calendarView, 'anchor' => $anchor->format('Y-m-d'), 'detail' => (int) $session['event_schedule_id']])) . '#schedule-detail' : 'admin/jadwal/sesi.php?session_id=' . (int) $session['id'] ?>">
                                        <strong><?= e($session['nama_sesi']) ?></strong>
                                        <span><?= e(substr($session['waktu_mulai'], 0, 5)) ?>–<?= e(substr($session['waktu_selesai'], 0, 5)) ?></span>
                                        <small><?= e($session['nama_event']) ?> · <?= e($session['location_name'] ?: 'Lokasi belum ditentukan') ?></small>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </section>
                    <?php endforeach; ?>
                </div>
                <div class="small text-secondary mt-2"><span class="badge text-bg-secondary">Draft</span> belum resmi · <span class="badge text-bg-success">Published</span> tampil untuk peserta yang terdaftar/terjadwal.</div>
            </div>
        </div>
    </div>
</div>

<?php if ($detailSchedule): ?>
<section class="card border-0 shadow-sm mb-4" id="schedule-detail">
    <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div><strong><?= e($detailSchedule['title']) ?></strong><div class="small text-secondary"><?= e(schedule_format_date((string) $detailSchedule['schedule_date'], (string) $settings['timezone'])) ?> · <?= e(schedule_format_time((string) $detailSchedule['start_time'])) ?>–<?= e(schedule_format_time((string) $detailSchedule['end_time'])) ?> WIB · <?= e($detailSchedule['nama_event'] ?: 'Kegiatan umum') ?></div></div>
        <span class="badge <?= $detailSchedule['status'] === 'published' ? 'text-bg-success' : ($detailSchedule['status'] === 'cancelled' ? 'text-bg-danger' : 'text-bg-secondary') ?>"><?= e(ucfirst($detailSchedule['status'])) ?></span>
    </div>
    <div class="card-body">
        <?php if ($detailSchedule['description']): ?><p><?= nl2br(e($detailSchedule['description'])) ?></p><?php endif; ?>
        <h2 class="h6">Sesi pada jadwal ini</h2>
        <?php if (!$detailSessions): ?><p class="text-secondary">Belum ada sesi. Buat sesi manual atau jalankan generator untuk lomba yang sudah dipilih.</p><?php endif; ?>
        <?php if ($detailSessions): ?>
            <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Sesi</th><th>Lomba</th><th>Waktu</th><th>Lokasi</th><th>Status</th></tr></thead><tbody>
                <?php foreach ($detailSessions as $session): ?><tr><td><?= e($session['nama_sesi']) ?><div class="small text-secondary"><?= e($session['session_code']) ?></div></td><td><?= e($session['nama_event']) ?></td><td><?= e(schedule_format_time((string) $session['waktu_mulai'])) ?>–<?= e(schedule_format_time((string) $session['waktu_selesai'])) ?></td><td><?= e($session['location_name'] ?: 'Belum ditentukan') ?></td><td><?= e(ucfirst($session['status'])) ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
        <a class="btn btn-sm btn-outline-primary" href="admin/jadwal/sesi.php?schedule_id=<?= (int) $detailSchedule['id'] ?>"><i class="bi bi-clock me-1"></i> Kelola / Buat Sesi</a>
        <h2 class="h6 mt-4">Perubahan jadwal</h2>
        <?php if (!$detailChanges): ?><p class="small text-secondary">Belum ada perubahan yang tercatat.</p><?php endif; ?>
        <?php foreach ($detailChanges as $change): ?><div class="schedule-change-entry"><strong><?= e($change['summary']) ?></strong><small><?= e(date('d/m/Y H:i', strtotime($change['created_at']))) ?> WIB · <?= e($change['admin_name'] ?: 'Admin tidak tersedia') ?></small></div><?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<div class="table-card mb-4">
    <div class="table-card-header"><strong>Jadwal dalam periode kalender</strong><span class="text-secondary small"><?= count($calendarSchedules) ?> jadwal · <?= count($calendarSessions) + count($legacySessions) ?> sesi</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Kegiatan</th><th>Tanggal</th><th>Waktu</th><th>Lomba / Lokasi</th><th>Status</th><th class="text-end">Aksi</th></tr></thead>
            <tbody>
            <?php if (!$calendarSchedules && !$calendarSessions && !$legacySessions): ?><tr><td colspan="6" class="text-center py-4 text-secondary">Tidak ada jadwal pada rentang kalender ini.</td></tr><?php endif; ?>
            <?php foreach ($calendarSchedules as $schedule): ?>
                <tr>
                    <td><strong><?= e($schedule['title']) ?></strong></td>
                    <td><?= e(schedule_format_date((string) $schedule['schedule_date'], (string) $settings['timezone'])) ?></td>
                    <td><?= e(schedule_format_time((string) $schedule['start_time'])) ?>–<?= e(schedule_format_time((string) $schedule['end_time'])) ?> WIB</td>
                    <td><?= e($schedule['nama_event'] ?: 'Kegiatan umum') ?><div class="small text-secondary"><?= e($schedule['location_name'] ?: 'Lokasi belum ditentukan') ?></div></td>
                    <td><span class="badge schedule-status-badge schedule-status-<?= e($schedule['status']) ?>"><?= e(ucfirst($schedule['status'])) ?></span></td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-sm btn-outline-primary" href="admin/jadwal/index.php?<?= http_build_query(['view' => $calendarView, 'anchor' => $anchor->format('Y-m-d'), 'edit' => (int) $schedule['id']]) ?>"><i class="bi bi-pencil"></i><span class="visually-hidden">Edit</span></a>
                        <a class="btn btn-sm btn-outline-secondary" href="admin/jadwal/index.php?<?= http_build_query(['view' => $calendarView, 'anchor' => $anchor->format('Y-m-d'), 'detail' => (int) $schedule['id']]) ?>#schedule-detail"><i class="bi bi-eye"></i><span class="visually-hidden">Detail</span></a>
                        <button class="btn btn-sm btn-outline-danger schedule-delete" type="button" data-id="<?= (int) $schedule['id'] ?>" data-title="<?= e($schedule['title']) ?>"><i class="bi bi-trash"></i><span class="visually-hidden">Hapus</span></button>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php foreach (array_merge($calendarSessions, $legacySessions) as $session): ?>
                <?php if ($statusFilter !== '' && $session['status'] !== $statusFilter) { continue; } ?>
                <tr class="table-light">
                    <td><strong><?= e($session['nama_sesi']) ?></strong><div class="small text-secondary">Sesi <?= $session['event_schedule_id'] ? 'terkait jadwal' : 'lama / belum tertaut' ?></div></td>
                    <td><?= e(schedule_format_date((string) $session['tanggal'], (string) $settings['timezone'])) ?></td>
                    <td><?= e(schedule_format_time((string) $session['waktu_mulai'])) ?>–<?= e(schedule_format_time((string) $session['waktu_selesai'])) ?> WIB</td>
                    <td><?= e($session['nama_event']) ?><div class="small text-secondary"><?= e($session['location_name'] ?: 'Lokasi belum ditentukan') ?></div></td>
                    <td><span class="badge text-bg-secondary"><?= e(ucfirst($session['status'])) ?></span></td>
                    <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="admin/jadwal/sesi.php?session_id=<?= (int) $session['id'] ?>"><i class="bi bi-pencil"></i> Kelola</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($conflictPairs): ?>
<div class="alert alert-danger">
    <strong><i class="bi bi-exclamation-triangle me-1"></i> Peringatan bentrok jadwal (<?= count($conflictPairs) ?>)</strong>
    <ul class="mb-0 mt-2">
        <?php foreach (array_slice($conflictPairs, 0, 8) as $pair): ?>
            <li><?= e($pair['first']['nama_sesi']) ?> ↔ <?= e($pair['second']['nama_sesi']) ?> — <?= e(schedule_format_date((string) $pair['first']['tanggal'], (string) $settings['timezone'])) ?>, <?= e(schedule_format_time((string) $pair['first']['waktu_mulai'])) ?>–<?= e(schedule_format_time((string) $pair['first']['waktu_selesai'])) ?>, <?= e(implode(', ', $pair['reasons'])) ?>.</li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<div class="modal fade" id="deleteScheduleModal" tabindex="-1" aria-labelledby="deleteScheduleTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5" id="deleteScheduleTitle">Hapus jadwal?</h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
        <div class="modal-body">Jadwal <strong id="deleteScheduleName"></strong> akan dihapus. Sesi dan riwayat kehadiran tidak akan dihapus, tetapi sesi menjadi data tanpa jadwal induk.</div>
        <div class="modal-footer">
            <button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Batal</button>
            <form method="post" id="deleteScheduleForm"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" id="deleteScheduleId"><button class="btn btn-danger" type="submit">Ya, hapus jadwal</button></form>
        </div>
    </div></div>
</div>
<script>
document.querySelectorAll('.schedule-delete').forEach(function (button) {
    button.addEventListener('click', function () {
        document.getElementById('deleteScheduleId').value = button.dataset.id;
        document.getElementById('deleteScheduleName').textContent = button.dataset.title;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('deleteScheduleModal')).show();
    });
});
</script>
<?php
$content = ob_get_clean();
render_admin_shell('Jadwal & Sesi', $content);
