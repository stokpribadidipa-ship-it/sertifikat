<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';

require_admin();
$adminId = (int) $_SESSION['auth']['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $nama = trim((string) ($_POST['nama'] ?? ''));
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $rfidUid = trim((string) ($_POST['rfid_uid'] ?? ''));
    $rfidStatus = (string) ($_POST['rfid_status'] ?? 'inactive');
    if ($nama === '' || $username === '') {
        $_SESSION['flash_error'] = 'Nama dan username wajib diisi.';
        redirect('/admin/profil.php');
    }
    if (!in_array($rfidStatus, ['active', 'inactive'], true)) {
        $_SESSION['flash_error'] = 'Status kartu RFID tidak valid.';
        redirect('/admin/profil.php');
    }
    if ($rfidUid !== '' && (strlen($rfidUid) > 100 || preg_match('/[\x00-\x1F\x7F]/', $rfidUid))) {
        $_SESSION['flash_error'] = 'UID RFID maksimal 100 karakter dan tidak boleh berisi karakter kontrol.';
        redirect('/admin/profil.php');
    }
    if ($rfidUid === '') {
        $rfidStatus = 'inactive';
    }
    try {
        if ($rfidUid !== '') {
            $dupParticipant = database()->prepare('SELECT id FROM participants WHERE rfid_uid = :uid LIMIT 1');
            $dupParticipant->execute(['uid' => $rfidUid]);
            if ($dupParticipant->fetch()) {
                throw new InvalidArgumentException('UID RFID sudah digunakan oleh akun peserta.');
            }
        }
        $sql = 'UPDATE admins SET nama=:nama, username=:username, rfid_uid=:rfid_uid, rfid_status=:rfid_status';
        $params = [
            'nama' => $nama,
            'username' => $username,
            'rfid_uid' => $rfidUid !== '' ? $rfidUid : null,
            'rfid_status' => $rfidStatus,
            'id' => $adminId,
        ];
        if ($password !== '') {
            $currentPassword = (string) ($_POST['current_password'] ?? '');
            $pwStmt = database()->prepare('SELECT password FROM admins WHERE id = :id LIMIT 1');
            $pwStmt->execute(['id' => $adminId]);
            $hash = (string) ($pwStmt->fetchColumn() ?: '');
            if ($currentPassword === '' || !password_verify($currentPassword, $hash)) {
                throw new InvalidArgumentException('Password saat ini wajib diisi dan harus benar untuk mengganti password.');
            }
            if (strlen($password) < 8) {
                throw new InvalidArgumentException('Password baru minimal 8 karakter.');
            }
            $sql .= ', password=:password';
            $params['password'] = password_hash($password, PASSWORD_DEFAULT);
        }
        $sql .= ' WHERE id=:id';
        $stmt = database()->prepare($sql);
        $stmt->execute($params);
        $_SESSION['auth']['name'] = $nama;
        $_SESSION['flash_success'] = 'Profil Admin berhasil diperbarui.';
    } catch (InvalidArgumentException $exception) {
        $_SESSION['flash_error'] = $exception->getMessage();
    } catch (PDOException $exception) {
        log_exception('Admin profile update failed', $exception);
        $_SESSION['flash_error'] = 'Nama atau username sudah digunakan.';
    }
    redirect('/admin/profil.php');
}

$stmt = database()->prepare('SELECT id,nama,username,rfid_uid,rfid_status FROM admins WHERE id=:id');
$stmt->execute(['id'=>$adminId]);
$admin = $stmt->fetch();
$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading"><div><h1>Profil Admin</h1><p>Perbarui identitas dan kredensial akun Admin.</p></div></div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <form method="post">
            <?= csrf_field() ?>
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label" for="nama">Nama Admin</label><input class="form-control" id="nama" name="nama" value="<?= e($admin['nama']) ?>" required></div>
                <div class="col-md-6"><label class="form-label" for="username">Username</label><input class="form-control" id="username" name="username" value="<?= e($admin['username']) ?>" required></div>
                <div class="col-md-6"><label class="form-label" for="rfid_uid">UID RFID Admin <span class="text-secondary">(opsional, untuk login RFID)</span></label><input class="form-control" id="rfid_uid" name="rfid_uid" maxlength="100" autocomplete="off" value="<?= e($admin['rfid_uid'] ?? '') ?>" placeholder="Tempelkan kartu atau kosongkan untuk melepas"></div>
                <div class="col-md-6"><label class="form-label" for="rfid_status">Status RFID Admin</label><select class="form-select" id="rfid_status" name="rfid_status"><option value="active" <?= ($admin['rfid_status'] ?? 'inactive') === 'active' ? 'selected' : '' ?>>Aktif</option><option value="inactive" <?= ($admin['rfid_status'] ?? 'inactive') !== 'active' ? 'selected' : '' ?>>Nonaktif</option></select></div>
                <div class="col-md-6"><label class="form-label" for="current_password">Password saat ini <span class="text-secondary">(wajib jika ubah password)</span></label><input class="form-control" id="current_password" name="current_password" type="password" autocomplete="current-password"></div>
                <div class="col-md-6"><label class="form-label" for="password">Password baru <span class="text-secondary">(kosongkan jika tidak diubah)</span></label><input class="form-control" id="password" name="password" type="password" minlength="8" autocomplete="new-password"></div>
            </div>
            <button class="btn btn-primary mt-3" type="submit"><i class="bi bi-save me-1"></i> Simpan Profil</button>
        </form>
    </div>
</div>
<?php
$content=ob_get_clean();
render_admin_shell('Profil Admin',$content);
