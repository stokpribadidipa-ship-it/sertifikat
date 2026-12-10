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
        if ($action === 'toggle') {
            if (!$id || $id < 1) {
                throw new InvalidArgumentException('ID lokasi tidak valid.');
            }
            $active = filter_input(INPUT_POST, 'is_active', FILTER_VALIDATE_INT);
            if (!in_array($active, [0, 1], true)) {
                throw new InvalidArgumentException('Status lokasi tidak valid.');
            }
            $stmt = $pdo->prepare('UPDATE event_locations SET is_active = :active WHERE id = :id');
            $stmt->execute(['active' => $active, 'id' => $id]);
            $_SESSION['flash_success'] = $active ? 'Lokasi diaktifkan.' : 'Lokasi dinonaktifkan.';
        } elseif (in_array($action, ['create', 'update'], true)) {
            $name = trim((string) ($_POST['name'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));
            if ($name === '' || mb_strlen($name, 'UTF-8') > 150) {
                throw new InvalidArgumentException('Nama lokasi wajib diisi, maksimal 150 karakter.');
            }
            if (mb_strlen($description, 'UTF-8') > 255) {
                throw new InvalidArgumentException('Keterangan lokasi maksimal 255 karakter.');
            }

            if ($action === 'create') {
                $stmt = $pdo->prepare(
                    'INSERT INTO event_locations (name, description)
                     VALUES (:name, :description)'
                );
                $stmt->execute([
                    'name' => $name,
                    'description' => $description !== '' ? $description : null,
                ]);
                $_SESSION['flash_success'] = 'Lokasi berhasil ditambahkan.';
            } else {
                if (!$id || $id < 1) {
                    throw new InvalidArgumentException('ID lokasi tidak valid.');
                }
                $stmt = $pdo->prepare(
                    'UPDATE event_locations
                     SET name = :name, description = :description
                     WHERE id = :id'
                );
                $stmt->execute([
                    'name' => $name,
                    'description' => $description !== '' ? $description : null,
                    'id' => $id,
                ]);
                $_SESSION['flash_success'] = 'Lokasi berhasil diperbarui.';
            }
        } else {
            throw new InvalidArgumentException('Aksi lokasi tidak dikenali.');
        }
    } catch (InvalidArgumentException $exception) {
        $_SESSION['flash_error'] = $exception->getMessage();
    } catch (PDOException $exception) {
        log_exception('Schedule location update failed', $exception);
        $_SESSION['flash_error'] = 'Lokasi tidak dapat disimpan. Periksa nama dan data yang masih menggunakannya.';
    } catch (Throwable $exception) {
        log_exception('Schedule location update failed', $exception);
        $_SESSION['flash_error'] = 'Terjadi kesalahan saat mengelola lokasi.';
    }

    redirect('/admin/jadwal/lokasi.php');
}

$locations = database()->query(
    'SELECT el.*,
            (SELECT COUNT(*) FROM event_sessions es WHERE es.location_id = el.id) AS session_count,
            (SELECT COUNT(*) FROM event_schedules sc WHERE sc.location_id = el.id) AS schedule_count
     FROM event_locations el
     ORDER BY el.is_active DESC, el.name'
)->fetchAll();
$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading">
    <div><h1>Lokasi Pertandingan</h1><p>Kelola lokasi yang dapat dipilih untuk jadwal dan sesi.</p></div>
    <a class="btn btn-outline-primary" href="admin/jadwal/index.php"><i class="bi bi-calendar-week me-1"></i> Kembali ke Jadwal</a>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="alert alert-info">
    Lokasi yang sudah ada berasal dari sesi sebelumnya. Tambahkan lokasi baru hanya jika Admin telah memastikan nama resminya.
</div>
<div class="row g-3">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-semibold">Tambah / Edit Lokasi</div>
            <div class="card-body">
                <form method="post" id="locationForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" id="locationAction" value="create">
                    <input type="hidden" name="id" id="locationId">
                    <label class="form-label" for="locationName">Nama lokasi</label>
                    <input class="form-control mb-3" id="locationName" name="name" maxlength="150" required>
                    <label class="form-label" for="locationDescription">Keterangan</label>
                    <textarea class="form-control" id="locationDescription" name="description" rows="3" maxlength="255"></textarea>
                    <div class="d-flex gap-2 mt-3">
                        <button class="btn btn-primary" type="submit"><i class="bi bi-save me-1"></i> Simpan</button>
                        <button class="btn btn-outline-secondary" type="button" id="locationReset">Batal</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="table-card">
            <div class="table-card-header"><strong>Daftar Lokasi</strong><span class="text-secondary small"><?= count($locations) ?> lokasi</span></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Nama</th><th>Status</th><th>Terpakai</th><th class="text-end">Aksi</th></tr></thead>
                    <tbody>
                    <?php if (!$locations): ?><tr><td colspan="4" class="text-center py-4 text-secondary">Belum ada lokasi. Tambahkan lokasi yang sudah dikonfirmasi Admin.</td></tr><?php endif; ?>
                    <?php foreach ($locations as $location): ?>
                        <tr>
                            <td><strong><?= e($location['name']) ?></strong><?php if ($location['description']): ?><div class="small text-secondary"><?= e($location['description']) ?></div><?php endif; ?></td>
                            <td><span class="badge <?= $location['is_active'] ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $location['is_active'] ? 'Aktif' : 'Nonaktif' ?></span></td>
                            <td class="small"><?= (int) $location['schedule_count'] ?> jadwal · <?= (int) $location['session_count'] ?> sesi</td>
                            <td class="text-end text-nowrap">
                                <button class="btn btn-sm btn-outline-primary location-edit" type="button"
                                    data-id="<?= (int) $location['id'] ?>"
                                    data-name="<?= e($location['name']) ?>"
                                    data-description="<?= e($location['description'] ?? '') ?>">
                                    <i class="bi bi-pencil"></i><span class="visually-hidden">Edit</span>
                                </button>
                                <form method="post" class="d-inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle">
                                    <input type="hidden" name="id" value="<?= (int) $location['id'] ?>">
                                    <input type="hidden" name="is_active" value="<?= $location['is_active'] ? 0 : 1 ?>">
                                    <button class="btn btn-sm <?= $location['is_active'] ? 'btn-outline-secondary' : 'btn-outline-success' ?>" type="submit">
                                        <i class="bi <?= $location['is_active'] ? 'bi-pause-circle' : 'bi-play-circle' ?>"></i>
                                        <span class="visually-hidden"><?= $location['is_active'] ? 'Nonaktifkan' : 'Aktifkan' ?></span>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<script>
document.querySelectorAll('.location-edit').forEach(function (button) {
    button.addEventListener('click', function () {
        document.getElementById('locationAction').value = 'update';
        document.getElementById('locationId').value = button.dataset.id;
        document.getElementById('locationName').value = button.dataset.name;
        document.getElementById('locationDescription').value = button.dataset.description;
        document.getElementById('locationName').scrollIntoView({behavior: 'smooth', block: 'center'});
    });
});
document.getElementById('locationReset').addEventListener('click', function () {
    document.getElementById('locationForm').reset();
    document.getElementById('locationAction').value = 'create';
    document.getElementById('locationId').value = '';
});
</script>
<?php
$content = ob_get_clean();
render_admin_shell('Lokasi Pertandingan', $content);
