<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../models/attendance.php';

require_admin();
date_default_timezone_set('Asia/Jakarta');

$adminId = (int) $_SESSION['auth']['id'];
$pdo = database();

$eventId = filter_input(INPUT_POST, 'event_id', FILTER_VALIDATE_INT)
    ?: filter_input(INPUT_GET, 'event_id', FILTER_VALIDATE_INT)
    ?: null;
$sessionId = filter_input(INPUT_POST, 'event_session_id', FILTER_VALIDATE_INT)
    ?: filter_input(INPUT_GET, 'session_id', FILTER_VALIDATE_INT)
    ?: null;
$kelasFilter = trim((string) ($_GET['kelas'] ?? ''));
$dateFilter = trim((string) ($_GET['tanggal'] ?? ''));

$events = $pdo->query('SELECT id, nama_event FROM events ORDER BY nama_event')->fetchAll();

$sessions = [];
if ($eventId) {
    $sessionStmt = $pdo->prepare(
        "SELECT id, nama_sesi, tanggal, waktu_mulai, waktu_selesai, status
         FROM event_sessions
         WHERE event_id = :event_id AND status = 'open'
         ORDER BY tanggal DESC, waktu_mulai DESC"
    );
    $sessionStmt->execute(['event_id' => $eventId]);
    $sessions = $sessionStmt->fetchAll();

    if (!$sessionId && $sessions) {
        $sessionId = (int) $sessions[0]['id'];
    }
}

