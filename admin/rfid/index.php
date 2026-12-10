<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

require_admin();
$adminId = (int) $_SESSION['auth']['id'];

$rfidProbeResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $postAction = (string) ($_POST['post_action'] ?? 'save_rfid');

    if ($postAction === 'check_uid') {
        $probeUid = trim((string) ($_POST['probe_uid'] ?? ''));
        if ($probeUid === '' || strlen($probeUid) > 100 || preg_match('/[\x00-\x1F\x7F]/', $probeUid)) {
            $rfidProbeResult = [
                'ok' => false,
                'uid' => $probeUid,
                'message' => 'Format UID RFID tidak valid atau kosong.',
            ];
        } else {
            $probeStmt = database()->prepare(
                'SELECT id, kode_peserta, nama, kelas, rfid_uid, rfid_status, account_status
                 FROM participants WHERE rfid_uid = :uid LIMIT 1'
            );
            $probeStmt->execute(['uid' => $probeUid]);
            $found = $probeStmt->fetch();
            if (!$found) {
                $rfidProbeResult = [
                    'ok' => false,
                    'uid' => $probeUid,
                    'message' => 'DITOLAK: UID RFID belum terdaftar pada peserta manapun.',
                ];
            } elseif ($found['rfid_status'] !== 'active') {
                $rfidProbeResult = [
                    'ok' => false,
                    'uid' => $probeUid,
                    'message' => 'DITOLAK: Kartu terdaftar atas nama ' . $found['nama'] . ' (' . $found['kode_peserta'] . '), tetapi berstatus NONAKTIF.',
                ];
            } elseif ($found['account_status'] !== 'active') {
                $rfidProbeResult = [
                    'ok' => false,
                    'uid' => $probeUid,
                    'message' => 'DITOLAK: Kartu milik ' . $found['nama'] . ', tetapi akun peserta berstatus NONAKTIF.',
                ];
            } else {
                $rfidProbeResult = [
                    'ok' => true,
                    'uid' => $probeUid,
                    'message' => 'VALID: Kartu aktif milik ' . $found['nama'] . ' (' . $found['kelas'] . ' · ' . $found['kode_peserta'] . ').',
                ];
            }
        }
    } else {
    $participantId = filter_input(INPUT_POST, 'participant_id', FILTER_VALIDATE_INT);
    $rfid = trim((string) ($_POST['rfid_uid'] ?? ''));
    $status = (string) ($_POST['rfid_status'] ?? 'inactive');

    if (!$participantId || !in_array($status, ['active', 'inactive'], true)) {
        $_SESSION['flash_error'] = 'Peserta tidak valid.';
        redirect('/admin/rfid/index.php');
    }

    if ($rfid !== '' && (strlen($rfid) > 100 || preg_match('/[\x00-\x1F\x7F]/', $rfid))) {
        $_SESSION['flash_error'] = 'UID RFID maksimal 100 karakter dan tidak boleh berisi karakter kontrol.';
        redirect('/admin/rfid/index.php');
    }

    if ($rfid === '') {
        $status = 'inactive';
    }

    $pdo = database();
    try {
        $pdo->beginTransaction();
        $participantStmt = $pdo->prepare(
            'SELECT rfid_uid, rfid_status FROM participants WHERE id = :id FOR UPDATE'
        );
        $participantStmt->execute(['id' => $participantId]);
        $current = $participantStmt->fetch();
        if (!$current) {
            throw new InvalidArgumentException('Peserta tidak ditemukan.');
        }

        $oldUid = $current['rfid_uid'] !== null ? (string) $current['rfid_uid'] : null;
        $newUid = $rfid !== '' ? $rfid : null;
        if ($newUid !== null) {
            $adminUidCheck = $pdo->prepare('SELECT id FROM admins WHERE rfid_uid = :uid LIMIT 1');
            $adminUidCheck->execute(['uid' => $newUid]);
            if ($adminUidCheck->fetch()) {
                throw new InvalidArgumentException('UID RFID sudah digunakan oleh akun Admin.');
            }
        }
        $oldStatus = (string) $current['rfid_status'];
        if ($oldUid === $newUid && $oldStatus === $status) {
            $pdo->commit();
            $_SESSION['flash_success'] = 'Tidak ada perubahan pada kartu RFID.';
            redirect('/admin/rfid/index.php');
        }

        if ($oldUid === null && $newUid !== null) {
            $action = 'assigned';
        } elseif ($oldUid !== null && $newUid === null) {
            $action = 'removed';
        } elseif ($oldUid !== $newUid) {
            $action = 'replaced';
        } else {
            $action = $status === 'active' ? 'reactivated' : 'deactivated';
        }

        $update = $pdo->prepare(
            'UPDATE participants
             SET rfid_uid = :rfid_uid, rfid_status = :rfid_status
             WHERE id = :id'
        );
        $update->execute([
            'rfid_uid' => $newUid,
            'rfid_status' => $status,
            'id' => $participantId,
        ]);
        $history = $pdo->prepare(
            'INSERT INTO rfid_history
             (participant_id, admin_id, action, old_rfid_uid, new_rfid_uid, old_status, new_status)
             VALUES
             (:participant_id, :admin_id, :action, :old_uid, :new_uid, :old_status, :new_status)'
        );
        $history->execute([
            'participant_id' => $participantId,
            'admin_id' => $adminId,
            'action' => $action,
            'old_uid' => $oldUid,
            'new_uid' => $newUid,
            'old_status' => $oldStatus,
            'new_status' => $status,
        ]);
        $pdo->commit();
        $_SESSION['flash_success'] = 'Kartu RFID berhasil diperbarui dan perubahan tercatat.';
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['flash_error'] = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        log_exception('RFID management failed', $exception);
        $_SESSION['flash_error'] = (string) $exception->getCode() === '23000'
            ? 'UID RFID sudah digunakan peserta lain.'
            : 'Perubahan RFID tidak dapat disimpan. Periksa log aplikasi.';
    }
    redirect('/admin/rfid/index.php');
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? '');
$page = max(1, filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1);
$perPage = 10;
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(nama LIKE :nama OR nis LIKE :nis OR kode_peserta LIKE :kode OR rfid_uid LIKE :rfid)';
    $params += [
        'nama' => '%' . $search . '%',
        'nis' => '%' . $search . '%',
        'kode' => '%' . $search . '%',
        'rfid' => '%' . $search . '%',
    ];
}
$statusSql = '';
if ($statusFilter === 'active') {
    $where[] = "rfid_uid IS NOT NULL AND rfid_status = 'active'";
} elseif ($statusFilter === 'inactive') {
    $where[] = "rfid_uid IS NOT NULL AND rfid_status = 'inactive'";
} elseif ($statusFilter === 'unassigned') {
    $where[] = 'rfid_uid IS NULL';
}
if ($where) {
    $statusSql = ' WHERE ' . implode(' AND ', $where);
}
$count = database()->prepare('SELECT COUNT(*) FROM participants' . $statusSql);
$count->execute($params);
$total = (int) $count->fetchColumn();
$totalPages = max(1, (int) ceil($total / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;
$stmt = database()->prepare(
    'SELECT id, kode_peserta, nama, nis, kelas, rfid_uid, rfid_status
     FROM participants' . $statusSql . ' ORDER BY nama LIMIT :limit OFFSET :offset'
);
foreach ($params as $key => $value) {
    $stmt->bindValue(':' . $key, $value);
}
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$participants = $stmt->fetchAll();
$history = database()->query(
    'SELECT rh.action, rh.old_rfid_uid, rh.new_rfid_uid, rh.old_status, rh.new_status, rh.created_at,
            p.nama AS participant_name, a.nama AS admin_name
     FROM rfid_history rh
     JOIN participants p ON p.id = rh.participant_id
     LEFT JOIN admins a ON a.id = rh.admin_id
     ORDER BY rh.created_at DESC, rh.id DESC
     LIMIT 20'
)->fetchAll();

$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading"><div><h1>Manajemen RFID</h1><p>Hanya Admin yang dapat menetapkan, mengganti, menonaktifkan, atau menghapus kartu RFID.</p></div></div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="card border-0 shadow-sm mb-3">
    <div class="card-header bg-white fw-semibold"><i class="bi bi-upc-scan me-1"></i> Uji / Cek UID RFID (Reader Keyboard-HID / Manual)</div>
    <div class="card-body">
        <form method="post" class="row g-2 align-items-end" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="post_action" value="check_uid">
            <div class="col-md-9">
                <label class="form-label" for="probe_uid">Tempelkan kartu pada reader HID atau masukkan UID manual</label>
                <input class="form-control" id="probe_uid" name="probe_uid" maxlength="100" value="<?= e($rfidProbeResult['uid'] ?? '') ?>" placeholder="Scan kartu RFID lalu tekan Enter" required>
            </div>
            <div class="col-md-3">
                <button class="btn btn-primary w-100" type="submit"><i class="bi bi-shield-check me-1"></i> Cek Status UID</button>
            </div>
        </form>
        <?php if ($rfidProbeResult): ?>
            <div class="alert <?= $rfidProbeResult['ok'] ? 'alert-success' : 'alert-danger' ?> mt-3 mb-0">
                <strong><?= e($rfidProbeResult['message']) ?></strong>
                <div class="small mt-1">UID diperiksa: <code><?= e($rfidProbeResult['uid']) ?></code></div>
            </div>
        <?php endif; ?>
        <div class="form-text mt-2">Catatan: Pengujian perangkat fisik membutuhkan reader USB keyboard-HID yang benar-benar terhubung dan mengirimkan UID diikuti tombol Enter.</div>
    </div>
</div>
<form class="card border-0 shadow-sm p-3 mb-3" method="get">
    <div class="row g-2">
        <div class="col-lg-7"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Nama, NIS, kode peserta, atau UID RFID"></div>
        <div class="col-lg-3"><select class="form-select" name="status"><option value="">Semua peserta</option><option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>RFID aktif</option><option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>RFID nonaktif</option><option value="unassigned" <?= $statusFilter === 'unassigned' ? 'selected' : '' ?>>Belum ada kartu</option></select></div>
        <div class="col-lg-2"><button class="btn btn-outline-primary w-100" type="submit"><i class="bi bi-search"></i> Cari</button></div>
    </div>
</form>
<div class="table-card">
    <div class="table-card-header"><strong>UID Peserta</strong><span class="text-secondary small"><?= $total ?> data</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Peserta</th><th>NIS / Kelas</th><th>Kode Peserta</th><th>UID RFID</th><th class="text-end">Aksi</th></tr></thead>
            <tbody>
            <?php if (!$participants): ?><tr><td colspan="5" class="text-center py-4 text-secondary">Peserta tidak ditemukan.</td></tr><?php endif; ?>
            <?php foreach ($participants as $participant): ?>
                <tr>
                    <td><strong><?= e($participant['nama']) ?></strong></td>
                    <td><?= e($participant['nis']) ?> / <?= e($participant['kelas']) ?></td>
                    <td><code><?= e($participant['kode_peserta']) ?></code></td>
                    <td><code><?= e($participant['rfid_uid'] ?: '-') ?></code><div><span class="badge <?= $participant['rfid_status'] === 'active' && $participant['rfid_uid'] ? 'text-bg-success' : ($participant['rfid_uid'] ? 'text-bg-secondary' : 'text-bg-warning') ?>"><?= $participant['rfid_uid'] ? e($participant['rfid_status']) : 'belum terdaftar' ?></span></div></td>
                    <td class="text-end">
                        <button class="btn btn-sm btn-outline-primary rfid-edit" type="button"
                            data-id="<?= (int) $participant['id'] ?>"
                            data-nama="<?= e($participant['nama']) ?>"
                            data-rfid="<?= e($participant['rfid_uid'] ?: '') ?>"
                            data-status="<?= e($participant['rfid_status']) ?>">
                            <i class="bi bi-sliders"></i> Kelola
                        </button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="modal fade" id="rfidModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <?= csrf_field() ?>
            <div class="modal-header"><h2 class="modal-title fs-5">UID RFID Peserta</h2><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <input type="hidden" name="participant_id" id="rfidParticipantId">
                <p id="rfidParticipantName" class="fw-semibold"></p>
                <label class="form-label" for="rfid_uid">UID RFID</label>
                <input class="form-control" id="rfid_uid" name="rfid_uid" maxlength="100" autocomplete="off" placeholder="Kosongkan untuk melepas UID">
                <label class="form-label mt-3" for="rfid_status">Status kartu</label>
                <select class="form-select" id="rfid_status" name="rfid_status">
                    <option value="active">Aktif</option>
                    <option value="inactive">Nonaktif</option>
                </select>
                <div class="form-text">Kartu nonaktif tetap tercatat, tetapi tidak dapat dipakai untuk verifikasi RFID.</div>
            </div>
            <div class="modal-footer"><button class="btn btn-secondary" type="button" data-bs-dismiss="modal">Batal</button><button class="btn btn-primary" type="submit">Simpan UID</button></div>
        </form>
    </div>
</div>
<?php if ($totalPages > 1): ?>
    <nav class="mt-3"><ul class="pagination justify-content-end">
        <?php for ($p = 1; $p <= $totalPages; $p++): ?>
            <li class="page-item <?= $p === $page ? 'active' : '' ?>"><a class="page-link" href="?<?= http_build_query(['q' => $search, 'status' => $statusFilter, 'page' => $p]) ?>"><?= $p ?></a></li>
        <?php endfor; ?>
    </ul></nav>
<?php endif; ?>
<div class="table-card mt-4">
    <div class="table-card-header"><strong>Riwayat Perubahan RFID</strong><span class="text-secondary small">20 perubahan terakhir</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Peserta</th><th>Aksi</th><th>UID sebelumnya</th><th>UID sesudah</th><th>Admin</th><th>Waktu</th></tr></thead>
            <tbody>
            <?php if (!$history): ?><tr><td colspan="6" class="text-center py-4 text-secondary">Belum ada perubahan RFID.</td></tr><?php endif; ?>
            <?php foreach ($history as $entry): ?>
                <tr>
                    <td><?= e($entry['participant_name']) ?></td>
                    <td><?= e($entry['action']) ?></td>
                    <td><code><?= e($entry['old_rfid_uid'] ?: '-') ?></code></td>
                    <td><code><?= e($entry['new_rfid_uid'] ?: '-') ?></code></td>
                    <td><?= e($entry['admin_name'] ?: 'Admin dihapus') ?></td>
                    <td class="small"><?= e(date('d-m-Y H:i', strtotime($entry['created_at']))) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<script>
document.querySelectorAll('.rfid-edit').forEach(function (button) {
    button.addEventListener('click', function () {
        document.getElementById('rfidParticipantId').value = button.dataset.id;
        document.getElementById('rfidParticipantName').textContent = button.dataset.nama;
        document.getElementById('rfid_uid').value = button.dataset.rfid;
        document.getElementById('rfid_status').value = button.dataset.status;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('rfidModal')).show();
    });
});
</script>
<?php
$content = ob_get_clean();
render_admin_shell('Manajemen RFID', $content);
