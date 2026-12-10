<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

require_admin();
$adminId = (int) $_SESSION['auth']['id'];

$eventId = filter_input(INPUT_POST, 'event_id', FILTER_VALIDATE_INT)
    ?: filter_input(INPUT_GET, 'event_id', FILTER_VALIDATE_INT)
    ?: null;
$sessionId = filter_input(INPUT_POST, 'event_session_id', FILTER_VALIDATE_INT)
    ?: filter_input(INPUT_GET, 'session_id', FILTER_VALIDATE_INT)
    ?: null;
$lookupParticipant = null;
$lookupError = null;

$events = database()->query(
    'SELECT id, nama_event FROM events ORDER BY nama_event'
)->fetchAll();

$sessions = [];
if ($eventId) {
    $sessionStmt = database()->prepare(
        'SELECT id, nama_sesi, tanggal, waktu_mulai, waktu_selesai, status
         FROM event_sessions
         WHERE event_id = :event_id
         ORDER BY tanggal DESC, waktu_mulai DESC'
    );
    $sessionStmt->execute(['event_id' => $eventId]);
    $sessions = $sessionStmt->fetchAll();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if (!$eventId || !$sessionId) {
            throw new InvalidArgumentException('Pilih lomba dan sesi terlebih dahulu.');
        }

        $sessionStmt = database()->prepare(
            'SELECT es.*, e.nama_event, e.id AS event_id, sc.status AS schedule_status
             FROM event_sessions es
             JOIN events e ON e.id = es.event_id
             LEFT JOIN event_schedules sc ON sc.id = es.event_schedule_id
             WHERE es.id = :session_id AND es.event_id = :event_id
             LIMIT 1'
        );
        $sessionStmt->execute([
            'session_id' => $sessionId,
            'event_id' => $eventId,
        ]);
        $session = $sessionStmt->fetch();
        if (!$session) {
            throw new InvalidArgumentException('Sesi lomba tidak ditemukan.');
        }
        if ($session['status'] !== 'open') {
            throw new InvalidArgumentException('Absensi hanya dapat dikonfirmasi pada sesi berstatus open.');
        }
        if ($session['event_schedule_id'] !== null
            && !in_array($session['schedule_status'], ['published', 'ongoing'], true)
        ) {
            throw new InvalidArgumentException('Absensi tidak dapat dilakukan sebelum jadwal induk dipublikasikan atau setelah jadwal selesai/dibatalkan.');
        }

        if ($action === 'lookup') {
            $method = (string) ($_POST['metode'] ?? '');
            $identity = trim((string) ($_POST['identity'] ?? ''));
            if (!in_array($method, ['RFID', 'kode'], true) || $identity === '') {
                throw new InvalidArgumentException('Pilih metode dan masukkan identitas peserta.');
            }

            $column = $method === 'RFID' ? 'rfid_uid' : 'kode_peserta';
            $activeRfid = $method === 'RFID' ? " AND rfid_status = 'active'" : '';
            $lookup = database()->prepare(
                'SELECT id, kode_peserta, nama, nis, kelas, rfid_uid, rfid_status
                 FROM participants
                 WHERE ' . $column . ' = :identity' . $activeRfid . '
                 LIMIT 1'
            );
            $lookup->execute(['identity' => $identity]);
            $lookupParticipant = $lookup->fetch();
            if (!$lookupParticipant) {
                throw new InvalidArgumentException(
                    $method === 'RFID'
                        ? 'UID RFID tidak terdaftar atau kartunya nonaktif.'
                        : 'Kode peserta tidak terdaftar.'
                );
            }

            $registration = database()->prepare(
                'SELECT id, status
                 FROM event_registrations
                 WHERE participant_id = :participant_id
                   AND event_id = :event_id
                 LIMIT 1'
            );
            $registration->execute([
                'participant_id' => (int) $lookupParticipant['id'],
                'event_id' => $eventId,
            ]);
            $registration = $registration->fetch();
            if (!$registration) {
                throw new InvalidArgumentException('Peserta tidak terdaftar pada lomba terkait.');
            }
            if ($registration['status'] !== 'approved') {
                throw new InvalidArgumentException('Pendaftaran peserta belum disetujui untuk lomba terkait.');
            }

            $duplicate = database()->prepare(
                'SELECT id FROM attendance_logs
                 WHERE participant_id = :participant_id
                   AND event_session_id = :session_id
                 LIMIT 1'
            );
            $duplicate->execute([
                'participant_id' => (int) $lookupParticipant['id'],
                'session_id' => $sessionId,
            ]);
            if ($duplicate->fetch()) {
                throw new InvalidArgumentException('Peserta sudah mempunyai kehadiran pada sesi ini.');
            }
        } elseif ($action === 'confirm') {
            $participantId = filter_input(INPUT_POST, 'participant_id', FILTER_VALIDATE_INT);
            $method = (string) ($_POST['metode'] ?? '');
            if (!$participantId || !in_array($method, ['RFID', 'kode'], true)) {
                throw new InvalidArgumentException('Data konfirmasi kehadiran tidak valid.');
            }

            $pdo = database();
            $pdo->beginTransaction();
            $registration = $pdo->prepare(
                'SELECT id FROM event_registrations
                 WHERE participant_id = :participant_id
                   AND event_id = :event_id
                   AND status = \'approved\'
                 LIMIT 1'
            );
            $registration->execute([
                'participant_id' => $participantId,
                'event_id' => $eventId,
            ]);
            if (!$registration->fetch()) {
                throw new InvalidArgumentException('Peserta tidak terdaftar atau belum disetujui pada lomba sesi ini.');
            }
            if ($method === 'RFID') {
                $activeCard = $pdo->prepare(
                    "SELECT id FROM participants
                     WHERE id = :participant_id AND rfid_uid IS NOT NULL AND rfid_status = 'active'
                     LIMIT 1 FOR UPDATE"
                );
                $activeCard->execute(['participant_id' => $participantId]);
                if (!$activeCard->fetch()) {
                    throw new InvalidArgumentException('Kartu RFID peserta sudah tidak aktif. Cari ulang dengan kartu aktif atau kode peserta.');
                }
            }
            $duplicate = $pdo->prepare(
                'SELECT id FROM attendance_logs
                 WHERE participant_id = :participant_id
                   AND event_session_id = :session_id
                 LIMIT 1'
            );
            $duplicate->execute([
                'participant_id' => $participantId,
                'session_id' => $sessionId,
            ]);
            if ($duplicate->fetch()) {
                throw new InvalidArgumentException('Peserta sudah mempunyai kehadiran pada sesi ini.');
            }
            $insert = $pdo->prepare(
                'INSERT INTO attendance_logs
                 (participant_id, event_session_id, metode, verified_by, status)
                 VALUES
                 (:participant_id, :session_id, :metode, :verified_by, \'valid\')'
            );
            $insert->execute([
                'participant_id' => $participantId,
                'session_id' => $sessionId,
                'metode' => $method,
                'verified_by' => $adminId,
            ]);
            $pdo->commit();
            $_SESSION['flash_success'] = 'Kehadiran peserta berhasil dikonfirmasi oleh Admin.';
            redirect('/admin/absensi/index.php?event_id=' . $eventId . '&session_id=' . $sessionId);
        } else {
            throw new InvalidArgumentException('Aksi absensi tidak dikenali.');
        }
    } catch (InvalidArgumentException $exception) {
        if (database()->inTransaction()) {
            database()->rollBack();
        }
        $lookupError = $exception->getMessage();
    } catch (PDOException $exception) {
        if (database()->inTransaction()) {
            database()->rollBack();
        }
        log_exception('Attendance verification failed', $exception);
        $lookupError = 'Kehadiran tidak dapat disimpan. Pastikan sesi open dan peserta belum hadir.';
    }
}