$scanResult = $_SESSION['rfid_last_scan'] ?? null;
unset($_SESSION['rfid_last_scan']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $uid = trim((string) ($_POST['rfid_uid'] ?? ''));

    $result = [
        'level' => 'danger', // success | warning | danger
        'title' => 'Scan Ditolak',
        'message' => '',
        'participant' => null,
        'event_name' => null,
        'session_name' => null,
        'scanned_at' => date('d-m-Y H:i:s') . ' WIB',
        'progress' => null,
    ];

    try {
        if (!$eventId || !$sessionId) {
            throw new InvalidArgumentException('Pilih lomba dan sesi terlebih dahulu sebelum melakukan scan.');
        }
        if ($uid === '' || strlen($uid) > 100 || preg_match('/[\x00-\x1F\x7F]/', $uid)) {
            throw new InvalidArgumentException('UID RFID tidak valid atau kosong.');
        }

        $sessionStmt = $pdo->prepare(
            'SELECT es.*, e.nama_event, sc.status AS schedule_status
             FROM event_sessions es
             JOIN events e ON e.id = es.event_id
             LEFT JOIN event_schedules sc ON sc.id = es.event_schedule_id
             WHERE es.id = :session_id AND es.event_id = :event_id
             LIMIT 1'
        );
        $sessionStmt->execute(['session_id' => $sessionId, 'event_id' => $eventId]);
        $session = $sessionStmt->fetch();

        if (!$session) {
            throw new InvalidArgumentException('Sesi lomba tidak ditemukan.');
        }
        $result['event_name'] = (string) $session['nama_event'];
        $result['session_name'] = (string) $session['nama_sesi'];

        if ($session['status'] !== 'open') {
            throw new InvalidArgumentException('Sesi belum dibuka atau sudah ditutup (status: ' . $session['status'] . ').');
        }
        if ($session['event_schedule_id'] !== null && !in_array($session['schedule_status'], ['published', 'ongoing'], true)) {
            throw new InvalidArgumentException('Sesi belum dapat digunakan karena jadwal induk belum dipublikasikan.');
        }

        $pStmt = $pdo->prepare(
            'SELECT id, kode_peserta, nama, kelas, rfid_uid, rfid_status, account_status
             FROM participants
             WHERE rfid_uid = :uid
             LIMIT 1'
        );
        $pStmt->execute(['uid' => $uid]);
        $participant = $pStmt->fetch();

        if (!$participant) {
            throw new InvalidArgumentException('UID tidak terdaftar.');
        }
        $result['participant'] = $participant;

        if ($participant['rfid_status'] !== 'active') {
            throw new InvalidArgumentException('Kartu RFID tidak aktif.');
        }
        if ($participant['account_status'] !== 'active') {
            throw new InvalidArgumentException('Akun peserta tidak aktif.');
        }

        $regStmt = $pdo->prepare(
            'SELECT id, status FROM event_registrations
             WHERE participant_id = :pid AND event_id = :eid
             LIMIT 1'
        );
        $regStmt->execute(['pid' => (int) $participant['id'], 'eid' => $eventId]);
        $reg = $regStmt->fetch();

        if (!$reg) {
            $teamRegStmt = $pdo->prepare(
                'SELECT er.id, er.status
                 FROM team_members tm
                 INNER JOIN teams t ON t.id = tm.team_id
                 INNER JOIN event_registrations er ON er.team_id = t.id AND er.event_id = t.event_id
                 WHERE tm.participant_id = :pid AND t.event_id = :eid
                 LIMIT 1'
            );
            $teamRegStmt->execute(['pid' => (int) $participant['id'], 'eid' => $eventId]);
            $reg = $teamRegStmt->fetch();
        }

        if (!$reg) {
            throw new InvalidArgumentException('Peserta belum terdaftar pada lomba ini.');
        }
        if ($reg['status'] !== 'approved') {
            throw new InvalidArgumentException('Pendaftaran peserta pada lomba ini belum disetujui Admin.');
        }

        $pdo->beginTransaction();
        $dupStmt = $pdo->prepare(
            'SELECT id, attended_at FROM attendance_logs
             WHERE participant_id = :pid AND event_session_id = :sid
             LIMIT 1 FOR UPDATE'
        );
        $dupStmt->execute(['pid' => (int) $participant['id'], 'sid' => $sessionId]);
        $existingLog = $dupStmt->fetch();
        if ($existingLog) {
            $pdo->rollBack();
            $progress = attendance_all_progress((int) $participant['id'], 1);
            $result['level'] = 'warning';
            $result['title'] = 'Kehadiran Sudah Tercatat';
            $result['message'] = 'Peserta sudah melakukan absensi pada sesi ini pada ' . date('d-m-Y H:i:s', strtotime((string) $existingLog['attended_at'])) . ' WIB. Progres ALL tidak ditambah.';
            $result['progress'] = $progress['progress'];
        } else {
            $insert = $pdo->prepare(
                "INSERT INTO attendance_logs (participant_id, event_session_id, metode, verified_by, status)
                 VALUES (:pid, :sid, 'RFID', :aid, 'valid')"
            );
            $insert->execute([
                'pid' => (int) $participant['id'],
                'sid' => $sessionId,
                'aid' => $adminId,
            ]);
            $pdo->commit();
            $progress = attendance_all_progress((int) $participant['id'], 1);
            $result['level'] = 'success';
            $result['title'] = 'HADIR';
            $result['message'] = 'Absensi RFID berhasil dicatat.';
            $result['progress'] = $progress['progress'];
        }
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $result['level'] = 'danger';
        $result['title'] = 'Scan Ditolak';
        $result['message'] = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        log_exception('RFID attendance scan failed', $exception);
        $result['level'] = 'danger';
        $result['title'] = 'Scan Gagal';
        $result['message'] = 'Terjadi kesalahan saat menyimpan absensi.';
    }

    $_SESSION['rfid_last_scan'] = $result;
    redirect('/admin/absensi/rfid.php?' . http_build_query(array_filter([
        'event_id' => $eventId,
        'session_id' => $sessionId,
        'kelas' => $kelasFilter !== '' ? $kelasFilter : null,
        'tanggal' => $dateFilter !== '' ? $dateFilter : null,
    ])));
}

// Dashboard statistics for selected session or overall
$totalApproved = 0;
$totalHadir = 0;
if ($eventId && $sessionId) {
    $approvedStmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT er.participant_id)
         FROM event_registrations er
         WHERE er.event_id = :eid AND er.status = 'approved'"
    );
    $approvedStmt->execute(['eid' => $eventId]);
    $totalApproved = (int) $approvedStmt->fetchColumn();

    $hadirStmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT al.participant_id)
         FROM attendance_logs al
         WHERE al.event_session_id = :sid AND al.status = 'valid'"
    );
    $hadirStmt->execute(['sid' => $sessionId]);
    $totalHadir = (int) $hadirStmt->fetchColumn();
} else {
    $totalApproved = (int) $pdo->query("SELECT COUNT(DISTINCT participant_id) FROM event_registrations WHERE status = 'approved'")->fetchColumn();
    $totalHadir = (int) $pdo->query("SELECT COUNT(DISTINCT participant_id) FROM attendance_logs WHERE status = 'valid'")->fetchColumn();
}
$totalBelumHadir = max(0, $totalApproved - $totalHadir);
$persentaseHadir = $totalApproved > 0 ? round(($totalHadir / $totalApproved) * 100, 1) : 0.0;

