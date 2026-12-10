<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? 'update_status');
    $scope = (string) ($_POST['scope'] ?? 'single');
    $status = (string) ($_POST['status'] ?? '');

    try {
        if ($action === 'create') {
            $participantId = filter_input(INPUT_POST, 'participant_id', FILTER_VALIDATE_INT);
            $eventId = filter_input(INPUT_POST, 'event_id', FILTER_VALIDATE_INT);
            $initialStatus = in_array($status, ['pending', 'approved'], true) ? $status : 'approved';
            if (!$participantId || !$eventId) {
                throw new InvalidArgumentException('Pilih peserta dan lomba terlebih dahulu.');
            }
            $evStmt = database()->prepare('SELECT jenis_pendaftaran FROM events WHERE id = :id LIMIT 1');
            $evStmt->execute(['id' => $eventId]);
            $jenis = $evStmt->fetchColumn();
            if ($jenis !== 'individual') {
                throw new InvalidArgumentException('Pendaftaran langsung Admin hanya untuk lomba individu. Untuk beregu, gunakan Manajemen Tim.');
            }
            $dup = database()->prepare('SELECT id FROM event_registrations WHERE participant_id = :pid AND event_id = :eid LIMIT 1');
            $dup->execute(['pid' => $participantId, 'eid' => $eventId]);
            if ($dup->fetch()) {
                throw new InvalidArgumentException('Peserta sudah terdaftar pada lomba ini.');
            }
            database()->prepare(
                'INSERT INTO event_registrations (participant_id, event_id, team_id, status) VALUES (:pid, :eid, NULL, :status)'
            )->execute(['pid' => $participantId, 'eid' => $eventId, 'status' => $initialStatus]);
            $_SESSION['flash_success'] = 'Pendaftaran peserta berhasil ditambahkan.';
        } elseif ($action === 'delete') {
            $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
            if (!$id) {
                throw new InvalidArgumentException('ID pendaftaran tidak valid.');
            }
            $del = database()->prepare('DELETE FROM event_registrations WHERE id = :id');
            $del->execute(['id' => $id]);
            if (!$del->rowCount()) {
                throw new InvalidArgumentException('Pendaftaran tidak ditemukan.');
            }
            $_SESSION['flash_success'] = 'Pendaftaran berhasil dihapus.';
        } else {
            if (!in_array($status, ['pending', 'approved', 'rejected', 'cancelled'], true)) {
                throw new InvalidArgumentException('Perubahan status pendaftaran tidak valid.');
            }
            if ($scope === 'team') {
                $teamId = filter_input(INPUT_POST, 'team_id', FILTER_VALIDATE_INT);
                if (!$teamId) {
                    throw new InvalidArgumentException('Tim tidak valid.');
                }
                if ($status === 'approved') {
                    $teamCheck = database()->prepare(
                        'SELECT e.min_anggota, e.max_anggota, COUNT(tm.id) AS jumlah_anggota
                         FROM teams t
                         INNER JOIN events e ON e.id = t.event_id
                         LEFT JOIN team_members tm ON tm.team_id = t.id
                         WHERE t.id = :team_id
                         GROUP BY t.id, e.min_anggota, e.max_anggota
                         LIMIT 1'
                    );
                    $teamCheck->execute(['team_id' => $teamId]);
                    $teamInfo = $teamCheck->fetch();
                    if (!$teamInfo) {
                        throw new InvalidArgumentException('Data tim tidak ditemukan.');
                    }
                    $memberCount = (int) $teamInfo['jumlah_anggota'];
                    $minAnggota = (int) $teamInfo['min_anggota'];
                    $maxAnggota = (int) $teamInfo['max_anggota'];
                    if ($memberCount < $minAnggota || $memberCount > $maxAnggota) {
                        throw new InvalidArgumentException("Jumlah anggota tim ({$memberCount}) harus antara {$minAnggota} sampai {$maxAnggota} sebelum disetujui.");
                    }
                }
                $pdo = database();
                $pdo->beginTransaction();
                try {
                    $stmt = $pdo->prepare('UPDATE event_registrations SET status = :status WHERE team_id = :team_id');
                    $stmt->execute(['status' => $status, 'team_id' => $teamId]);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
                $_SESSION['flash_success'] = 'Status pendaftaran seluruh anggota tim berhasil diperbarui.';
            } else {
                $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
                if (!$id) {
                    throw new InvalidArgumentException('ID pendaftaran tidak valid.');
                }
                $checkStmt = database()->prepare('SELECT status FROM event_registrations WHERE id = :id LIMIT 1');
                $checkStmt->execute(['id' => $id]);
                $currentStatus = $checkStmt->fetchColumn();
                if ($currentStatus === false) {
                    throw new InvalidArgumentException('Data pendaftaran tidak ditemukan.');
                }
                if ($currentStatus === $status) {
                    $_SESSION['flash_success'] = 'Status pendaftaran sudah ' . ucfirst($status) . '.';
                } else {
                    $stmt = database()->prepare('UPDATE event_registrations SET status = :status WHERE id = :id');
                    $stmt->execute(['status' => $status, 'id' => $id]);
                    $_SESSION['flash_success'] = 'Status pendaftaran berhasil diperbarui menjadi ' . ucfirst($status) . '.';
                }
            }
        }
    } catch (InvalidArgumentException $exception) {
        $_SESSION['flash_error'] = $exception->getMessage();
    } catch (PDOException $exception) {
        log_exception('Registration management failed', $exception);
        $_SESSION['flash_error'] = 'Pendaftaran tidak dapat diproses atau dihapus karena masih terkait dengan tim/sertifikat.';
    }
    redirect('/admin/pendaftaran/index.php');
}

