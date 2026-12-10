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
                throw new InvalidArgumentException('ID lomba tidak valid.');
            }
            $posterStmt = $pdo->prepare('SELECT poster FROM events WHERE id = :id');
            $posterStmt->execute(['id' => $id]);
            $poster = $posterStmt->fetchColumn();
            $stmt = $pdo->prepare('DELETE FROM events WHERE id = :id');
            $stmt->execute(['id' => $id]);
            if ($stmt->rowCount() && is_string($poster) && $poster !== '') {
                $path = dirname(__DIR__, 2) . '/' . ltrim($poster, '/');
                if (is_file($path)) {
                    unlink($path);
                }
            }
            $_SESSION['flash_success'] = 'Lomba berhasil dihapus.';
            redirect('/admin/lomba/index.php');
        }

        $nama = trim((string) ($_POST['nama_event'] ?? ''));
        $jenis = (string) ($_POST['jenis_pendaftaran'] ?? '');
        $deskripsi = trim((string) ($_POST['deskripsi'] ?? ''));
        $tanggalMulai = trim((string) ($_POST['tanggal_mulai'] ?? ''));
        $tanggalSelesai = trim((string) ($_POST['tanggal_selesai'] ?? ''));
        $lokasi = trim((string) ($_POST['lokasi'] ?? ''));
        $status = (string) ($_POST['status'] ?? '');
        $minAnggota = filter_input(INPUT_POST, 'min_anggota', FILTER_VALIDATE_INT);
        $maxAnggota = filter_input(INPUT_POST, 'max_anggota', FILTER_VALIDATE_INT);

        if ($nama === '' || !in_array($jenis, ['team', 'individual'], true)
            || !in_array($status, ['draft', 'open', 'closed', 'ongoing', 'finished'], true)
            || $minAnggota === false || $maxAnggota === false
        ) {
            throw new InvalidArgumentException('Data lomba belum lengkap atau tidak valid.');
        }
        if ($jenis === 'individual') {
            $minAnggota = 1;
            $maxAnggota = 1;
        }
        if ($minAnggota < 1 || $maxAnggota < $minAnggota) {
            throw new InvalidArgumentException('Batas anggota tidak valid.');
        }
        if ($tanggalMulai !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggalMulai)) {
            throw new InvalidArgumentException('Tanggal mulai tidak valid.');
        }
        if ($tanggalSelesai !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggalSelesai)) {
            throw new InvalidArgumentException('Tanggal selesai tidak valid.');
        }
        if ($tanggalMulai !== '' && $tanggalSelesai !== '' && $tanggalSelesai < $tanggalMulai) {
            throw new InvalidArgumentException('Tanggal selesai tidak boleh sebelum tanggal mulai.');
        }

        $poster = null;
        if (isset($_FILES['poster']) && ($_FILES['poster']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $file = $_FILES['poster'];
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('Unggah poster gagal.');
            }
            if (($file['size'] ?? 0) > 2 * 1024 * 1024) {
                throw new InvalidArgumentException('Ukuran poster maksimal 2 MB.');
            }
            $allowed = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
            ];
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file((string) $file['tmp_name']);
            if (!isset($allowed[$mime])) {
                throw new InvalidArgumentException('Poster harus berformat JPG, PNG, atau WebP.');
            }
            $uploadDir = dirname(__DIR__, 2) . '/assets/uploads/posters';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0775, true);
            }
            $filename = 'poster-' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
            if (!move_uploaded_file((string) $file['tmp_name'], $uploadDir . '/' . $filename)) {
                throw new RuntimeException('Poster tidak dapat disimpan.');
            }
            $poster = 'assets/uploads/posters/' . $filename;
        }

        if ($action === 'create') {
            $stmt = $pdo->prepare(
                'INSERT INTO events
                 (nama_event, jenis_pendaftaran, deskripsi, tanggal_mulai, tanggal_selesai, lokasi, poster, min_anggota, max_anggota, status)
                 VALUES
                 (:nama_event, :jenis_pendaftaran, :deskripsi, :tanggal_mulai, :tanggal_selesai, :lokasi, :poster, :min_anggota, :max_anggota, :status)'
            );
            $stmt->execute([
                'nama_event' => $nama,
                'jenis_pendaftaran' => $jenis,
                'deskripsi' => $deskripsi !== '' ? $deskripsi : null,
                'tanggal_mulai' => $tanggalMulai !== '' ? $tanggalMulai : null,
                'tanggal_selesai' => $tanggalSelesai !== '' ? $tanggalSelesai : null,
                'lokasi' => $lokasi !== '' ? $lokasi : null,
                'poster' => $poster,
                'min_anggota' => $minAnggota,
                'max_anggota' => $maxAnggota,
                'status' => $status,
            ]);
            $_SESSION['flash_success'] = 'Lomba berhasil ditambahkan.';
        } elseif ($action === 'update') {
            if (!$id || $id < 1) {
                throw new InvalidArgumentException('ID lomba tidak valid.');
            }
            $oldStmt = $pdo->prepare('SELECT poster FROM events WHERE id = :id');
            $oldStmt->execute(['id' => $id]);
            $oldPoster = $oldStmt->fetchColumn();

            $sql = 'UPDATE events SET
                        nama_event = :nama_event,
                        jenis_pendaftaran = :jenis_pendaftaran,
                        deskripsi = :deskripsi,
                        tanggal_mulai = :tanggal_mulai,
                        tanggal_selesai = :tanggal_selesai,
                        lokasi = :lokasi,
                        min_anggota = :min_anggota,
                        max_anggota = :max_anggota,
                        status = :status';
            $params = [
                'nama_event' => $nama,
                'jenis_pendaftaran' => $jenis,
                'deskripsi' => $deskripsi !== '' ? $deskripsi : null,
                'tanggal_mulai' => $tanggalMulai !== '' ? $tanggalMulai : null,
                'tanggal_selesai' => $tanggalSelesai !== '' ? $tanggalSelesai : null,
                'lokasi' => $lokasi !== '' ? $lokasi : null,
                'min_anggota' => $minAnggota,
                'max_anggota' => $maxAnggota,
                'status' => $status,
                'id' => $id,
            ];
            if ($poster !== null) {
                $sql .= ', poster = :poster';
                $params['poster'] = $poster;
            }
            $sql .= ' WHERE id = :id';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            if ($poster !== null && is_string($oldPoster) && $oldPoster !== '') {
                $oldPath = dirname(__DIR__, 2) . '/' . ltrim($oldPoster, '/');
                if (is_file($oldPath)) {
                    unlink($oldPath);
                }
            }
            $_SESSION['flash_success'] = 'Lomba berhasil diperbarui.';
        } else {
            throw new InvalidArgumentException('Aksi tidak dikenali.');
        }
    } catch (InvalidArgumentException $exception) {
        $_SESSION['flash_error'] = $exception->getMessage();
    } catch (PDOException $exception) {
        log_exception('Event management failed', $exception);
        $_SESSION['flash_error'] = 'Data lomba tidak dapat disimpan atau dihapus karena digunakan oleh data lain.';
    } catch (Throwable $exception) {
        log_exception('Event management failed', $exception);
        $_SESSION['flash_error'] = 'Terjadi kesalahan saat memproses lomba.';
    }
    redirect('/admin/lomba/index.php');
}

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? '');
$page = max(1, filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1);
$perPage = 10;
$offset = ($page - 1) * $perPage;