// Recent RFID scans with filters
$where = ["al.metode = 'RFID'"];
$params = [];
if ($eventId) {
    $where[] = 'es.event_id = :event_id';
    $params['event_id'] = $eventId;
}
if ($sessionId) {
    $where[] = 'al.event_session_id = :session_id';
    $params['session_id'] = $sessionId;
}
if ($kelasFilter !== '') {
    $where[] = 'p.kelas LIKE :kelas';
    $params['kelas'] = '%' . $kelasFilter . '%';
}
if ($dateFilter !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFilter)) {
    $where[] = 'DATE(al.attended_at) = :tanggal';
    $params['tanggal'] = $dateFilter;
}
$whereSql = ' WHERE ' . implode(' AND ', $where);

$recentStmt = $pdo->prepare(
    'SELECT al.id, al.status, al.attended_at,
            p.nama, p.kode_peserta, p.kelas,
            es.nama_sesi, e.nama_event, a.nama AS verifier_name
     FROM attendance_logs al
     JOIN participants p ON p.id = al.participant_id
     JOIN event_sessions es ON es.id = al.event_session_id
     JOIN events e ON e.id = es.event_id
     JOIN admins a ON a.id = al.verified_by' .
     $whereSql .
     ' ORDER BY al.attended_at DESC LIMIT 20'
);
$recentStmt->execute($params);
$recentScans = $recentStmt->fetchAll();

ob_start();
?>
<div class="page-heading">
    <div>
        <h1>Absensi RFID</h1>
        <p>Pemindaian kartu RFID otomatis (reader keyboard-HID) terintegrasi dengan sesi dan progres kehadiran minimal 1/1.</p>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-outline-primary" href="admin/absensi/index.php"><i class="bi bi-upc me-1"></i> Verifikasi Kode</a>
        <a class="btn btn-outline-secondary" href="admin/absensi/riwayat.php"><i class="bi bi-clock-history me-1"></i> Semua Riwayat</a>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-4"><div class="stat-card"><i class="bi bi-person-check text-success"></i><div><strong><?= $totalHadir ?></strong><span>Sudah Hadir</span></div></div></div>
    <div class="col-6 col-md-4"><div class="stat-card"><i class="bi bi-hourglass-split text-warning"></i><div><strong><?= $totalBelumHadir ?></strong><span>Belum Hadir</span></div></div></div>
    <div class="col-12 col-md-4"><div class="stat-card"><i class="bi bi-pie-chart text-primary"></i><div><strong><?= $persentaseHadir ?>%</strong><span>Persentase Kehadiran</span></div></div></div>
</div>

