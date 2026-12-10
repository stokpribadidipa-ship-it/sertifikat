<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';

require_participant();
$participantId=(int) $_SESSION['auth']['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $nama=trim((string)($_POST['nama']??''));
    $kelas=trim((string)($_POST['kelas']??''));
    $email=trim((string)($_POST['email']??''));
    $noWa=trim((string)($_POST['no_wa']??''));
    $password=(string)($_POST['password']??'');
    if ($nama==='' || $kelas==='') {
        $_SESSION['flash_error']='Nama dan kelas wajib diisi.';
        redirect('/peserta/profil.php');
    }
    if ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) {
        $_SESSION['flash_error']='Format email tidak valid.';
        redirect('/peserta/profil.php');
    }
    try {
        $sql='UPDATE participants SET nama=:nama,kelas=:kelas,email=:email,no_wa=:no_wa';
        $params=['nama'=>$nama,'kelas'=>$kelas,'email'=>$email!==''?$email:null,'no_wa'=>$noWa!==''?$noWa:null,'id'=>$participantId];
        if ($password!== '') {
            if (strlen($password)<8) throw new InvalidArgumentException('Password baru minimal 8 karakter.');
            $sql.=', password=:password';
            $params['password']=password_hash($password,PASSWORD_DEFAULT);
        }
        $sql.=' WHERE id=:id';
        $stmt=database()->prepare($sql);
        $stmt->execute($params);
        $_SESSION['auth']['name']=$nama;
        $_SESSION['flash_success']='Profil Peserta berhasil diperbarui.';
    } catch (InvalidArgumentException $exception) {
        $_SESSION['flash_error']=$exception->getMessage();
    } catch (PDOException $exception) {
        log_exception('Participant profile update failed', $exception);
        $_SESSION['flash_error']='Email mungkin sudah digunakan peserta lain.';
    }
    redirect('/peserta/profil.php');
}
$stmt=database()->prepare('SELECT * FROM participants WHERE id=:id');
$stmt->execute(['id'=>$participantId]);
$participant=$stmt->fetch();
$error=flash('flash_error');
$success=flash('flash_success');
ob_start();
?>
<div class="page-heading"><div><h1>Profil Peserta</h1><p>Perbarui data pribadi yang diizinkan.</p></div></div>
<?php if ($error): ?><div class="alert alert-danger"><?=e($error)?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?=e($success)?></div><?php endif; ?>
<div class="card border-0 shadow-sm"><div class="card-body p-4">
<form method="post"><?=csrf_field()?>
<div class="row g-3">
<div class="col-md-6"><label class="form-label" for="nama">Nama</label><input class="form-control" id="nama" name="nama" value="<?=e($participant['nama'])?>" required></div>
<div class="col-md-3"><label class="form-label">NIS</label><input class="form-control" value="<?=e($participant['nis'])?>" disabled></div>
<div class="col-md-3"><label class="form-label" for="kelas">Kelas</label><input class="form-control" id="kelas" name="kelas" value="<?=e($participant['kelas'])?>" required></div>
<div class="col-md-6"><label class="form-label" for="email">Email</label><input type="email" class="form-control" id="email" name="email" value="<?=e($participant['email']??'')?>"></div>
<div class="col-md-6"><label class="form-label" for="no_wa">No. WhatsApp</label><input class="form-control" id="no_wa" name="no_wa" value="<?=e($participant['no_wa']??'')?>"></div>
<div class="col-12"><label class="form-label" for="password">Password baru <span class="text-secondary">(kosongkan jika tidak diubah)</span></label><input type="password" class="form-control" id="password" name="password" minlength="8" autocomplete="new-password"></div>
</div>
<button class="btn btn-primary mt-3" type="submit"><i class="bi bi-save me-1"></i> Simpan Profil</button>
</form></div></div>
<?php
$content=ob_get_clean();
render_participant_shell('Profil Peserta',$content);