$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(nama_event LIKE :search OR lokasi LIKE :search_location)';
    $params['search'] = '%' . $search . '%';
    $params['search_location'] = '%' . $search . '%';
}
if (in_array($statusFilter, ['draft', 'open', 'closed', 'ongoing', 'finished'], true)) {
    $where[] = 'status = :status';
    $params['status'] = $statusFilter;
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$countStmt = database()->prepare('SELECT COUNT(*) FROM events' . $whereSql);
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($total / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$stmt = database()->prepare(
    'SELECT * FROM events' . $whereSql . ' ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset'
);
foreach ($params as $key => $value) {
    $stmt->bindValue(':' . $key, $value);
}
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$events = $stmt->fetchAll();
$eventSummary = database()->query(
    'SELECT COUNT(*) AS total,
            SUM(CASE WHEN jenis_pendaftaran = \'individual\' THEN 1 ELSE 0 END) AS individual,
            SUM(CASE WHEN jenis_pendaftaran = \'team\' THEN 1 ELSE 0 END) AS team,
            SUM(CASE WHEN status IN (\'open\',\'ongoing\') THEN 1 ELSE 0 END) AS active,
            SUM(CASE WHEN status = \'draft\' THEN 1 ELSE 0 END) AS draft
     FROM events'
)->fetch();

$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading">
    <div><h1>Manajemen Lomba</h1><p>Kelola kategori, status, jadwal, dan batas anggota lomba Classmeet.</p></div>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<div class="row g-3 mb-4 event-summary-grid">
    <div class="col-6 col-xl"><div class="event-summary-card"><span>Total lomba</span><strong><?= (int) $eventSummary['total'] ?></strong></div></div>
    <div class="col-6 col-xl"><div class="event-summary-card"><span>Individu</span><strong><?= (int) $eventSummary['individual'] ?></strong></div></div>
    <div class="col-6 col-xl"><div class="event-summary-card"><span>Beregu</span><strong><?= (int) $eventSummary['team'] ?></strong></div></div>
    <div class="col-6 col-xl"><div class="event-summary-card"><span>Aktif</span><strong><?= (int) $eventSummary['active'] ?></strong></div></div>
    <div class="col-6 col-xl"><div class="event-summary-card"><span>Draft</span><strong><?= (int) $eventSummary['draft'] ?></strong></div></div>
</div>

<div class="row g-3 mb-3">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-plus-circle me-1"></i> Tambah / Edit Lomba</div>
            <div class="card-body">
                <form method="post" enctype="multipart/form-data" id="eventForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" id="eventAction" value="create">
                    <input type="hidden" name="id" id="eventId" value="">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="nama_event">Nama lomba</label>
                            <input class="form-control" id="nama_event" name="nama_event" maxlength="150" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="jenis_pendaftaran">Jenis</label>
                            <select class="form-select" id="jenis_pendaftaran" name="jenis_pendaftaran" required>
                                <option value="team">Beregu</option>
                                <option value="individual">Individu</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="status">Status</label>
                            <select class="form-select" id="status" name="status" required>
                                <option value="draft">Draft</option><option value="open">Open</option>
                                <option value="closed">Closed</option><option value="ongoing">Ongoing</option>
                                <option value="finished">Finished</option>
                            </select>
                        </div>
                        <div class="col-md-3"><label class="form-label" for="min_anggota">Min. anggota</label><input class="form-control" id="min_anggota" name="min_anggota" type="number" min="1" value="1" required></div>
                        <div class="col-md-3"><label class="form-label" for="max_anggota">Max. anggota</label><input class="form-control" id="max_anggota" name="max_anggota" type="number" min="1" value="1" required></div>
                        <div class="col-md-3"><label class="form-label" for="tanggal_mulai">Tanggal mulai</label><input class="form-control" id="tanggal_mulai" name="tanggal_mulai" type="date"></div>
                        <div class="col-md-3"><label class="form-label" for="tanggal_selesai">Tanggal selesai</label><input class="form-control" id="tanggal_selesai" name="tanggal_selesai" type="date"></div>
                        <div class="col-md-6"><label class="form-label" for="lokasi">Lokasi</label><input class="form-control" id="lokasi" name="lokasi" maxlength="150"></div>
                        <div class="col-md-6"><label class="form-label" for="poster">Poster (JPG/PNG/WebP, maks. 2 MB)</label><input class="form-control" id="poster" name="poster" type="file" accept="image/jpeg,image/png,image/webp"></div>
                        <div class="col-12"><label class="form-label" for="deskripsi">Deskripsi</label><textarea class="form-control" id="deskripsi" name="deskripsi" rows="3"></textarea></div>
                    </div>
                    <div class="d-flex gap-2 mt-3">
                        <button class="btn btn-primary" type="submit"><i class="bi bi-save me-1"></i> Simpan</button>
                        <button class="btn btn-outline-secondary" type="button" id="eventReset">Batal</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <form class="card border-0 shadow-sm p-3 h-100" method="get">
            <label class="form-label" for="q">Cari lomba</label>
            <input class="form-control mb-2" id="q" name="q" value="<?= e($search) ?>" placeholder="Nama atau lokasi">
            <label class="form-label" for="statusFilter">Status</label>
            <select class="form-select mb-3" id="statusFilter" name="status">
                <option value="">Semua</option>
                <?php foreach (['draft','open','closed','ongoing','finished'] as $status): ?>
                    <option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-outline-primary w-100" type="submit"><i class="bi bi-search me-1"></i> Terapkan Filter</button>
        </form>
    </div>
</div>

<div class="table-card">
    <div class="table-card-header"><strong>Daftar Lomba</strong><span class="text-secondary small"><?= $total ?> data</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 event-management-table">
            <thead><tr><th>Nama lomba</th><th>Jenis</th><th>Batas anggota</th><th>Status</th><th>Tanggal lomba</th><th class="text-end">Aksi</th></tr></thead>
            <tbody>
            <?php if (!$events): ?>
                <tr><td colspan="6" class="text-center py-4 text-secondary">Belum ada lomba.</td></tr>
            <?php endif; ?>
            <?php foreach ($events as $event): ?>
                <?php
                $statusClasses = [
                    'draft' => 'text-bg-secondary',
                    'open' => 'text-bg-success',
                    'closed' => 'text-bg-warning',
                    'ongoing' => 'text-bg-primary',
                    'finished' => 'text-bg-dark',
                ];
                ?>
                <tr>
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            <?php if (!empty($event['poster'])): ?><img class="poster-thumb" src="<?= e(base_url($event['poster'])) ?>" alt="Poster lomba"><?php endif; ?>
                            <div><strong><?= e($event['nama_event']) ?></strong><div class="small text-secondary"><?= e($event['lokasi'] ?: '-') ?></div></div>
                        </div>
                    </td>
                    <td><span class="badge <?= $event['jenis_pendaftaran'] === 'team' ? 'text-bg-info' : 'text-bg-light border text-dark' ?>"><?= $event['jenis_pendaftaran'] === 'team' ? 'Beregu' : 'Individu' ?></span></td>
                    <td><span class="event-member-limit"><?= (int) $event['min_anggota'] ?>–<?= (int) $event['max_anggota'] ?></span><span class="small text-secondary ms-1">orang</span></td>
                    <td><span class="badge <?= e($statusClasses[$event['status']] ?? 'text-bg-secondary') ?>"><?= e(ucfirst($event['status'])) ?></span></td>
                    <td class="small"><?= $event['tanggal_mulai'] ? e(date('d/m/Y', strtotime($event['tanggal_mulai']))) : '-' ?><?= $event['tanggal_selesai'] ? ' – ' . e(date('d/m/Y', strtotime($event['tanggal_selesai']))) : '' ?></td>
                    <td class="text-end text-nowrap">
                        <button class="btn btn-sm btn-outline-secondary event-detail" type="button"
                            data-nama="<?= e($event['nama_event']) ?>"
                            data-jenis="<?= $event['jenis_pendaftaran'] === 'team' ? 'Beregu' : 'Individu' ?>"
                            data-status="<?= e(ucfirst($event['status'])) ?>"
                            data-anggota="<?= (int) $event['min_anggota'] ?>–<?= (int) $event['max_anggota'] ?> orang"
                            data-tanggal="<?= $event['tanggal_mulai'] ? e(date('d/m/Y', strtotime($event['tanggal_mulai']))) . ($event['tanggal_selesai'] ? ' – ' . e(date('d/m/Y', strtotime($event['tanggal_selesai']))) : '') : '-' ?>"
                            data-lokasi="<?= e($event['lokasi'] ?: '-') ?>"
                            data-deskripsi="<?= e($event['deskripsi'] ?: 'Tidak ada deskripsi.') ?>"
                            title="Detail">
                            <i class="bi bi-eye"></i>
                        </button>
                        <button class="btn btn-sm btn-outline-primary event-edit" type="button"
                            data-id="<?= (int) $event['id'] ?>" data-nama="<?= e($event['nama_event']) ?>"
                            data-jenis="<?= e($event['jenis_pendaftaran']) ?>" data-status="<?= e($event['status']) ?>"
                            data-min="<?= (int) $event['min_anggota'] ?>" data-max="<?= (int) $event['max_anggota'] ?>"
                            data-mulai="<?= e($event['tanggal_mulai'] ?: '') ?>" data-selesai="<?= e($event['tanggal_selesai'] ?: '') ?>"
                            data-lokasi="<?= e($event['lokasi'] ?: '') ?>" data-deskripsi="<?= e($event['deskripsi'] ?: '') ?>">
                            <i class="bi bi-pencil"></i>
                        </button>
                        <button class="btn btn-sm btn-outline-danger event-delete" type="button" data-id="<?= (int) $event['id'] ?>" data-name="<?= e($event['nama_event']) ?>"><i class="bi bi-trash"></i><span class="visually-hidden">Hapus</span></button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<div class="modal fade" id="detailEventModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5" id="detailEventTitle">Detail Lomba</h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
        <div class="modal-body">
            <dl class="row mb-0 small">
                <dt class="col-sm-4">Nama Lomba</dt><dd class="col-sm-8" id="detEventNama"></dd>
                <dt class="col-sm-4">Jenis</dt><dd class="col-sm-8" id="detEventJenis"></dd>
                <dt class="col-sm-4">Status</dt><dd class="col-sm-8" id="detEventStatus"></dd>
                <dt class="col-sm-4">Batas Anggota</dt><dd class="col-sm-8" id="detEventAnggota"></dd>
                <dt class="col-sm-4">Tanggal</dt><dd class="col-sm-8" id="detEventTanggal"></dd>
                <dt class="col-sm-4">Lokasi</dt><dd class="col-sm-8" id="detEventLokasi"></dd>
                <dt class="col-sm-4">Deskripsi</dt><dd class="col-sm-8" id="detEventDeskripsi"></dd>
            </dl>
        </div>
        <div class="modal-footer"><button class="btn btn-secondary" type="button" data-bs-dismiss="modal">Tutup</button></div>
    </div></div>
</div>
<div class="modal fade" id="deleteEventModal" tabindex="-1" aria-labelledby="deleteEventTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5" id="deleteEventTitle">Hapus lomba?</h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
        <div class="modal-body">Lomba <strong id="deleteEventName"></strong> akan dihapus. Lomba yang masih digunakan pendaftaran atau sesi tidak dapat dihapus.</div>
        <div class="modal-footer">
            <button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Batal</button>
            <form method="post" id="deleteEventForm"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" id="deleteEventId"><button class="btn btn-danger" type="submit">Ya, hapus lomba</button></form>
        </div>
    </div></div>
</div>
<?php if ($totalPages > 1): ?>
    <nav class="mt-3"><ul class="pagination justify-content-end">
        <?php for ($p = 1; $p <= $totalPages; $p++): ?>
            <li class="page-item <?= $p === $page ? 'active' : '' ?>"><a class="page-link" href="admin/lomba/index.php?<?= http_build_query(['q'=>$search,'status'=>$statusFilter,'page'=>$p]) ?>"><?= $p ?></a></li>
        <?php endfor; ?>
    </ul></nav>
<?php endif; ?>
<script>
function syncMemberInputs() {
    var jenis = document.getElementById('jenis_pendaftaran').value;
    var minInput = document.getElementById('min_anggota');
    var maxInput = document.getElementById('max_anggota');
    if (jenis === 'individual') {
        minInput.value = 1;
        maxInput.value = 1;
        minInput.readOnly = true;
        maxInput.readOnly = true;
    } else {
        minInput.readOnly = false;
        maxInput.readOnly = false;
    }
}
document.getElementById('jenis_pendaftaran').addEventListener('change', syncMemberInputs);
syncMemberInputs();
document.querySelectorAll('.event-detail').forEach(function (button) {
    button.addEventListener('click', function () {
        document.getElementById('detEventNama').textContent = button.dataset.nama;
        document.getElementById('detEventJenis').textContent = button.dataset.jenis;
        document.getElementById('detEventStatus').textContent = button.dataset.status;
        document.getElementById('detEventAnggota').textContent = button.dataset.anggota;
        document.getElementById('detEventTanggal').textContent = button.dataset.tanggal;
        document.getElementById('detEventLokasi').textContent = button.dataset.lokasi;
        document.getElementById('detEventDeskripsi').textContent = button.dataset.deskripsi;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('detailEventModal')).show();
    });
});
document.querySelectorAll('.event-edit').forEach(function (button) {
    button.addEventListener('click', function () {
        document.getElementById('eventAction').value = 'update';
        document.getElementById('eventId').value = button.dataset.id;
        document.getElementById('nama_event').value = button.dataset.nama;
        document.getElementById('jenis_pendaftaran').value = button.dataset.jenis;
        document.getElementById('status').value = button.dataset.status;
        document.getElementById('min_anggota').value = button.dataset.min;
        document.getElementById('max_anggota').value = button.dataset.max;
        document.getElementById('tanggal_mulai').value = button.dataset.mulai;
        document.getElementById('tanggal_selesai').value = button.dataset.selesai;
        document.getElementById('lokasi').value = button.dataset.lokasi;
        document.getElementById('deskripsi').value = button.dataset.deskripsi;
        syncMemberInputs();
        document.getElementById('nama_event').scrollIntoView({behavior:'smooth', block:'center'});
    });
});
document.querySelectorAll('.event-delete').forEach(function (button) {
    button.addEventListener('click', function () {
        document.getElementById('deleteEventId').value = button.dataset.id;
        document.getElementById('deleteEventName').textContent = button.dataset.name;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('deleteEventModal')).show();
    });
});
document.getElementById('eventReset').addEventListener('click', function () {
    document.getElementById('eventForm').reset();
    document.getElementById('eventAction').value = 'create';
    document.getElementById('eventId').value = '';
    syncMemberInputs();
});
</script>
<?php
$content = ob_get_clean();
render_admin_shell('Manajemen Lomba', $content);
