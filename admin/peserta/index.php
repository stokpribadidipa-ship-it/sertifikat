<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

require_admin();

$action = (string) ($_POST['action'] ?? '');
if ($action !== '') {
    verify_csrf();

    try {
        $pdo = database();
        $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);

        if ($action === 'delete') {
            if (!$id || $id < 1) {
                throw new InvalidArgumentException('ID peserta tidak valid.');
            }
            $stmt = $pdo->prepare('DELETE FROM participants WHERE id = :id');
            $stmt->execute(['id' => $id]);
            if (!$stmt->rowCount()) {
                throw new InvalidArgumentException('Peserta tidak ditemukan.');
            }
            $_SESSION['flash_success'] = 'Peserta berhasil dihapus.';
            redirect('/admin/peserta/index.php');
        }

        $nama = trim((string) ($_POST['nama'] ?? ''));
        $nis = trim((string) ($_POST['nis'] ?? ''));
        $kelas = trim((string) ($_POST['kelas'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $noWa = trim((string) ($_POST['no_wa'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $accountStatus = (string) ($_POST['account_status'] ?? 'active');

        if ($nama === '' || $nis === '' || $kelas === '') {
            throw new InvalidArgumentException('Nama, NIS, dan kelas wajib diisi.');
        }
        if (!in_array($accountStatus, ['active', 'inactive'], true)) {
            throw new InvalidArgumentException('Status akun tidak valid.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Format email tidak valid.');
        }

        if ($action === 'create') {
            if (strlen($password) < 8) {
                throw new InvalidArgumentException('Password peserta minimal 8 karakter.');
            }

            do {
                $kode = 'PS-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
                $checkKode = $pdo->prepare('SELECT id FROM participants WHERE kode_peserta = :kode');
                $checkKode->execute(['kode' => $kode]);
            } while ($checkKode->fetch());

            $stmt = $pdo->prepare(
                'INSERT INTO participants
                 (kode_peserta, nama, nis, kelas, email, no_wa, password, account_status)
                 VALUES
                 (:kode, :nama, :nis, :kelas, :email, :no_wa, :password, :account_status)'
            );
            $stmt->execute([
                'kode' => $kode,
                'nama' => $nama,
                'nis' => $nis,
                'kelas' => $kelas,
                'email' => $email !== '' ? $email : null,
                'no_wa' => $noWa !== '' ? $noWa : null,
                'password' => password_hash($password, PASSWORD_DEFAULT),
                'account_status' => $accountStatus,
            ]);
            $_SESSION['flash_success'] = 'Peserta berhasil ditambahkan dengan kode ' . $kode . '.';
        } elseif ($action === 'update') {
            if (!$id || $id < 1) {
                throw new InvalidArgumentException('ID peserta tidak valid.');
            }
            $sql = 'UPDATE participants SET nama = :nama, nis = :nis, kelas = :kelas,
                    email = :email, no_wa = :no_wa, account_status = :account_status';
            $params = [
                'nama' => $nama,
                'nis' => $nis,
                'kelas' => $kelas,
                'email' => $email !== '' ? $email : null,
                'no_wa' => $noWa !== '' ? $noWa : null,
                'account_status' => $accountStatus,
                'id' => $id,
            ];
            if ($password !== '') {
                if (strlen($password) < 8) {
                    throw new InvalidArgumentException('Password baru minimal 8 karakter.');
                }
                $sql .= ', password = :password';
                $params['password'] = password_hash($password, PASSWORD_DEFAULT);
            }
            $sql .= ' WHERE id = :id';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $_SESSION['flash_success'] = 'Peserta berhasil diperbarui.';
        } else {
            throw new InvalidArgumentException('Aksi tidak dikenali.');
        }
    } catch (InvalidArgumentException $exception) {
        $_SESSION['flash_error'] = $exception->getMessage();
    } catch (PDOException $exception) {
        log_exception('Participant management failed', $exception);
        $_SESSION['flash_error'] = $action === 'delete'
            ? 'Peserta tidak dapat dihapus karena masih memiliki riwayat atau data terkait.'
            : 'Peserta tidak dapat disimpan. NIS atau email mungkin sudah digunakan.';
    } catch (Throwable $exception) {
        log_exception('Participant management failed', $exception);
        $_SESSION['flash_error'] = 'Terjadi kesalahan saat memproses peserta.';
    }
    redirect('/admin/peserta/index.php');
}

$search = trim((string) ($_GET['q'] ?? ''));
$kelasFilter = trim((string) ($_GET['kelas'] ?? ''));
$statusFilter = (string) ($_GET['account_status'] ?? '');
$page = max(1, filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1);
$perPage = 10;
$whereParts = [];
$params = [];
if ($search !== '') {
    $whereParts[] = '(nama LIKE :search_nama OR nis LIKE :search_nis OR kode_peserta LIKE :search_kode)';
    $params['search_nama'] = '%' . $search . '%';
    $params['search_nis'] = '%' . $search . '%';
    $params['search_kode'] = '%' . $search . '%';
}
if ($kelasFilter !== '') {
    $whereParts[] = 'kelas LIKE :kelas_filter';
    $params['kelas_filter'] = '%' . $kelasFilter . '%';
}
if (in_array($statusFilter, ['active', 'inactive'], true)) {
    $whereParts[] = 'account_status = :status_filter';
    $params['status_filter'] = $statusFilter;
}
$where = $whereParts ? ' WHERE ' . implode(' AND ', $whereParts) : '';
$countStmt = database()->prepare('SELECT COUNT(*) FROM participants' . $where);
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($total / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$stmt = database()->prepare('SELECT * FROM participants' . $where . ' ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset');
foreach ($params as $key => $value) {
    $stmt->bindValue(':' . $key, $value);
}
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$participants = $stmt->fetchAll();

$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading"><div><h1>Manajemen Peserta</h1><p>Kelola identitas, akses akun, dan informasi peserta. Penetapan UID hanya tersedia di <a href="admin/rfid/index.php">Manajemen RFID</a>.</p></div></div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-person-plus me-1"></i> Tambah / Edit Peserta</div>
            <div class="card-body">
                <form method="post" id="participantForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" id="participantAction" value="create">
                    <input type="hidden" name="id" id="participantId" value="">
                    <div class="row g-3">
                        <div class="col-md-6"><label class="form-label" for="nama">Nama lengkap</label><input class="form-control" id="nama" name="nama" maxlength="150" required></div>
                        <div class="col-md-3"><label class="form-label" for="nis">NIS</label><input class="form-control" id="nis" name="nis" maxlength="30" required></div>
                        <div class="col-md-3"><label class="form-label" for="kelas">Kelas</label><input class="form-control" id="kelas" name="kelas" maxlength="50" required></div>
                        <div class="col-md-4"><label class="form-label" for="email">Email</label><input class="form-control" id="email" name="email" type="email" maxlength="150"></div>
                        <div class="col-md-4"><label class="form-label" for="no_wa">No. WhatsApp</label><input class="form-control" id="no_wa" name="no_wa" maxlength="20"></div>
                        <div class="col-md-4"><label class="form-label" for="account_status">Status akun</label><select class="form-select" id="account_status" name="account_status"><option value="active">Aktif</option><option value="inactive">Nonaktif</option></select></div>
                        <div class="col-12"><label class="form-label" for="password">Password <span class="text-secondary">(kosongkan saat edit jika tidak diubah)</span></label><input class="form-control" id="password" name="password" type="password" minlength="8" autocomplete="new-password"></div>
                    </div>
                    <div class="d-flex gap-2 mt-3"><button class="btn btn-primary" type="submit"><i class="bi bi-save me-1"></i> Simpan</button><button class="btn btn-outline-secondary" type="button" id="participantReset">Batal</button></div>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <form class="card border-0 shadow-sm p-3 h-100" method="get">
            <label class="form-label" for="q">Cari peserta</label>
            <input class="form-control mb-2" id="q" name="q" value="<?= e($search) ?>" placeholder="Nama, NIS, atau kode peserta">
            <label class="form-label" for="kelasFilter">Filter kelas</label>
            <input class="form-control mb-2" id="kelasFilter" name="kelas" value="<?= e($kelasFilter) ?>" placeholder="Contoh: XI RPL">
            <label class="form-label" for="statusFilter">Status akun</label>
            <select class="form-select mb-3" id="statusFilter" name="account_status">
                <option value="">Semua status</option>
                <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Aktif</option>
                <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Nonaktif</option>
            </select>
            <div class="d-flex gap-2">
                <button class="btn btn-outline-primary flex-fill" type="submit"><i class="bi bi-search me-1"></i> Cari</button>
                <a class="btn btn-outline-secondary" href="admin/peserta/index.php">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="table-card">
    <div class="table-card-header"><strong>Daftar Peserta</strong><span class="text-secondary small"><?= $total ?> data</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Peserta</th><th>NIS / Kelas</th><th>Kode</th><th>Kontak</th><th>Status akun</th><th>RFID (info)</th><th class="text-end">Aksi</th></tr></thead>
            <tbody>
            <?php if (!$participants): ?><tr><td colspan="7" class="text-center py-4 text-secondary">Belum ada peserta.</td></tr><?php endif; ?>
            <?php foreach ($participants as $participant): ?>
                <tr>
                    <td><strong><?= e($participant['nama']) ?></strong></td>
                    <td><div><?= e($participant['nis']) ?></div><div class="small text-secondary"><?= e($participant['kelas']) ?></div></td>
                    <td><code><?= e($participant['kode_peserta']) ?></code></td>
                    <td><div class="small"><?= e($participant['email'] ?: '-') ?></div><div class="small text-secondary"><?= e($participant['no_wa'] ?: '-') ?></div></td>
                    <td><span class="badge <?= $participant['account_status'] === 'active' ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $participant['account_status'] === 'active' ? 'Aktif' : 'Nonaktif' ?></span></td>
                    <td><code><?= e($participant['rfid_uid'] ?: '-') ?></code><div class="small text-secondary"><?= e($participant['rfid_status']) ?></div></td>
                    <td class="text-end text-nowrap">
                        <button class="btn btn-sm btn-outline-secondary participant-detail" type="button"
                            data-nama="<?= e($participant['nama']) ?>"
                            data-nis="<?= e($participant['nis']) ?>"
                            data-kelas="<?= e($participant['kelas']) ?>"
                            data-kode="<?= e($participant['kode_peserta']) ?>"
                            data-email="<?= e($participant['email'] ?: '-') ?>"
                            data-wa="<?= e($participant['no_wa'] ?: '-') ?>"
                            data-account="<?= $participant['account_status'] === 'active' ? 'Aktif' : 'Nonaktif' ?>"
                            data-rfid="<?= e($participant['rfid_uid'] ?: '-') ?> (<?= e($participant['rfid_status']) ?>)">
                            <i class="bi bi-eye"></i>
                        </button>
                        <button class="btn btn-sm btn-outline-primary participant-edit" type="button"
                            data-id="<?= (int) $participant['id'] ?>" data-nama="<?= e($participant['nama']) ?>"
                            data-nis="<?= e($participant['nis']) ?>" data-kelas="<?= e($participant['kelas']) ?>"
                            data-email="<?= e($participant['email'] ?: '') ?>" data-wa="<?= e($participant['no_wa'] ?: '') ?>"
                            data-account-status="<?= e($participant['account_status']) ?>">
                            <i class="bi bi-pencil"></i>
                        </button>
                        <form method="post" class="d-inline" onsubmit="return confirm('Hapus peserta ini?')">
                            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $participant['id'] ?>">
                            <button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash"></i></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php if ($totalPages > 1): ?>
    <nav class="mt-3"><ul class="pagination justify-content-end">
        <?php for ($p = 1; $p <= $totalPages; $p++): ?>
            <li class="page-item <?= $p === $page ? 'active' : '' ?>"><a class="page-link" href="?<?= http_build_query(['q'=>$search,'kelas'=>$kelasFilter,'account_status'=>$statusFilter,'page'=>$p]) ?>"><?= $p ?></a></li>
        <?php endfor; ?>
    </ul></nav>
<?php endif; ?>
<div class="modal fade" id="detailParticipantModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5">Detail Peserta</h2><button class="btn-close" type="button" data-bs-dismiss="modal"></button></div>
        <div class="modal-body">
            <dl class="row mb-0 small">
                <dt class="col-sm-4">Nama</dt><dd class="col-sm-8" id="detPartNama"></dd>
                <dt class="col-sm-4">Kode Peserta</dt><dd class="col-sm-8"><code id="detPartKode"></code></dd>
                <dt class="col-sm-4">NIS</dt><dd class="col-sm-8" id="detPartNis"></dd>
                <dt class="col-sm-4">Kelas</dt><dd class="col-sm-8" id="detPartKelas"></dd>
                <dt class="col-sm-4">Email</dt><dd class="col-sm-8" id="detPartEmail"></dd>
                <dt class="col-sm-4">No. WA</dt><dd class="col-sm-8" id="detPartWa"></dd>
                <dt class="col-sm-4">Status Akun</dt><dd class="col-sm-8" id="detPartAccount"></dd>
                <dt class="col-sm-4">RFID</dt><dd class="col-sm-8" id="detPartRfid"></dd>
            </dl>
        </div>
        <div class="modal-footer"><button class="btn btn-secondary" type="button" data-bs-dismiss="modal">Tutup</button></div>
    </div></div>
</div>
<script>
document.querySelectorAll('.participant-detail').forEach(function (button) {
    button.addEventListener('click', function () {
        document.getElementById('detPartNama').textContent = button.dataset.nama;
        document.getElementById('detPartKode').textContent = button.dataset.kode;
        document.getElementById('detPartNis').textContent = button.dataset.nis;
        document.getElementById('detPartKelas').textContent = button.dataset.kelas;
        document.getElementById('detPartEmail').textContent = button.dataset.email;
        document.getElementById('detPartWa').textContent = button.dataset.wa;
        document.getElementById('detPartAccount').textContent = button.dataset.account;
        document.getElementById('detPartRfid').textContent = button.dataset.rfid;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('detailParticipantModal')).show();
    });
});
document.querySelectorAll('.participant-edit').forEach(function (button) {
    button.addEventListener('click', function () {
        document.getElementById('participantAction').value = 'update';
        document.getElementById('participantId').value = button.dataset.id;
        document.getElementById('nama').value = button.dataset.nama;
        document.getElementById('nis').value = button.dataset.nis;
        document.getElementById('kelas').value = button.dataset.kelas;
        document.getElementById('email').value = button.dataset.email;
        document.getElementById('no_wa').value = button.dataset.wa;
        document.getElementById('account_status').value = button.dataset.accountStatus;
        document.getElementById('password').value = '';
        document.getElementById('nama').scrollIntoView({behavior:'smooth', block:'center'});
    });
});
document.getElementById('participantReset').addEventListener('click', function () {
    document.getElementById('participantForm').reset();
    document.getElementById('participantAction').value = 'create';
    document.getElementById('participantId').value = '';
});
</script>
<?php
$content = ob_get_clean();
render_admin_shell('Manajemen Peserta', $content);