$participantsOpt = database()->query('SELECT id, nama, kode_peserta, kelas FROM participants ORDER BY nama')->fetchAll();
$individualEventsOpt = database()->query("SELECT id, nama_event FROM events WHERE jenis_pendaftaran = 'individual' ORDER BY nama_event")->fetchAll();

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? '');
$page = max(1, filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1);
$perPage = 10;
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(p.nama LIKE :search_nama OR p.nis LIKE :search_nis OR p.kode_peserta LIKE :search_kode OR e.nama_event LIKE :search_event)';
    $params['search_nama'] = '%' . $search . '%';
    $params['search_nis'] = '%' . $search . '%';
    $params['search_kode'] = '%' . $search . '%';
    $params['search_event'] = '%' . $search . '%';
}
if (in_array($statusFilter, ['pending', 'approved', 'rejected', 'cancelled'], true)) {
    $where[] = 'er.status = :status';
    $params['status'] = $statusFilter;
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$base = ' FROM event_registrations er
          JOIN participants p ON p.id = er.participant_id
          JOIN events e ON e.id = er.event_id
          LEFT JOIN teams t ON t.id = er.team_id';
$countStmt = database()->prepare('SELECT COUNT(*)' . $base . $whereSql);
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($total / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;
$stmt = database()->prepare(
    'SELECT er.*, p.nama, p.nis, p.kode_peserta, e.nama_event, e.jenis_pendaftaran, t.nama_tim' .
    $base . $whereSql .
    ' ORDER BY er.registered_at DESC LIMIT :limit OFFSET :offset'
);
foreach ($params as $key => $value) {
    $stmt->bindValue(':' . $key, $value);
}
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$registrations = $stmt->fetchAll();

$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading"><div><h1>Pendaftaran Peserta</h1><p>Verifikasi pendaftaran individu dan beregu.</p></div></div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="card border-0 shadow-sm mb-3">
    <div class="card-header bg-white fw-semibold"><i class="bi bi-plus-circle me-1"></i> Tambah Pendaftaran Individu</div>
    <div class="card-body">
        <form method="post" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create">
            <div class="col-md-4">
                <label class="form-label small">Peserta</label>
                <select class="form-select form-select-sm" name="participant_id" required>
                    <option value="">Pilih peserta</option>
                    <?php foreach ($participantsOpt as $po): ?>
                        <option value="<?= (int) $po['id'] ?>"><?= e($po['nama']) ?> (<?= e($po['kode_peserta']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label small">Lomba Individu</label>
                <select class="form-select form-select-sm" name="event_id" required>
                    <option value="">Pilih lomba individu</option>
                    <?php foreach ($individualEventsOpt as $eo): ?>
                        <option value="<?= (int) $eo['id'] ?>"><?= e($eo['nama_event']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small">Status</label>
                <select class="form-select form-select-sm" name="status">
                    <option value="approved">Approved</option>
                    <option value="pending">Pending</option>
                </select>
            </div>
            <div class="col-md-2">
                <button class="btn btn-sm btn-primary w-100" type="submit"><i class="bi bi-plus-lg me-1"></i> Tambah</button>
            </div>
        </form>
    </div>
</div>
<form class="card border-0 shadow-sm p-3 mb-3" method="get">
    <div class="row g-2">
        <div class="col-md-6"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Nama, NIS, kode peserta, atau lomba"></div>
        <div class="col-md-4"><select class="form-select" name="status"><option value="">Semua status</option><?php foreach (['pending','approved','rejected','cancelled'] as $status): ?><option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><button class="btn btn-outline-primary w-100" type="submit"><i class="bi bi-search"></i> Cari</button></div>
    </div>
</form>
<div class="table-card">
    <div class="table-card-header"><strong>Daftar Pendaftaran</strong><span class="text-secondary small"><?= $total ?> data</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Peserta</th><th>Lomba</th><th>Tim</th><th>Status</th><th>Tanggal</th><th class="text-end">Aksi</th></tr></thead>
            <tbody>
            <?php if (!$registrations): ?><tr><td colspan="6" class="text-center py-4 text-secondary">Belum ada pendaftaran.</td></tr><?php endif; ?>
            <?php foreach ($registrations as $registration): ?>
                <?php
                $badgeMap = [
                    'pending' => 'text-bg-warning',
                    'approved' => 'text-bg-success',
                    'rejected' => 'text-bg-danger',
                    'cancelled' => 'text-bg-secondary',
                ];
                ?>
                <tr>
                    <td><strong><?= e($registration['nama']) ?></strong><div class="small text-secondary"><?= e($registration['nis']) ?> | <?= e($registration['kode_peserta']) ?></div></td>
                    <td><?= e($registration['nama_event']) ?><div class="small text-secondary"><?= $registration['jenis_pendaftaran'] === 'team' ? 'Beregu' : 'Individu' ?></div></td>
                    <td><?= e($registration['nama_tim'] ?: '-') ?></td>
                    <td><span class="badge <?= e($badgeMap[$registration['status']] ?? 'text-bg-secondary') ?>"><?= e(ucfirst($registration['status'])) ?></span></td>
                    <td class="small"><?= e(date('d-m-Y H:i', strtotime($registration['registered_at']))) ?></td>
                    <td class="text-end text-nowrap">
                        <form method="post" class="d-inline">
                            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $registration['id'] ?>">
                            <button class="btn btn-sm btn-outline-success" name="status" value="approved" type="submit">Setujui</button>
                            <button class="btn btn-sm btn-outline-danger" name="status" value="rejected" type="submit">Tolak</button>
                        </form>
                        <?php if (!empty($registration['team_id'])): ?>
                            <form method="post" class="d-inline ms-1">
                                <?= csrf_field() ?><input type="hidden" name="scope" value="team"><input type="hidden" name="team_id" value="<?= (int) $registration['team_id'] ?>">
                                <button class="btn btn-sm btn-success" name="status" value="approved" type="submit" title="Setujui seluruh tim">Setujui Tim</button>
                            </form>
                        <?php endif; ?>
                        <?php if (empty($registration['team_id'])): ?>
                            <form method="post" class="d-inline ms-1" onsubmit="return confirm('Hapus pendaftaran ini?')">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $registration['id'] ?>">
                                <button class="btn btn-sm btn-outline-danger" type="submit" title="Hapus"><i class="bi bi-trash"></i></button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php if ($totalPages > 1): ?><nav class="mt-3"><ul class="pagination justify-content-end"><?php for ($p = 1; $p <= $totalPages; $p++): ?><li class="page-item <?= $p === $page ? 'active' : '' ?>"><a class="page-link" href="?<?= http_build_query(['q'=>$search,'status'=>$statusFilter,'page'=>$p]) ?>"><?= $p ?></a></li><?php endfor; ?></ul></nav><?php endif; ?>
<?php
$content = ob_get_clean();
render_admin_shell('Pendaftaran Peserta', $content);