<div class="row g-3 mb-4">
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-sliders me-1"></i> Pilih Lomba</div>
            <div class="card-body">
                <form method="get">
                    <div class="mb-3">
                        <label class="form-label" for="event_id">Lomba</label>
                        <select class="form-select" id="event_id" name="event_id" required onchange="this.form.submit()">
                            <option value="">Pilih lomba</option>
                            <?php foreach ($events as $ev): ?>
                                <option value="<?= (int) $ev['id'] ?>" <?= $eventId === (int) $ev['id'] ? 'selected' : '' ?>><?= e($ev['nama_event']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="row g-2">
                        <div class="col-sm-6">
                            <label class="form-label small" for="kelas">Filter Kelas</label>
                            <input class="form-control form-control-sm" id="kelas" name="kelas" value="<?= e($kelasFilter) ?>" placeholder="Contoh: XI RPL">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label small" for="tanggal">Filter Tanggal</label>
                            <input class="form-control form-control-sm" id="tanggal" name="tanggal" type="date" value="<?= e($dateFilter) ?>">
                        </div>
                    </div>
                    <div class="d-flex gap-2 mt-3">
                        <button class="btn btn-sm btn-outline-primary" type="submit"><i class="bi bi-funnel me-1"></i> Terapkan Filter</button>
                        <a class="btn btn-sm btn-outline-secondary" href="admin/absensi/rfid.php">Reset</a>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-credit-card-2-front me-1"></i> Area Scan Kartu RFID</div>
            <div class="card-body">
                <?php if (!$eventId): ?>
                    <div class="alert alert-info mb-0">Pilih lomba terlebih dahulu untuk memulai scan RFID.</div>
                <?php elseif (!$sessionId): ?>
                    <div class="alert alert-warning mb-0">Lomba ini belum memiliki sesi absensi. Buat sesi berstatus <strong>open</strong> di menu Jadwal &amp; Sesi.</div>
                <?php else: ?>
                    <form method="post" autocomplete="off" id="rfidAttendanceForm">
                        <?= csrf_field() ?>
                        <input type="hidden" name="event_id" value="<?= (int) $eventId ?>">
                        <input type="hidden" name="event_session_id" value="<?= (int) $sessionId ?>">
                        <label class="form-label" for="rfid_uid_scan">Tempelkan kartu RFID pada reader (otomatis kirim saat Enter)</label>
                        <div class="input-group input-group-lg mb-2">
                            <span class="input-group-text bg-light"><i class="bi bi-wifi"></i></span>
                            <input class="form-control" id="rfid_uid_scan" name="rfid_uid" maxlength="100" placeholder="Siap menerima UID RFID..." required autofocus>
                            <button class="btn btn-primary" type="submit">Catat</button>
                        </div>
                        <div class="form-text">Zona waktu pencatatan: <strong>Asia/Jakarta (WIB)</strong>. Scan ganda pada sesi yang sama otomatis ditolak.</div>
                    </form>

                    <?php if ($scanResult): ?>
                        <?php
                        $alertClass = match ($scanResult['level']) {
                            'success' => 'alert-success',
                            'warning' => 'alert-warning',
                            default => 'alert-danger',
                        };
                        ?>
                        <div class="alert <?= e($alertClass) ?> mt-3 mb-0">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <strong class="fs-5"><?= e($scanResult['title']) ?></strong>
                                <span class="small"><?= e($scanResult['scanned_at']) ?></span>
                            </div>
                            <p class="mb-2"><?= e($scanResult['message']) ?></p>
                            <?php if (!empty($scanResult['participant'])): ?>
                                <div class="small border-top pt-2">
                                    <div><strong>Nama:</strong> <?= e($scanResult['participant']['nama']) ?> (<code><?= e($scanResult['participant']['kode_peserta']) ?></code>)</div>
                                    <div><strong>Kelas:</strong> <?= e($scanResult['participant']['kelas']) ?></div>
                                    <?php if ($scanResult['event_name']): ?>
                                        <div><strong>Lomba / Sesi:</strong> <?= e($scanResult['event_name']) ?> — <?= e($scanResult['session_name']) ?></div>
                                    <?php endif; ?>
                                    <?php if ($scanResult['progress']): ?>
                                        <div><strong>Progres ALL:</strong> <?= e($scanResult['progress']) ?></div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="table-card">
    <div class="table-card-header"><strong>Riwayat Scan RFID Terbaru</strong><span class="text-secondary small"><?= count($recentScans) ?> data</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Peserta</th><th>Kelas</th><th>Lomba / Sesi</th><th>Waktu (WIB)</th><th>Status</th></tr></thead>
            <tbody>
            <?php if (!$recentScans): ?><tr><td colspan="5" class="text-center py-4 text-secondary">Belum ada catatan absensi RFID pada filter ini.</td></tr><?php endif; ?>
            <?php foreach ($recentScans as $scan): ?>
                <tr>
                    <td><strong><?= e($scan['nama']) ?></strong><div class="small text-secondary"><code><?= e($scan['kode_peserta']) ?></code></div></td>
                    <td><?= e($scan['kelas']) ?></td>
                    <td><strong><?= e($scan['nama_event']) ?></strong><div class="small text-secondary"><?= e($scan['nama_sesi']) ?></div></td>
                    <td class="small"><?= e(date('d-m-Y H:i:s', strtotime((string) $scan['attended_at']))) ?> WIB</td>
                    <td><span class="badge <?= $scan['status'] === 'valid' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= $scan['status'] === 'valid' ? 'HADIR' : 'TIDAK VALID' ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php
$content = ob_get_clean();
render_admin_shell('Absensi RFID', $content);
