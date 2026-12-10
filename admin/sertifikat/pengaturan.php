<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../models/certificate.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $namaSekolah = trim((string) ($_POST['nama_sekolah'] ?? ''));
    $namaKepala = trim((string) ($_POST['nama_kepala_sekolah'] ?? ''));
    $namaPenanggung = trim((string) ($_POST['nama_penanggung_jawab'] ?? ''));
    if ($namaSekolah === '') {
        $_SESSION['flash_error'] = 'Nama sekolah wajib diisi.';
        redirect('/admin/sertifikat/pengaturan.php');
    }

    $settings = certificate_settings();
    $logoPath = $settings['logo_path'] ?? null;
    $signaturePath = $settings['tanda_tangan_path'] ?? null;

    foreach ([
        'logo' => 'logo_path',
        'tanda_tangan' => 'tanda_tangan_path',
    ] as $field => $column) {
        if (!isset($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $file = $_FILES[$field];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $_SESSION['flash_error'] = 'Unggah gambar sertifikat gagal.';
            redirect('/admin/sertifikat/pengaturan.php');
        }
        if (($file['size'] ?? 0) > 2 * 1024 * 1024) {
            $_SESSION['flash_error'] = 'Ukuran gambar maksimal 2 MB.';
            redirect('/admin/sertifikat/pengaturan.php');
        }
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
        if (!isset($allowed[$mime])) {
            $_SESSION['flash_error'] = 'Gambar harus berformat JPG, PNG, atau WebP.';
            redirect('/admin/sertifikat/pengaturan.php');
        }
        $directory = dirname(__DIR__, 2) . '/certificates/assets';
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        $filename = $field . '-' . bin2hex(random_bytes(6)) . '.' . $allowed[$mime];
        if (!move_uploaded_file((string) $file['tmp_name'], $directory . '/' . $filename)) {
            $_SESSION['flash_error'] = 'Gambar tidak dapat disimpan.';
            redirect('/admin/sertifikat/pengaturan.php');
        }
        $relative = 'certificates/assets/' . $filename;
        if ($column === 'logo_path') {
            $logoPath = $relative;
        } else {
            $signaturePath = $relative;
        }
    }

    $stmt = database()->prepare(
        'UPDATE certificate_settings SET
         nama_sekolah = :nama_sekolah,
         nama_kepala_sekolah = :nama_kepala_sekolah,
         nama_penanggung_jawab = :nama_penanggung_jawab,
         logo_path = :logo_path,
         tanda_tangan_path = :tanda_tangan_path
         WHERE id = 1'
    );
    $stmt->execute([
        'nama_sekolah' => $namaSekolah,
        'nama_kepala_sekolah' => $namaKepala !== '' ? $namaKepala : null,
        'nama_penanggung_jawab' => $namaPenanggung !== '' ? $namaPenanggung : null,
        'logo_path' => $logoPath,
        'tanda_tangan_path' => $signaturePath,
    ]);
    $_SESSION['flash_success'] = 'Pengaturan identitas sertifikat berhasil disimpan.';
    redirect('/admin/sertifikat/pengaturan.php');
}

$settings = certificate_settings();
$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading"><div><h1>Pengaturan Sertifikat</h1><p>Atur identitas penyelenggara, kepala sekolah, dan logo resmi sekolah dari aset proyek.</p></div></div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="alert alert-info small">Area tanda tangan dan stempel pada PDF sertifikat disediakan dalam keadaan kosong sesuai ketentuan resmi (tanpa tanda tangan, NIP, atau stempel palsu).</div>
<div class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <form method="post" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label" for="nama_sekolah">Nama sekolah</label><input class="form-control" id="nama_sekolah" name="nama_sekolah" value="<?= e($settings['nama_sekolah']) ?>" required></div>
                <div class="col-md-6"><label class="form-label" for="nama_kepala_sekolah">Nama kepala sekolah</label><input class="form-control" id="nama_kepala_sekolah" name="nama_kepala_sekolah" value="<?= e($settings['nama_kepala_sekolah'] ?? 'Agus Salim, S.Kom.') ?>" required></div>
                <div class="col-md-6"><label class="form-label" for="nama_penanggung_jawab">Nama penanggung jawab (opsional)</label><input class="form-control" id="nama_penanggung_jawab" name="nama_penanggung_jawab" value="<?= e($settings['nama_penanggung_jawab'] ?? '') ?>"></div>
                <div class="col-md-6"><label class="form-label" for="logo">Logo resmi sekolah (PNG/JPG/WebP, maks. 2 MB)</label><input class="form-control" id="logo" name="logo" type="file" accept="image/jpeg,image/png,image/webp"><?php if (!empty($settings['logo_path'])): ?><div class="form-text">Logo tersimpan: <code><?= e($settings['logo_path']) ?></code></div><?php endif; ?></div>
            </div>
            <button class="btn btn-primary mt-3" type="submit"><i class="bi bi-save me-1"></i> Simpan Pengaturan</button>
        </form>
    </div>
</div>
<?php
$content = ob_get_clean();
render_admin_shell('Pengaturan Sertifikat', $content);
