<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';

if (is_logged_in()) {
    redirect($_SESSION['auth']['type'] === 'admin' ? '/admin/dashboard.php' : '/peserta/dashboard.php');
}

$error = flash('flash_error');
$success = flash('flash_success');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $nama = trim((string) ($_POST['nama'] ?? ''));
    $nis = trim((string) ($_POST['nis'] ?? ''));
    $kelas = trim((string) ($_POST['kelas'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $noWa = trim((string) ($_POST['no_wa'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($nama === '' || $nis === '' || $kelas === '' || $password === '' || strlen($password) < 8) {
        $_SESSION['flash_error'] = 'Nama, NIS, kelas, dan password (minimal 8 karakter) wajib diisi.';
        redirect('/auth/register.php');
    }
    if (mb_strlen($nama, 'UTF-8') > 150 || mb_strlen($nis, 'UTF-8') > 30
        || mb_strlen($kelas, 'UTF-8') > 50 || mb_strlen($email, 'UTF-8') > 150
        || mb_strlen($noWa, 'UTF-8') > 20 || strlen($password) > 1024
    ) {
        $_SESSION['flash_error'] = 'Panjang data melebihi batas yang diizinkan.';
        redirect('/auth/register.php');
    }

    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $_SESSION['flash_error'] = 'Format email tidak valid.';
        redirect('/auth/register.php');
    }

    try {
        $pdo = database();
        $pdo->beginTransaction();

        $checkNis = $pdo->prepare(
            'SELECT id FROM participants WHERE nis = :nis_value OR kode_peserta = :kode_value LIMIT 1'
        );
        $checkNis->execute(['nis_value' => $nis, 'kode_value' => $nis]);
        if ($checkNis->fetch()) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = 'NIS sudah terdaftar.';
            redirect('/auth/register.php');
        }
        if ($email !== '') {
            $checkEmail = $pdo->prepare(
                'SELECT id FROM participants WHERE email = :email_value LIMIT 1'
            );
            $checkEmail->execute(['email_value' => $email]);
            if ($checkEmail->fetch()) {
                $pdo->rollBack();
                $_SESSION['flash_error'] = 'Email sudah terdaftar.';
                redirect('/auth/register.php');
            }
        }

        do {
            $kode = 'PS-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $exists = $pdo->prepare('SELECT id FROM participants WHERE kode_peserta = :kode');
            $exists->execute(['kode' => $kode]);
        } while ($exists->fetch());

        $stmt = $pdo->prepare(
            'INSERT INTO participants
             (kode_peserta, nama, nis, kelas, email, no_wa, password)
             VALUES
             (:kode, :nama, :nis, :kelas, :email, :no_wa, :password)'
        );
        $stmt->execute([
            'kode' => $kode,
            'nama' => $nama,
            'nis' => $nis,
            'kelas' => $kelas,
            'email' => $email !== '' ? $email : null,
            'no_wa' => $noWa !== '' ? $noWa : null,
            'password' => password_hash($password, PASSWORD_DEFAULT),
        ]);

        $id = (int) $pdo->lastInsertId();
        $pdo->commit();
        login_session('participant', $id, $nama);
        $_SESSION['flash_success'] = 'Registrasi berhasil. Kode peserta Anda: ' . $kode;
        redirect('/peserta/dashboard.php');
    } catch (PDOException $exception) {
        if (database()->inTransaction()) {
            database()->rollBack();
        }
        log_exception('Participant registration failed', $exception);
        $_SESSION['flash_error'] = 'Pendaftaran gagal. Periksa kembali NIS atau email.';
        redirect('/auth/register.php');
    }
}

render_header('Registrasi Peserta');
?>
<main class="auth-page d-flex align-items-center py-5">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-xl-7 col-lg-8">
                <div class="card shadow-sm border-0 auth-card">
                    <div class="card-body p-4 p-md-5">
                        <div class="text-center mb-4">
                            <h1 class="h4 fw-bold mb-1">Registrasi Peserta</h1>
                            <p class="text-secondary mb-0">EVENT SCHOOL - Classmeet SMK PGRI 2 Ponorogo</p>
                        </div>
                        <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
                        <?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
                        <form method="post" novalidate>
                            <?= csrf_field() ?>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label" for="nama">Nama lengkap</label>
                                    <input class="form-control" id="nama" name="nama" maxlength="150" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label" for="nis">NIS</label>
                                    <input class="form-control" id="nis" name="nis" maxlength="30" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label" for="kelas">Kelas</label>
                                    <input class="form-control" id="kelas" name="kelas" maxlength="50" placeholder="Contoh: XI RPL 1" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label" for="email">Email</label>
                                    <input type="email" class="form-control" id="email" name="email" maxlength="150">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label" for="no_wa">No. WhatsApp</label>
                                    <input class="form-control" id="no_wa" name="no_wa" maxlength="20">
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="password">Password</label>
                                    <div class="input-group">
                                        <input type="password" class="form-control" id="password" name="password" minlength="8" autocomplete="new-password" required>
                                        <button class="btn btn-outline-secondary" type="button" id="toggle-reg-password" aria-label="Tampilkan password"><i class="bi bi-eye"></i></button>
                                    </div>
                                    <div class="form-text">Minimal 8 karakter.</div>
                                </div>
                            </div>
                            <button class="btn btn-primary w-100 mt-4" type="submit">Daftar sebagai Peserta</button>
                        </form>
                        <p class="text-center small mt-4 mb-0"><a href="auth/login.php">Sudah punya akun? Masuk</a></p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>
<script>
(() => {
    const pw = document.getElementById('password');
    const btn = document.getElementById('toggle-reg-password');
    if (pw && btn) {
        btn.addEventListener('click', () => {
            const visible = pw.type === 'password';
            pw.type = visible ? 'text' : 'password';
            btn.querySelector('i').className = visible ? 'bi bi-eye-slash' : 'bi bi-eye';
        });
    }
})();
</script>
<?php render_footer(); ?>
