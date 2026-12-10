<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../models/schedule.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $sessionId = filter_input(INPUT_POST, 'session_id', FILTER_VALIDATE_INT);
    $scheduleId = filter_input(INPUT_POST, 'event_schedule_id', FILTER_VALIDATE_INT);
    $adminId = (int) $_SESSION['auth']['id'];

    try {
        $pdo = database();
        $settings = schedule_settings($pdo);

        if ($action === 'generate') {
            if (!$scheduleId || $scheduleId < 1) {
                throw new InvalidArgumentException('Pilih jadwal yang akan dibuatkan sesi.');
            }
            $pdo->beginTransaction();
            $scheduleStmt = $pdo->prepare(
                'SELECT sc.*, el.name AS location_name, el.is_active AS location_active
                 FROM event_schedules sc
                 LEFT JOIN event_locations el ON el.id = sc.location_id
                 WHERE sc.id = :id
                 FOR UPDATE'
            );
            $scheduleStmt->execute(['id' => $scheduleId]);
            $schedule = $scheduleStmt->fetch();
            if (!$schedule || !$schedule['event_id'] || $schedule['status'] === 'cancelled') {
                throw new InvalidArgumentException('Generator memerlukan jadwal aktif yang terhubung dengan satu lomba.');
            }
            if ($schedule['location_id'] && !$schedule['location_active']) {
                throw new InvalidArgumentException('Lokasi jadwal sudah dinonaktifkan. Pilih lokasi aktif sebelum membuat sesi.');
            }
            schedule_lock_date($pdo, (string) $schedule['schedule_date']);

            $slots = $pdo->query(
                'SELECT id, label, start_time, end_time
                 FROM schedule_time_slots
                 WHERE is_active = 1 AND is_break = 0
                 ORDER BY sort_order, id'
            )->fetchAll();
            if (!$slots) {
                throw new InvalidArgumentException('Tidak ada template sesi aktif untuk dibuat.');
            }
            $existingStmt = $pdo->prepare(
                'SELECT template_id FROM event_sessions WHERE event_schedule_id = :schedule_id'
            );
            $existingStmt->execute(['schedule_id' => $scheduleId]);
            $existingTemplateIds = array_fill_keys(
                array_map('intval', array_filter(array_column($existingStmt->fetchAll(), 'template_id'))),
                true
            );
            $insert = $pdo->prepare(
                'INSERT INTO event_sessions
                 (event_id, event_schedule_id, template_id, session_code, nama_sesi, tanggal,
                  waktu_mulai, waktu_selesai, lokasi, location_id, status)
                 VALUES
                 (:event_id, :schedule_id, :template_id, :session_code, :name, :date,
                  :start_time, :end_time, :location_name, :location_id, \'draft\')'
            );
            $created = 0;
            $skipped = 0;
            foreach ($slots as $slot) {
                $templateId = (int) $slot['id'];
                if (isset($existingTemplateIds[$templateId])) {
                    continue;
                }
                try {
                    schedule_validate_window(
                        (string) $schedule['schedule_date'],
                        (string) $slot['start_time'],
                        (string) $slot['end_time'],
                        $settings,
                        $schedule
                    );
                } catch (InvalidArgumentException $exception) {
                    $skipped++;
                    continue;
                }
                $conflicts = schedule_find_schedule_conflicts($pdo, [
                    'date' => $schedule['schedule_date'],
                    'start_time' => $slot['start_time'],
                    'end_time' => $slot['end_time'],
                    'location_id' => $schedule['location_id'],
                    'location_name' => $schedule['location_name'] ?? '',
                    'exclude_schedule_id' => $scheduleId,
                ]);
                if ($conflicts) {
                    throw new InvalidArgumentException(schedule_conflict_message($conflicts, (string) $settings['timezone']));
                }

                $insert->execute([
                    'event_id' => (int) $schedule['event_id'],
                    'schedule_id' => $scheduleId,
                    'template_id' => $templateId,
                    'session_code' => schedule_new_session_code((string) $schedule['schedule_date']),
                    'name' => mb_substr((string) $slot['label'] . ' - ' . (string) $schedule['title'], 0, 150, 'UTF-8'),
                    'date' => $schedule['schedule_date'],
                    'start_time' => $slot['start_time'],
                    'end_time' => $slot['end_time'],
                    'location_name' => $schedule['location_name'],
                    'location_id' => $schedule['location_id'],
                ]);
                $created++;
            }
            if ($created === 0 && $skipped > 0 && !$existingTemplateIds) {
                throw new InvalidArgumentException('Tidak ada slot template yang sepenuhnya berada dalam rentang jadwal.');
            }
            $pdo->commit();
            $message = $created > 0
                ? $created . ' sesi draft dibuat. Generator tidak membuat daftar pertandingan atau pendaftaran peserta/tim.'
                : 'Tidak ada sesi baru karena semua slot aktif yang sesuai jadwal sudah dibuat sebelumnya.';
            if ($skipped) {
                $message .= ' ' . $skipped . ' slot dilewati karena berada di luar rentang jadwal.';
            }
            if (!$schedule['location_id']) {
                $message .= ' Lokasi belum ditentukan; pilih lokasi sebelum memublikasikan sesi.';
            }
            $_SESSION['flash_success'] = $message;
        } elseif ($action === 'delete') {
            if (!$sessionId || $sessionId < 1) {
                throw new InvalidArgumentException('ID sesi tidak valid.');
            }
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT id FROM event_sessions WHERE id = :id FOR UPDATE');
            $lock->execute(['id' => $sessionId]);
            if (!$lock->fetch()) {
                throw new InvalidArgumentException('Sesi tidak ditemukan.');
            }
            $delete = $pdo->prepare('DELETE FROM event_sessions WHERE id = :id');
            $delete->execute(['id' => $sessionId]);
            $pdo->commit();
            $_SESSION['flash_success'] = 'Sesi berhasil dihapus.';
        } elseif (in_array($action, ['create', 'update'], true)) {
            $eventInput = trim((string) ($_POST['event_id'] ?? ''));
            $scheduleInput = trim((string) ($_POST['event_schedule_id'] ?? ''));
            $eventId = $eventInput === '' ? false : filter_var($eventInput, FILTER_VALIDATE_INT);
            $parentId = $scheduleInput === '' ? null : filter_var($scheduleInput, FILTER_VALIDATE_INT);
            $name = trim((string) ($_POST['nama_sesi'] ?? ''));
            $date = trim((string) ($_POST['tanggal'] ?? ''));
            $start = schedule_parse_time(trim((string) ($_POST['waktu_mulai'] ?? '')));
            $end = schedule_parse_time(trim((string) ($_POST['waktu_selesai'] ?? '')));
            $locationInput = trim((string) ($_POST['location_id'] ?? ''));
            $locationId = $locationInput === '' ? null : filter_var($locationInput, FILTER_VALIDATE_INT);
            $status = (string) ($_POST['status'] ?? '');
            if (!$eventId || $eventId < 1 || ($scheduleInput !== '' && (!$parentId || $parentId < 1))
                || ($locationInput !== '' && (!$locationId || $locationId < 1))
                || $name === '' || mb_strlen($name, 'UTF-8') > 150
                || !in_array($status, ['draft', 'scheduled', 'published', 'open', 'ongoing', 'closed', 'completed', 'cancelled'], true)
            ) {
                throw new InvalidArgumentException('Data sesi belum lengkap atau tidak valid.');
            }
            if ($action === 'create' && $parentId === null) {
                throw new InvalidArgumentException('Sesi baru harus terhubung dengan jadwal induk.');
            }

            $pdo->beginTransaction();
            $old = null;
            if ($action === 'update') {
                if (!$sessionId || $sessionId < 1) {
                    throw new InvalidArgumentException('ID sesi tidak valid.');
                }
                $oldStmt = $pdo->prepare('SELECT * FROM event_sessions WHERE id = :id FOR UPDATE');
                $oldStmt->execute(['id' => $sessionId]);
                $old = $oldStmt->fetch();
                if (!$old) {
                    throw new InvalidArgumentException('Sesi tidak ditemukan.');
                }
                if ($parentId === null && $old['event_schedule_id'] !== null) {
                    throw new InvalidArgumentException('Sesi yang sudah terhubung harus tetap memiliki jadwal induk.');
                }
                if ($parentId === null && $old['event_schedule_id'] === null) {
                    $sessionId = (int) $old['id'];
                }
            }

            $parent = null;
            if ($parentId !== null) {
                $parentStmt = $pdo->prepare('SELECT * FROM event_schedules WHERE id = :id FOR UPDATE');
                $parentStmt->execute(['id' => $parentId]);
                $parent = $parentStmt->fetch();
                if (!$parent || $parent['status'] === 'cancelled') {
                    throw new InvalidArgumentException('Jadwal induk tidak ditemukan atau sudah dibatalkan.');
                }
                if ($parent['event_id'] !== null && (int) $parent['event_id'] !== (int) $eventId) {
                    throw new InvalidArgumentException('Sesi harus menggunakan kategori lomba dari jadwal induk.');
                }
            }
            if ($parentId === null && (!$old || $old['event_schedule_id'] !== null)) {
                throw new InvalidArgumentException('Sesi baru harus terhubung dengan jadwal induk.');
            }

            $eventStmt = $pdo->prepare('SELECT id FROM events WHERE id = :id');
            $eventStmt->execute(['id' => $eventId]);
            if (!$eventStmt->fetchColumn()) {
                throw new InvalidArgumentException('Lomba tidak ditemukan.');
            }
            schedule_validate_window(
                $date,
                $start,
                $end,
                $settings,
                $parent
            );
            if ($parent && in_array($status, ['published', 'open', 'ongoing'], true)
                && !in_array($parent['status'], ['published', 'ongoing'], true)
            ) {
                throw new InvalidArgumentException('Jadwal induk harus berstatus published atau ongoing sebelum sesi dapat dibuka untuk peserta/absensi.');
            }
            if ($parent && $status === 'completed' && !in_array($parent['status'], ['published', 'ongoing', 'completed'], true)) {
                throw new InvalidArgumentException('Jadwal induk harus dipublikasikan sebelum sesi dapat dinyatakan selesai.');
            }

            if ($parent && $parent['location_id'] && !$locationId) {
                $locationId = (int) $parent['location_id'];
            }
            if ($status !== 'draft' && $status !== 'cancelled' && $locationId === null) {
                throw new InvalidArgumentException('Tentukan lokasi sebelum memublikasikan atau membuka sesi.');
            }
            $locationName = null;
            if ($locationId !== null) {
                $locationStmt = $pdo->prepare('SELECT name, is_active FROM event_locations WHERE id = :id');
                $locationStmt->execute(['id' => $locationId]);
                $location = $locationStmt->fetch();
                $sameLocation = $old && (int) ($old['location_id'] ?? 0) === $locationId;
                if (!$location || (!$location['is_active'] && !$sameLocation)) {
                    throw new InvalidArgumentException('Lokasi tidak ditemukan atau sudah dinonaktifkan.');
                }
                $locationName = (string) $location['name'];
            }

            $datesToLock = array_values(array_unique(array_filter([
                $old['tanggal'] ?? null,
                $date,
            ], static fn($value): bool => is_string($value) && $value !== '')));
            sort($datesToLock);
            foreach ($datesToLock as $dateToLock) {
                schedule_lock_date($pdo, $dateToLock);
            }
            $resources = $old ? schedule_session_resources($pdo, (int) $old['id']) : [
                'participant_ids' => [],
                'team_ids' => [],
            ];
            if ($status !== 'cancelled') {
                $conflicts = schedule_find_session_conflicts($pdo, [
                    'date' => $date,
                    'start_time' => $start,
                    'end_time' => $end,
                    'location_id' => $locationId,
                    'location_name' => $locationName,
                    'participant_ids' => $resources['participant_ids'],
                    'team_ids' => $resources['team_ids'],
                    'exclude_session_id' => $old ? (int) $old['id'] : null,
                ]);
                $scheduleConflicts = schedule_find_parent_schedule_conflicts($pdo, [
                    'date' => $date,
                    'start_time' => $start,
                    'end_time' => $end,
                    'location_id' => $locationId,
                    'location_name' => $locationName,
                    'exclude_schedule_id' => $parentId,
                ]);
                $conflicts = array_merge($conflicts, $scheduleConflicts);
                if ($conflicts) {
                    throw new InvalidArgumentException(schedule_conflict_message($conflicts, (string) $settings['timezone']));
                }
            }

            if ($action === 'create') {
                $insert = $pdo->prepare(
                    'INSERT INTO event_sessions
                     (event_id, event_schedule_id, session_code, nama_sesi, tanggal, waktu_mulai,
                      waktu_selesai, lokasi, location_id, status)
                     VALUES
                     (:event_id, :schedule_id, :code, :name, :date, :start_time,
                      :end_time, :location_name, :location_id, :status)'
                );
                $insert->execute([
                    'event_id' => (int) $eventId,
                    'schedule_id' => $parentId,
                    'code' => schedule_new_session_code($date),
                    'name' => $name,
                    'date' => $date,
                    'start_time' => $start,
                    'end_time' => $end,
                    'location_name' => $locationName,
                    'location_id' => $locationId,
                    'status' => $status,
                ]);
                $_SESSION['flash_success'] = 'Sesi berhasil ditambahkan.';
            } else {
                $update = $pdo->prepare(
                    'UPDATE event_sessions
                     SET event_id = :event_id, event_schedule_id = :schedule_id,
                         nama_sesi = :name, tanggal = :date, waktu_mulai = :start_time,
                         waktu_selesai = :end_time, lokasi = :location_name,
                         location_id = :location_id, status = :status
                     WHERE id = :id'
                );
                $update->execute([
                    'event_id' => (int) $eventId,
                    'schedule_id' => $parentId,
                    'name' => $name,
                    'date' => $date,
                    'start_time' => $start,
                    'end_time' => $end,
                    'location_name' => $locationName,
                    'location_id' => $locationId,
                    'status' => $status,
                    'id' => (int) $old['id'],
                ]);
                $changes = [];
                if ($old['tanggal'] !== $date) {
                    $changes[] = 'tanggal ' . schedule_format_date((string) $old['tanggal'], (string) $settings['timezone']) .
                        ' → ' . schedule_format_date($date, (string) $settings['timezone']);
                }
                if ($old['waktu_mulai'] !== $start || $old['waktu_selesai'] !== $end) {
                    $changes[] = 'waktu ' . schedule_format_time((string) $old['waktu_mulai']) . '–' .
                        schedule_format_time((string) $old['waktu_selesai']) . ' → ' .
                        schedule_format_time($start) . '–' . schedule_format_time($end);
                }
                if ((int) ($old['location_id'] ?? 0) !== (int) ($locationId ?? 0)) {
                    $changes[] = 'lokasi diperbarui';
                }
                if ($old['status'] !== $status) {
                    $changes[] = 'status ' . $old['status'] . ' → ' . $status;
                }
                if ($changes) {
                    schedule_record_change($pdo, $parentId, (int) $old['id'], $adminId, implode('; ', $changes) . '.');
                }
                $_SESSION['flash_success'] = 'Sesi berhasil diperbarui.';
            }
            $pdo->commit();
        } elseif (in_array($action, ['assign_participant', 'assign_team'], true)) {
            if (!$sessionId || $sessionId < 1) {
                throw new InvalidArgumentException('Pilih sesi terlebih dahulu.');
            }
            $pdo->beginTransaction();
            $sessionStmt = $pdo->prepare(
                'SELECT es.*, e.jenis_pendaftaran, e.min_anggota, e.max_anggota,
                        sc.status AS schedule_status
                 FROM event_sessions es
                 JOIN events e ON e.id = es.event_id
                 LEFT JOIN event_schedules sc ON sc.id = es.event_schedule_id
                 WHERE es.id = :id
                 FOR UPDATE'
            );
            $sessionStmt->execute(['id' => $sessionId]);
            $session = $sessionStmt->fetch();
            if (!$session || $session['status'] === 'cancelled'
                || $session['schedule_status'] === 'cancelled'
            ) {
                throw new InvalidArgumentException('Sesi tidak ditemukan atau sudah dibatalkan.');
            }
            schedule_lock_date($pdo, (string) $session['tanggal']);
            $resources = schedule_session_resources($pdo, $sessionId);

            if ($action === 'assign_participant') {
                if ($session['jenis_pendaftaran'] !== 'individual') {
                    throw new InvalidArgumentException('Sesi ini hanya menerima pendaftaran peserta individu.');
                }
                $participantId = filter_input(INPUT_POST, 'participant_id', FILTER_VALIDATE_INT);
                if (!$participantId || $participantId < 1) {
                    throw new InvalidArgumentException('Peserta tidak valid.');
                }
                $registration = $pdo->prepare(
                    'SELECT id FROM event_registrations
                     WHERE participant_id = :participant_id AND event_id = :event_id AND status = \'approved\'
                     FOR UPDATE'
                );
                $registration->execute([
                    'participant_id' => $participantId,
                    'event_id' => (int) $session['event_id'],
                ]);
                $registrationId = $registration->fetchColumn();
                if (!$registrationId) {
                    throw new InvalidArgumentException('Peserta harus memiliki pendaftaran lomba yang disetujui Admin.');
                }
                $resources['participant_ids'][] = (int) $participantId;
                $conflicts = schedule_find_session_conflicts($pdo, [
                    'date' => $session['tanggal'],
                    'start_time' => $session['waktu_mulai'],
                    'end_time' => $session['waktu_selesai'],
                    'location_id' => $session['location_id'],
                    'location_name' => $session['lokasi'] ?? '',
                    'participant_ids' => $resources['participant_ids'],
                    'team_ids' => $resources['team_ids'],
                    'exclude_session_id' => $sessionId,
                ]);
                if ($conflicts) {
                    throw new InvalidArgumentException(schedule_conflict_message($conflicts, (string) $settings['timezone']));
                }
                $insert = $pdo->prepare(
                    'INSERT INTO event_session_participants
                     (session_id, event_id, participant_id, registration_id, assigned_by)
                     VALUES (:session_id, :event_id, :participant_id, :registration_id, :admin_id)'
                );
                $insert->execute([
                    'session_id' => $sessionId,
                    'event_id' => (int) $session['event_id'],
                    'participant_id' => $participantId,
                    'registration_id' => (int) $registrationId,
                    'admin_id' => $adminId,
                ]);
            } else {
                if ($session['jenis_pendaftaran'] !== 'team') {
                    throw new InvalidArgumentException('Sesi ini hanya menerima tim beregu.');
                }
                $teamId = filter_input(INPUT_POST, 'team_id', FILTER_VALIDATE_INT);
                if (!$teamId || $teamId < 1) {
                    throw new InvalidArgumentException('Tim tidak valid.');
                }
                $teamStmt = $pdo->prepare(
                    'SELECT t.id, COUNT(tm.participant_id) AS member_count,
                            SUM(CASE WHEN er.status = \'approved\' THEN 1 ELSE 0 END) AS approved_count
                     FROM teams t
                     JOIN team_members tm ON tm.team_id = t.id AND tm.event_id = t.event_id
                     LEFT JOIN event_registrations er
                       ON er.team_id = t.id AND er.event_id = t.event_id AND er.participant_id = tm.participant_id
                     WHERE t.id = :team_id AND t.event_id = :event_id
                     GROUP BY t.id'
                );
                $teamStmt->execute([
                    'team_id' => $teamId,
                    'event_id' => (int) $session['event_id'],
                ]);
                $team = $teamStmt->fetch();
                if (!$team || (int) $team['member_count'] < (int) $session['min_anggota']
                    || (int) $team['member_count'] > (int) $session['max_anggota']
                    || (int) $team['member_count'] !== (int) $team['approved_count']
                ) {
                    throw new InvalidArgumentException('Semua anggota tim harus terdaftar dan disetujui, serta jumlahnya harus sesuai batas lomba.');
                }
                $memberStmt = $pdo->prepare(
                    'SELECT participant_id FROM team_members WHERE team_id = :team_id'
                );
                $memberStmt->execute(['team_id' => $teamId]);
                $resources['participant_ids'] = array_merge(
                    $resources['participant_ids'],
                    array_map('intval', array_column($memberStmt->fetchAll(), 'participant_id'))
                );
                $resources['team_ids'][] = (int) $teamId;
                $conflicts = schedule_find_session_conflicts($pdo, [
                    'date' => $session['tanggal'],
                    'start_time' => $session['waktu_mulai'],
                    'end_time' => $session['waktu_selesai'],
                    'location_id' => $session['location_id'],
                    'location_name' => $session['lokasi'] ?? '',
                    'participant_ids' => array_values(array_unique($resources['participant_ids'])),
                    'team_ids' => array_values(array_unique($resources['team_ids'])),
                    'exclude_session_id' => $sessionId,
                ]);
                if ($conflicts) {
                    throw new InvalidArgumentException(schedule_conflict_message($conflicts, (string) $settings['timezone']));
                }
                $insert = $pdo->prepare(
                    'INSERT INTO event_session_teams (session_id, event_id, team_id, assigned_by)
                     VALUES (:session_id, :event_id, :team_id, :admin_id)'
                );
                $insert->execute([
                    'session_id' => $sessionId,
                    'event_id' => (int) $session['event_id'],
                    'team_id' => $teamId,
                    'admin_id' => $adminId,
                ]);
            }
            $pdo->commit();
            $_SESSION['flash_success'] = 'Pendaftaran terverifikasi berhasil ditambahkan ke sesi.';
        } elseif (in_array($action, ['remove_participant', 'remove_team'], true)) {
            if (!$sessionId || $sessionId < 1) {
                throw new InvalidArgumentException('Pilih sesi terlebih dahulu.');
            }
            if ($action === 'remove_participant') {
                $participantId = filter_input(INPUT_POST, 'participant_id', FILTER_VALIDATE_INT);
                if (!$participantId || $participantId < 1) {
                    throw new InvalidArgumentException('Peserta tidak valid.');
                }
                $stmt = $pdo->prepare(
                    'DELETE FROM event_session_participants WHERE session_id = :session_id AND participant_id = :participant_id'
                );
                $stmt->execute(['session_id' => $sessionId, 'participant_id' => $participantId]);
            } else {
                $teamId = filter_input(INPUT_POST, 'team_id', FILTER_VALIDATE_INT);
                if (!$teamId || $teamId < 1) {
                    throw new InvalidArgumentException('Tim tidak valid.');
                }
                $stmt = $pdo->prepare(
                    'DELETE FROM event_session_teams WHERE session_id = :session_id AND team_id = :team_id'
                );
                $stmt->execute(['session_id' => $sessionId, 'team_id' => $teamId]);
            }
            $_SESSION['flash_success'] = 'Penugasan berhasil dihapus dari sesi.';
        } else {
            throw new InvalidArgumentException('Aksi sesi tidak dikenali.');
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
        log_exception('Event session update failed', $exception);
        $_SESSION['flash_error'] = 'Sesi atau penugasan tidak dapat disimpan. Periksa riwayat kehadiran, pendaftaran, dan bentrok jadwal.';
    } catch (Throwable $exception) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        log_exception('Event session update failed', $exception);
        $_SESSION['flash_error'] = 'Terjadi kesalahan saat mengelola sesi.';
    }

    $returnSession = filter_var($_POST['return_session_id'] ?? '', FILTER_VALIDATE_INT);
    $returnSchedule = filter_var($_POST['return_schedule_id'] ?? '', FILTER_VALIDATE_INT);
    if ($returnSession) {
        redirect('/admin/jadwal/sesi.php?session_id=' . (int) $returnSession);
    }
    if ($returnSchedule) {
        redirect('/admin/jadwal/sesi.php?schedule_id=' . (int) $returnSchedule);
    }
    redirect('/admin/jadwal/sesi.php');
}

$pdo = database();
$settings = schedule_settings($pdo);
$filterQuery = trim((string) ($_GET['q'] ?? ''));
$eventFilter = filter_input(INPUT_GET, 'event_id', FILTER_VALIDATE_INT) ?: null;
$locationFilter = filter_input(INPUT_GET, 'location_id', FILTER_VALIDATE_INT) ?: null;
$statusFilter = (string) ($_GET['status'] ?? '');
$dateFilter = trim((string) ($_GET['date'] ?? ''));
$page = max(1, filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1);
$perPage = 15;
$scheduleId = filter_input(INPUT_GET, 'schedule_id', FILTER_VALIDATE_INT) ?: null;
$requestedSessionId = filter_input(INPUT_GET, 'session_id', FILTER_VALIDATE_INT) ?: null;

$where = [];
$params = [];
if ($filterQuery !== '') {
    $where[] = '(es.nama_sesi LIKE :search_session OR es.session_code LIKE :search_code OR e.nama_event LIKE :search_event OR el.name LIKE :search_location)';
    $params['search_session'] = '%' . $filterQuery . '%';
    $params['search_code'] = '%' . $filterQuery . '%';
    $params['search_event'] = '%' . $filterQuery . '%';
    $params['search_location'] = '%' . $filterQuery . '%';
}
if ($eventFilter) {
    $where[] = 'es.event_id = :event_id';
    $params['event_id'] = $eventFilter;
}
if ($locationFilter) {
    $where[] = 'es.location_id = :location_id';
    $params['location_id'] = $locationFilter;
}
if ($statusFilter !== '' && in_array($statusFilter, ['draft','scheduled','published','open','ongoing','closed','completed','cancelled'], true)) {
    $where[] = 'es.status = :status';
    $params['status'] = $statusFilter;
}
if ($dateFilter !== '') {
    try {
        schedule_parse_date($dateFilter, (string) $settings['timezone']);
        $where[] = 'es.tanggal = :date';
        $params['date'] = $dateFilter;
    } catch (InvalidArgumentException $exception) {
        $dateFilter = '';
        $error = $exception->getMessage();
    }
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$countStmt = $pdo->prepare(
    'SELECT COUNT(*) FROM event_sessions es
     JOIN events e ON e.id = es.event_id
     LEFT JOIN event_locations el ON el.id = es.location_id' . $whereSql
);
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($total / $perPage));
$page = min($page, $totalPages);
$sessionStmt = $pdo->prepare(
    'SELECT es.*, e.nama_event, e.jenis_pendaftaran, el.name AS location_name,
            sc.title AS schedule_title, sc.status AS schedule_status
     FROM event_sessions es
     JOIN events e ON e.id = es.event_id
     LEFT JOIN event_locations el ON el.id = es.location_id
     LEFT JOIN event_schedules sc ON sc.id = es.event_schedule_id' . $whereSql . '
     ORDER BY es.tanggal DESC, es.waktu_mulai DESC, es.id DESC
     LIMIT :limit OFFSET :offset'
);
foreach ($params as $key => $value) {
    $sessionStmt->bindValue(':' . $key, $value);
}
$sessionStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$sessionStmt->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
$sessionStmt->execute();
$sessions = $sessionStmt->fetchAll();

$events = $pdo->query('SELECT id, nama_event, jenis_pendaftaran FROM events ORDER BY nama_event')->fetchAll();
$locations = $pdo->query('SELECT id, name, is_active FROM event_locations ORDER BY is_active DESC, name')->fetchAll();
$schedules = $pdo->query(
    'SELECT id, event_id, location_id, title, schedule_date, start_time, end_time, status
     FROM event_schedules
     WHERE status <> \'cancelled\'
     ORDER BY schedule_date, start_time'
)->fetchAll();

$selectedSession = null;
$assignedParticipants = [];
$assignedTeams = [];
$participantOptions = [];
$teamOptions = [];
$editSession = null;
if ($requestedSessionId) {
    $selectedStmt = $pdo->prepare(
        'SELECT es.*, e.nama_event, e.jenis_pendaftaran, e.min_anggota, e.max_anggota,
                sc.title AS schedule_title, sc.status AS schedule_status
         FROM event_sessions es
         JOIN events e ON e.id = es.event_id
         LEFT JOIN event_schedules sc ON sc.id = es.event_schedule_id
         WHERE es.id = :id'
    );
    $selectedStmt->execute(['id' => $requestedSessionId]);
    $selectedSession = $selectedStmt->fetch() ?: null;
    $editSession = $selectedSession;
    if ($selectedSession) {
        $assignedStmt = $pdo->prepare(
            'SELECT esp.participant_id, p.nama, p.kode_peserta, p.kelas
             FROM event_session_participants esp
             JOIN participants p ON p.id = esp.participant_id
             WHERE esp.session_id = :session_id
             ORDER BY p.nama'
        );
        $assignedStmt->execute(['session_id' => $requestedSessionId]);
        $assignedParticipants = $assignedStmt->fetchAll();
        $assignedTeamStmt = $pdo->prepare(
            'SELECT est.team_id, t.nama_tim, COUNT(tm.participant_id) AS member_count
             FROM event_session_teams est
             JOIN teams t ON t.id = est.team_id
             LEFT JOIN team_members tm ON tm.team_id = t.id
             WHERE est.session_id = :session_id
             GROUP BY est.team_id, t.nama_tim
             ORDER BY t.nama_tim'
        );
        $assignedTeamStmt->execute(['session_id' => $requestedSessionId]);
        $assignedTeams = $assignedTeamStmt->fetchAll();

        if ($selectedSession['jenis_pendaftaran'] === 'individual') {
            $options = $pdo->prepare(
                'SELECT er.participant_id, p.nama, p.kode_peserta, p.kelas
                 FROM event_registrations er
                 JOIN participants p ON p.id = er.participant_id
                 WHERE er.event_id = :event_id AND er.status = \'approved\'
                   AND NOT EXISTS (
                     SELECT 1 FROM event_session_participants assigned
                     WHERE assigned.session_id = :session_id AND assigned.participant_id = er.participant_id
                   )
                 ORDER BY p.nama'
            );
            $options->execute([
                'event_id' => (int) $selectedSession['event_id'],
                'session_id' => $requestedSessionId,
            ]);
            $participantOptions = $options->fetchAll();
        } else {
            $options = $pdo->prepare(
                'SELECT t.id, t.nama_tim, COUNT(tm.participant_id) AS member_count,
                        SUM(CASE WHEN er.status = \'approved\' THEN 1 ELSE 0 END) AS approved_count
                 FROM teams t
                 JOIN team_members tm ON tm.team_id = t.id AND tm.event_id = t.event_id
                 LEFT JOIN event_registrations er
                   ON er.team_id = t.id AND er.event_id = t.event_id AND er.participant_id = tm.participant_id
                 WHERE t.event_id = :event_id
                   AND NOT EXISTS (
                     SELECT 1 FROM event_session_teams assigned
                     WHERE assigned.session_id = :session_id AND assigned.team_id = t.id
                   )
                 GROUP BY t.id, t.nama_tim
                 HAVING member_count BETWEEN :min_members AND :max_members
                    AND approved_count = member_count
                 ORDER BY t.nama_tim'
            );
            $options->execute([
                'event_id' => (int) $selectedSession['event_id'],
                'session_id' => $requestedSessionId,
                'min_members' => (int) $selectedSession['min_anggota'],
                'max_members' => (int) $selectedSession['max_anggota'],
            ]);
            $teamOptions = $options->fetchAll();
        }
    }
}

if (!$editSession) {
    $defaultSchedule = null;
    if ($scheduleId) {
        foreach ($schedules as $candidate) {
            if ((int) $candidate['id'] === $scheduleId) {
                $defaultSchedule = $candidate;
                break;
            }
        }
    }
    $editSession = [
        'id' => '',
        'event_id' => $defaultSchedule['event_id'] ?? '',
        'event_schedule_id' => $defaultSchedule['id'] ?? '',
        'nama_sesi' => '',
        'tanggal' => $defaultSchedule['schedule_date'] ?? $settings['period_start_date'],
        'waktu_mulai' => $defaultSchedule['start_time'] ?? $settings['day_start_time'],
        'waktu_selesai' => $defaultSchedule['end_time'] ?? $settings['day_end_time'],
        'location_id' => $defaultSchedule['location_id'] ?? '',
        'status' => 'draft',
    ];
}

$error = $error ?? flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading">
    <div><h1>Manajemen Sesi</h1><p>Buat sesi manual, hasilkan draft dari template, lalu tautkan pendaftar yang sudah disetujui.</p></div>
    <a class="btn btn-outline-primary" href="admin/jadwal/index.php"><i class="bi bi-calendar-week me-1"></i> Kalender Jadwal</a>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="row g-3 mb-4">
    <div class="col-xl-5">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-semibold"><?= $editSession['id'] ? 'Edit Sesi' : 'Tambah Sesi Manual' ?></div>
            <div class="card-body">
                <form method="post" id="sessionForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="<?= $editSession['id'] ? 'update' : 'create' ?>">
                    <input type="hidden" name="session_id" value="<?= (int) ($editSession['id'] ?: 0) ?>">
                    <label class="form-label" for="sessionSchedule">Jadwal induk</label>
                    <select class="form-select mb-3" id="sessionSchedule" name="event_schedule_id" <?= !$editSession['id'] ? 'required' : '' ?>>
                        <option value="">Sesi lama tanpa jadwal induk (hanya untuk edit)</option>
                        <?php foreach ($schedules as $schedule): ?>
                            <option value="<?= (int) $schedule['id'] ?>"
                                data-date="<?= e($schedule['schedule_date']) ?>"
                                data-start="<?= e(substr($schedule['start_time'], 0, 5)) ?>"
                                data-end="<?= e(substr($schedule['end_time'], 0, 5)) ?>"
                                data-event="<?= (int) ($schedule['event_id'] ?? 0) ?>"
                                <?= (int) $editSession['event_schedule_id'] === (int) $schedule['id'] ? 'selected' : '' ?>>
                                <?= e(schedule_format_date((string) $schedule['schedule_date'], (string) $settings['timezone'])) ?> · <?= e($schedule['title']) ?> (<?= e($schedule['status']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="row g-3">
                        <div class="col-sm-6">
                            <label class="form-label" for="sessionEvent">Kategori lomba</label>
                            <select class="form-select" id="sessionEvent" name="event_id" required>
                                <option value="">Pilih lomba</option>
                                <?php foreach ($events as $event): ?><option value="<?= (int) $event['id'] ?>" <?= (int) $editSession['event_id'] === (int) $event['id'] ? 'selected' : '' ?>><?= e($event['nama_event']) ?> · <?= $event['jenis_pendaftaran'] === 'team' ? 'Beregu' : 'Individu' ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-6"><label class="form-label" for="sessionName">Nama sesi</label><input class="form-control" id="sessionName" name="nama_sesi" maxlength="150" value="<?= e($editSession['nama_sesi']) ?>" required></div>
                        <div class="col-sm-4"><label class="form-label" for="sessionDate">Tanggal</label><input class="form-control" id="sessionDate" name="tanggal" type="date" min="<?= e($settings['period_start_date']) ?>" max="<?= e($settings['period_end_date']) ?>" value="<?= e($editSession['tanggal']) ?>" required></div>
                        <div class="col-sm-4"><label class="form-label" for="sessionStart">Mulai</label><input class="form-control" id="sessionStart" name="waktu_mulai" type="time" min="<?= e(substr($settings['day_start_time'], 0, 5)) ?>" max="<?= e(substr($settings['day_end_time'], 0, 5)) ?>" value="<?= e(substr($editSession['waktu_mulai'], 0, 5)) ?>" required></div>
                        <div class="col-sm-4"><label class="form-label" for="sessionEnd">Selesai</label><input class="form-control" id="sessionEnd" name="waktu_selesai" type="time" min="<?= e(substr($settings['day_start_time'], 0, 5)) ?>" max="<?= e(substr($settings['day_end_time'], 0, 5)) ?>" value="<?= e(substr($editSession['waktu_selesai'], 0, 5)) ?>" required></div>
                        <div class="col-sm-6">
                            <label class="form-label" for="sessionLocation">Lokasi</label>
                            <select class="form-select" id="sessionLocation" name="location_id">
                                <option value="">Belum ditentukan (draft saja)</option>
                                <?php foreach ($locations as $location): ?>
                                    <option value="<?= (int) $location['id'] ?>" <?= (int) $editSession['location_id'] === (int) $location['id'] ? 'selected' : '' ?> <?= !$location['is_active'] && (int) $editSession['location_id'] !== (int) $location['id'] ? 'disabled' : '' ?>>
                                        <?= e($location['name']) ?><?= !$location['is_active'] ? ' (nonaktif)' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="sessionStatus">Status sesi</label>
                            <select class="form-select" id="sessionStatus" name="status" required>
                                <?php foreach (['draft','scheduled','published','open','ongoing','closed','completed','cancelled'] as $status): ?>
                                    <option value="<?= e($status) ?>" <?= $editSession['status'] === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-2 mt-3">
                        <button class="btn btn-primary" type="submit"><i class="bi bi-save me-1"></i> Simpan Sesi</button>
                        <?php if ($editSession['id']): ?><a class="btn btn-outline-secondary" href="admin/jadwal/sesi.php">Batal edit</a><?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
        <div class="card border-0 shadow-sm mt-3">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-magic me-1"></i> Generator sesi draft</div>
            <div class="card-body">
                <p class="small text-secondary">Generator memakai template aktif dan tidak membuat pertandingan atau penugasan peserta/tim.</p>
                <form method="post" class="row g-2 align-items-end">
                    <?= csrf_field() ?><input type="hidden" name="action" value="generate">
                    <div class="col-12"><label class="form-label" for="generateSchedule">Jadwal lomba</label><select class="form-select" id="generateSchedule" name="event_schedule_id" required><option value="">Pilih jadwal dengan satu lomba</option><?php foreach ($schedules as $schedule): ?><option value="<?= (int) $schedule['id'] ?>" <?= $scheduleId === (int) $schedule['id'] ? 'selected' : '' ?>><?= e(schedule_format_date((string) $schedule['schedule_date'], (string) $settings['timezone'])) ?> · <?= e($schedule['title']) ?></option><?php endforeach; ?></select></div>
                    <div class="col-12"><button class="btn btn-outline-primary" type="submit"><i class="bi bi-magic me-1"></i> Buat Sesi Draft</button></div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-xl-7">
        <form class="card border-0 shadow-sm p-3 mb-3" method="get">
            <div class="row g-2">
                <div class="col-md-6"><label class="visually-hidden" for="sessionSearch">Cari sesi</label><input class="form-control" id="sessionSearch" name="q" value="<?= e($filterQuery) ?>" placeholder="Nama sesi, kode, lomba, atau lokasi"></div>
                <div class="col-md-3"><label class="visually-hidden" for="sessionFilterEvent">Lomba</label><select class="form-select" id="sessionFilterEvent" name="event_id"><option value="">Semua lomba</option><?php foreach ($events as $event): ?><option value="<?= (int) $event['id'] ?>" <?= $eventFilter === (int) $event['id'] ? 'selected' : '' ?>><?= e($event['nama_event']) ?></option><?php endforeach; ?></select></div>
                <div class="col-md-3"><label class="visually-hidden" for="sessionFilterLocation">Lokasi</label><select class="form-select" id="sessionFilterLocation" name="location_id"><option value="">Semua lokasi</option><?php foreach ($locations as $location): ?><option value="<?= (int) $location['id'] ?>" <?= $locationFilter === (int) $location['id'] ? 'selected' : '' ?>><?= e($location['name']) ?></option><?php endforeach; ?></select></div>
                <div class="col-md-4"><label class="visually-hidden" for="sessionFilterDate">Tanggal</label><input class="form-control" id="sessionFilterDate" name="date" type="date" value="<?= e($dateFilter) ?>"></div>
                <div class="col-md-5"><label class="visually-hidden" for="sessionFilterStatus">Status</label><select class="form-select" id="sessionFilterStatus" name="status"><option value="">Semua status</option><?php foreach (['draft','scheduled','published','open','ongoing','closed','completed','cancelled'] as $status): ?><option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option><?php endforeach; ?></select></div>
                <div class="col-md-3 d-flex gap-2"><button class="btn btn-outline-primary flex-fill" type="submit"><i class="bi bi-search"></i> Cari</button><a class="btn btn-outline-secondary" href="admin/jadwal/sesi.php" aria-label="Reset filter"><i class="bi bi-x-lg"></i></a></div>
            </div>
        </form>

        <?php if ($selectedSession): ?>
        <section class="card border-0 shadow-sm mb-3" id="session-detail">
            <div class="card-header bg-white">
                <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
                    <div><strong><?= e($selectedSession['nama_sesi']) ?></strong><div class="small text-secondary"><?= e($selectedSession['nama_event']) ?> · <?= e(schedule_format_date((string) $selectedSession['tanggal'], (string) $settings['timezone'])) ?> · <?= e(schedule_format_time((string) $selectedSession['waktu_mulai'])) ?>–<?= e(schedule_format_time((string) $selectedSession['waktu_selesai'])) ?> WIB</div></div>
                    <span class="badge text-bg-secondary"><?= e(ucfirst($selectedSession['status'])) ?></span>
                </div>
                <div class="small text-secondary mt-1">Kode <?= e($selectedSession['session_code']) ?> · <?= e($selectedSession['location_id'] ? 'Lokasi: ' . ($selectedSession['lokasi'] ?: 'belum tersedia') : 'Lokasi belum ditetapkan') ?></div>
            </div>
            <div class="card-body">
                <h2 class="h6">Penugasan sesi</h2>
                <?php if ($selectedSession['jenis_pendaftaran'] === 'individual'): ?>
                    <?php if (!$assignedParticipants): ?><p class="small text-secondary">Belum ada peserta terjadwal.</p><?php endif; ?>
                    <?php foreach ($assignedParticipants as $assigned): ?>
                        <div class="schedule-assignment-row"><span><?= e($assigned['nama']) ?> <small class="text-secondary"><?= e($assigned['kelas']) ?> · <?= e($assigned['kode_peserta']) ?></small></span><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="remove_participant"><input type="hidden" name="session_id" value="<?= (int) $selectedSession['id'] ?>"><input type="hidden" name="participant_id" value="<?= (int) $assigned['participant_id'] ?>"><input type="hidden" name="return_session_id" value="<?= (int) $selectedSession['id'] ?>"><button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-person-dash"></i><span class="visually-hidden">Lepas peserta</span></button></form></div>
                    <?php endforeach; ?>
                    <?php if ($participantOptions): ?><form method="post" class="row g-2 mt-2"><?= csrf_field() ?><input type="hidden" name="action" value="assign_participant"><input type="hidden" name="session_id" value="<?= (int) $selectedSession['id'] ?>"><input type="hidden" name="return_session_id" value="<?= (int) $selectedSession['id'] ?>"><div class="col"><label class="visually-hidden" for="participantAssignment">Peserta yang disetujui</label><select class="form-select form-select-sm" id="participantAssignment" name="participant_id" required><option value="">Pilih peserta dengan pendaftaran disetujui</option><?php foreach ($participantOptions as $option): ?><option value="<?= (int) $option['participant_id'] ?>"><?= e($option['nama']) ?> · <?= e($option['kode_peserta']) ?></option><?php endforeach; ?></select></div><div class="col-auto"><button class="btn btn-sm btn-primary" type="submit">Tambahkan</button></div></form>
                    <?php else: ?><p class="small text-secondary mb-0">Tidak ada pendaftar individu disetujui yang belum terjadwal.</p><?php endif; ?>
                <?php else: ?>
                    <?php if (!$assignedTeams): ?><p class="small text-secondary">Belum ada tim terjadwal.</p><?php endif; ?>
                    <?php foreach ($assignedTeams as $assigned): ?>
                        <div class="schedule-assignment-row"><span><?= e($assigned['nama_tim']) ?> <small class="text-secondary"><?= (int) $assigned['member_count'] ?> anggota</small></span><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="remove_team"><input type="hidden" name="session_id" value="<?= (int) $selectedSession['id'] ?>"><input type="hidden" name="team_id" value="<?= (int) $assigned['team_id'] ?>"><input type="hidden" name="return_session_id" value="<?= (int) $selectedSession['id'] ?>"><button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-people"></i><span class="visually-hidden">Lepas tim</span></button></form></div>
                    <?php endforeach; ?>
                    <?php if ($teamOptions): ?><form method="post" class="row g-2 mt-2"><?= csrf_field() ?><input type="hidden" name="action" value="assign_team"><input type="hidden" name="session_id" value="<?= (int) $selectedSession['id'] ?>"><input type="hidden" name="return_session_id" value="<?= (int) $selectedSession['id'] ?>"><div class="col"><label class="visually-hidden" for="teamAssignment">Tim yang disetujui</label><select class="form-select form-select-sm" id="teamAssignment" name="team_id" required><option value="">Pilih tim lengkap dengan pendaftaran disetujui</option><?php foreach ($teamOptions as $option): ?><option value="<?= (int) $option['id'] ?>"><?= e($option['nama_tim']) ?> · <?= (int) $option['member_count'] ?> anggota</option><?php endforeach; ?></select></div><div class="col-auto"><button class="btn btn-sm btn-primary" type="submit">Tambahkan</button></div></form>
                    <?php else: ?><p class="small text-secondary mb-0">Tidak ada tim lengkap dengan seluruh pendaftaran disetujui.</p><?php endif; ?>
                <?php endif; ?>
                <h2 class="h6 mt-4">Perubahan sesi</h2>
                <?php
                $sessionChanges = $pdo->prepare(
                    'SELECT summary, created_at, admin_id FROM schedule_change_logs
                     WHERE event_session_id = :session_id ORDER BY created_at DESC LIMIT 5'
                );
                $sessionChanges->execute(['session_id' => (int) $selectedSession['id']]);
                $changeRows = $sessionChanges->fetchAll();
                ?>
                <?php if (!$changeRows): ?><p class="small text-secondary">Belum ada perubahan yang tercatat.</p><?php endif; ?>
                <?php foreach ($changeRows as $change): ?><div class="schedule-change-entry"><strong><?= e($change['summary']) ?></strong><small><?= e(date('d/m/Y H:i', strtotime($change['created_at']))) ?> WIB · Admin #<?= (int) ($change['admin_id'] ?? 0) ?></small></div><?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <div class="table-card">
            <div class="table-card-header"><strong>Daftar sesi</strong><span class="text-secondary small"><?= $total ?> sesi</span></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Sesi / Kode</th><th>Lomba / Jadwal</th><th>Tanggal &amp; Waktu</th><th>Lokasi</th><th>Status</th><th class="text-end">Aksi</th></tr></thead>
                    <tbody>
                    <?php if (!$sessions): ?><tr><td colspan="6" class="text-center py-4 text-secondary">Belum ada sesi pada filter ini.</td></tr><?php endif; ?>
                    <?php foreach ($sessions as $session): ?>
                        <tr>
                            <td><strong><?= e($session['nama_sesi']) ?></strong><div class="small text-secondary"><?= e($session['session_code']) ?></div></td>
                            <td><?= e($session['nama_event']) ?><div class="small text-secondary"><?= e($session['schedule_title'] ?: 'Sesi lama / belum tertaut') ?></div></td>
                            <td class="small"><?= e(schedule_format_date((string) $session['tanggal'], (string) $settings['timezone'])) ?><div><?= e(schedule_format_time((string) $session['waktu_mulai'])) ?>–<?= e(schedule_format_time((string) $session['waktu_selesai'])) ?> WIB</div></td>
                            <td><?= e($session['location_name'] ?: 'Belum ditentukan') ?></td>
                            <td><span class="badge <?= $session['status'] === 'open' ? 'text-bg-success' : ($session['status'] === 'cancelled' ? 'text-bg-danger' : 'text-bg-secondary') ?>"><?= e(ucfirst($session['status'])) ?></span></td>
                            <td class="text-end text-nowrap">
                                <a class="btn btn-sm btn-outline-secondary" href="admin/jadwal/sesi.php?session_id=<?= (int) $session['id'] ?>"><i class="bi bi-people"></i><span class="visually-hidden">Penugasan</span></a>
                                <a class="btn btn-sm btn-outline-primary" href="admin/jadwal/sesi.php?session_id=<?= (int) $session['id'] ?>#sessionForm"><i class="bi bi-pencil"></i><span class="visually-hidden">Edit</span></a>
                                <button class="btn btn-sm btn-outline-danger session-delete" type="button" data-id="<?= (int) $session['id'] ?>" data-name="<?= e($session['nama_sesi']) ?>"><i class="bi bi-trash"></i><span class="visually-hidden">Hapus</span></button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php if ($totalPages > 1): ?><nav class="mt-3"><ul class="pagination justify-content-end"><?php for ($p = 1; $p <= $totalPages; $p++): ?><li class="page-item <?= $p === $page ? 'active' : '' ?>"><a class="page-link" href="admin/jadwal/sesi.php?<?= http_build_query(['q' => $filterQuery, 'event_id' => $eventFilter, 'location_id' => $locationFilter, 'date' => $dateFilter, 'status' => $statusFilter, 'page' => $p]) ?>"><?= $p ?></a></li><?php endfor; ?></ul></nav><?php endif; ?>
    </div>
</div>
<div class="modal fade" id="deleteSessionModal" tabindex="-1" aria-labelledby="deleteSessionTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5" id="deleteSessionTitle">Hapus sesi?</h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
        <div class="modal-body">Sesi <strong id="deleteSessionName"></strong> akan dihapus. Sesi yang mempunyai riwayat kehadiran tidak dapat dihapus.</div>
        <div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Batal</button><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="session_id" id="deleteSessionId"><button class="btn btn-danger" type="submit">Ya, hapus sesi</button></form></div>
    </div></div>
</div>
<script>
var scheduleSelect = document.getElementById('sessionSchedule');
scheduleSelect.addEventListener('change', function () {
    var option = scheduleSelect.options[scheduleSelect.selectedIndex];
    if (!option.value) {
        return;
    }
    document.getElementById('sessionDate').value = option.dataset.date;
    document.getElementById('sessionStart').value = option.dataset.start;
    document.getElementById('sessionEnd').value = option.dataset.end;
    if (option.dataset.event && option.dataset.event !== '0') {
        document.getElementById('sessionEvent').value = option.dataset.event;
    }
});
document.querySelectorAll('.session-delete').forEach(function (button) {
    button.addEventListener('click', function () {
        document.getElementById('deleteSessionId').value = button.dataset.id;
        document.getElementById('deleteSessionName').textContent = button.dataset.name;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('deleteSessionModal')).show();
    });
});
</script>
<?php
$content = ob_get_clean();
render_admin_shell('Manajemen Sesi', $content);
