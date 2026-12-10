<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
    $newStatus = (string) ($_POST['status'] ?? '');
    if (!$id || !in_array($newStatus, ['valid', 'invalid'], true)) {
        $_SESSION['flash_error'] = 'Permintaan koreksi kehadiran tidak valid.';
        redirect('/admin/absensi/riwayat.php');
    }
    try {
        database()->prepare('UPDATE attendance_logs SET status = :status WHERE id = :id')
            ->execute(['status' => $newStatus, 'id' => $id]);
        app_log('info', 'Attendance status updated by Admin', [
            'attendance_id' => $id,
            'new_status' => $newStatus,
            'admin_id' => (int) $_SESSION['auth']['id'],
        ]);
        $_SESSION['flash_success'] = 'Status kehadiran berhasil diperbarui menjadi ' . ($newStatus === 'valid' ? 'Hadir (Valid)' : 'Tidak Valid') . '.';
    } catch (Throwable $exception) {
        log_exception('Attendance status update failed', $exception);
        $_SESSION['flash_error'] = 'Status kehadiran gagal diperbarui.';
    }
    redirect('/admin/absensi/riwayat.php');
}

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? '');
$dateFilter = trim((string) ($_GET['tanggal'] ?? ''));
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
if (in_array($statusFilter, ['valid', 'invalid'], true)) {
    $where[] = 'al.status = :status';
    $params['status'] = $statusFilter;
}
if ($dateFilter !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFilter)) {
    $where[] = 'es.tanggal = :tanggal';
    $params['tanggal'] = $dateFilter;
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$base = ' FROM attendance_logs al
          JOIN participants p ON p.id = al.participant_id
          JOIN event_sessions es ON es.id = al.event_session_id
          JOIN events e ON e.id = es.event_id
          JOIN admins a ON a.id = al.verified_by';

$countStmt = database()->prepare('SELECT COUNT(*)' . $base . $whereSql);
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($total / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$stmt = database()->prepare(
    'SELECT al.*, p.nama, p.nis, p.kode_peserta, p.kelas,
            es.nama_sesi, es.tanggal, es.waktu_mulai,
            e.nama_event, a.nama AS verifier_name' .
    $base . $whereSql .
    ' ORDER BY al.attended_at DESC LIMIT :limit OFFSET :offset'
);
foreach ($params as $key => $value) {
    $stmt->bindValue(':' . $key, $value);
}
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$logs = $stmt->fetchAll();

$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading"><div><h1>Riwayat Kehadiran</h1><p>Catatan kehadiran beserta Admin yang memverifikasi dan koreksi status.</p></div></div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<form class="card border-0 shadow-sm p-3 mb-3" method="get">
    <div class="row g-2">
        <div class="col-md-4"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Nama, NIS, kode, atau lomba"></div>
        <div class="col-md-3"><input class="form-control" name="tanggal" type="date" value="<?= e($dateFilter) ?>"></div>
        <div class="col-md-3"><select class="form-select" name="status"><option value="">Semua status</option><?php foreach (['valid','invalid'] as $status): ?><option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><button class="btn btn-outline-primary w-100" type="submit"><i class="bi bi-search"></i> Cari</button></div>
    </div>
</form>
<div class="table-card">
    <div class="table-card-header"><strong>Log Kehadiran</strong><span class="text-secondary small"><?= $total ?> data</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Peserta</th><th>Lomba / Sesi</th><th>Waktu</th><th>Metode</th><th>Verifikator</th><th>Status</th><th class="text-end">Koreksi</th></tr></thead>
            <tbody>
            <?php if (!$logs): ?><tr><td colspan="7" class="text-center py-4 text-secondary">Belum ada riwayat kehadiran.</td></tr><?php endif; ?>
            <?php foreach ($logs as $log): ?>
                <tr>
                    <td><strong><?= e($log['nama']) ?></strong><div class="small text-secondary"><?= e($log['kelas']) ?> | <?= e($log['kode_peserta']) ?></div></td>
                    <td><strong><?= e($log['nama_event']) ?></strong><div class="small text-secondary"><?= e($log['nama_sesi']) ?></div></td>
                    <td><div><?= e($log['tanggal']) ?></div><div class="small text-secondary"><?= e(substr($log['waktu_mulai'],0,5)) ?></div></td>
                    <td><span class="badge text-bg-light border"><?= e($log['metode']) ?></span></td>
                    <td><?= e($log['verifier_name']) ?></td>
                    <td><span class="badge <?= $log['status'] === 'valid' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= $log['status'] === 'valid' ? 'Hadir (Valid)' : 'Tidak Valid' ?></span></td>
                    <td class="text-end">
                        <form method="post" class="d-inline">
                            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $log['id'] ?>">
                            <input type="hidden" name="status" value="<?= $log['status'] === 'valid' ? 'invalid' : 'valid' ?>">
                            <button class="btn btn-sm <?= $log['status'] === 'valid' ? 'btn-outline-danger' : 'btn-outline-success' ?>" type="submit">
                                <?= $log['status'] === 'valid' ? 'Batalkan' : 'Validkan' ?>
                            </button>
                        </form>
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
render_admin_shell('Riwayat Kehadiran', $content);