$selectedSession = null;
$sessionAttendances = [];
if ($eventId && $sessionId) {
    $selectedStmt = database()->prepare(
        'SELECT es.*, e.nama_event
         FROM event_sessions es
         JOIN events e ON e.id = es.event_id
         WHERE es.id = :session_id AND es.event_id = :event_id
         LIMIT 1'
    );
    $selectedStmt->execute(['session_id' => $sessionId, 'event_id' => $eventId]);
    $selectedSession = $selectedStmt->fetch();
    if ($selectedSession) {
        $attStmt = database()->prepare(
            'SELECT al.id, al.metode, al.status, al.attended_at,
                    p.nama, p.kelas, p.kode_peserta, a.nama AS verifier_name
             FROM attendance_logs al
             JOIN participants p ON p.id = al.participant_id
             JOIN admins a ON a.id = al.verified_by
             WHERE al.event_session_id = :session_id
             ORDER BY al.attended_at DESC'
        );
        $attStmt->execute(['session_id' => $sessionId]);
        $sessionAttendances = $attStmt->fetchAll();
    }
}
$selectedMethod = in_array((string) ($_POST['metode'] ?? $_GET['metode'] ?? 'kode'), ['kode', 'RFID'], true)
    ? (string) ($_POST['metode'] ?? $_GET['metode'] ?? 'kode')
    : 'kode';

$error = $lookupError ?: flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading"><div><h1>Verifikasi Kehadiran</h1><p>Verifikasi Admin menggunakan kode peserta atau UID RFID.</p></div></div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<div class="row g-3">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-semibold">Pilih Sesi</div>
            <div class="card-body">
                <form method="get">
                    <label class="form-label" for="event_id">Lomba</label>
                    <select class="form-select mb-3" id="event_id" name="event_id" required onchange="this.form.submit()">
                        <option value="">Pilih lomba</option>
                        <?php foreach ($events as $event): ?><option value="<?= (int) $event['id'] ?>" <?= $eventId === (int) $event['id'] ? 'selected' : '' ?>><?= e($event['nama_event']) ?></option><?php endforeach; ?>
                    </select>
                    <?php if ($eventId): ?>
                        <label class="form-label" for="session_id">Sesi</label>
                        <select class="form-select" id="session_id" name="session_id" required onchange="this.form.submit()">
                            <option value="">Pilih sesi</option>
                            <?php foreach ($sessions as $session): ?><option value="<?= (int) $session['id'] ?>" <?= $sessionId === (int) $session['id'] ? 'selected' : '' ?>><?= e($session['nama_sesi']) ?> - <?= e($session['tanggal']) ?> (<?= e($session['status']) ?>)</option><?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-8">
        <?php if ($selectedSession): ?>
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body">
                    <h2 class="h5 mb-1"><?= e($selectedSession['nama_sesi']) ?></h2>
                    <p class="text-secondary mb-0"><?= e($selectedSession['nama_event']) ?> | <?= e($selectedSession['tanggal']) ?> | <?= e(substr($selectedSession['waktu_mulai'], 0, 5)) ?>-<?= e(substr($selectedSession['waktu_selesai'], 0, 5)) ?> | Status <?= e($selectedSession['status']) ?></p>
                </div>
            </div>
        <?php endif; ?>
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-semibold">Cari Peserta</div>
            <div class="card-body">
                <?php if (!$eventId || !$sessionId): ?>
                    <div class="alert alert-info mb-0">Pilih lomba dan sesi terlebih dahulu.</div>
                <?php else: ?>
                    <form method="post" class="row g-3">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="lookup">
                        <input type="hidden" name="event_id" value="<?= (int) $eventId ?>">
                        <input type="hidden" name="event_session_id" value="<?= (int) $sessionId ?>">
                        <div class="col-md-3">
                            <label class="form-label" for="metode">Metode</label>
                            <select class="form-select" id="metode" name="metode" required>
                                <option value="kode" <?= $selectedMethod === 'kode' ? 'selected' : '' ?>>Kode Peserta</option>
                                <option value="RFID" <?= $selectedMethod === 'RFID' ? 'selected' : '' ?>>UID RFID</option>
                            </select>
                        </div>
                        <div class="col-md-7"><label class="form-label" for="identity">Kode atau UID</label><input class="form-control" id="identity" name="identity" maxlength="100" required autofocus></div>
                        <div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary w-100" type="submit">Cari</button></div>
                    </form>

                    <?php if ($lookupParticipant): ?>
                        <?php
                        require_once __DIR__ . '/../../models/attendance.php';
                        $lookupProgress = attendance_all_progress((int) $lookupParticipant['id'], 1);
                        ?>
                        <hr>
                        <div class="alert alert-success d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <strong><?= e($lookupParticipant['nama']) ?></strong>
                                <div class="small"><?= e($lookupParticipant['kelas']) ?> | <?= e($lookupParticipant['kode_peserta']) ?> | Progres ALL: <strong><?= e($lookupProgress['progress']) ?></strong></div>
                            </div>
                            <form method="post">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="confirm">
                                <input type="hidden" name="event_id" value="<?= (int) $eventId ?>">
                                <input type="hidden" name="event_session_id" value="<?= (int) $sessionId ?>">
                                <input type="hidden" name="participant_id" value="<?= (int) $lookupParticipant['id'] ?>">
                                <input type="hidden" name="metode" value="<?= e($selectedMethod) ?>">
                                <button class="btn btn-success" type="submit"><i class="bi bi-check-circle me-1"></i> Konfirmasi Hadir</button>
                            </form>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($selectedSession): ?>
            <div class="table-card mt-3">
                <div class="table-card-header"><strong>Daftar Hadir Sesi Ini</strong><span class="text-secondary small"><?= count($sessionAttendances) ?> peserta</span></div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead><tr><th>Peserta</th><th>Metode</th><th>Waktu Catat</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php if (!$sessionAttendances): ?><tr><td colspan="4" class="text-center py-4 text-secondary">Belum ada peserta hadir pada sesi ini.</td></tr><?php endif; ?>
                        <?php foreach ($sessionAttendances as $att): ?>
                            <tr>
                                <td><strong><?= e($att['nama']) ?></strong><div class="small text-secondary"><?= e($att['kelas']) ?> · <?= e($att['kode_peserta']) ?></div></td>
                                <td><span class="badge text-bg-light border"><?= e($att['metode']) ?></span></td>
                                <td class="small"><?= e(date('d-m-Y H:i', strtotime($att['attended_at']))) ?> WIB</td>
                                <td><span class="badge <?= $att['status'] === 'valid' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= $att['status'] === 'valid' ? 'Hadir (Valid)' : 'Tidak Valid' ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php
$content = ob_get_clean();
render_admin_shell('Verifikasi Kehadiran', $content);
