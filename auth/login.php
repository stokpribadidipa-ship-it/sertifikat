<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';

if (is_logged_in()) {
    redirect($_SESSION['auth']['type'] === 'admin' ? '/admin/dashboard.php' : '/peserta/dashboard.php');
}

$error = flash('flash_error');
$activeMethod = (string) ($_SESSION['login_method'] ?? 'credentials');
unset($_SESSION['login_method']);
if (!in_array($activeMethod, ['credentials', 'rfid'], true)) {
    $activeMethod = 'credentials';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $method = (string) ($_POST['method'] ?? '');
    $identity = trim((string) ($_POST['identity'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $uid = trim((string) ($_POST['rfid_uid'] ?? ''));
    $rateLimitIdentity = $method === 'rfid' ? 'rfid:' . strtoupper($uid) : 'credential:' . strtolower($identity);

    if (
        $method === 'credentials'
        && $identity !== ''
        && strlen($identity) <= 150
        && $password !== ''
        && strlen($password) <= 1024
    ) {
        try {
            if (auth_login_is_limited($rateLimitIdentity)) {
                $_SESSION['flash_error'] = 'Terlalu banyak percobaan masuk. Silakan coba kembali setelah 15 menit.';
                $_SESSION['login_method'] = $method;
                redirect('/auth/login.php');
            }

            $stmt = database()->prepare(
                "SELECT 'admin' AS account_type, id, nama, password, account_status
                 FROM admins WHERE username = :admin_identity
                 UNION ALL
                 SELECT 'participant' AS account_type, id, nama, password, account_status
                 FROM participants
                 WHERE kode_peserta = :participant_code OR nis = :participant_nis"
            );
            $stmt->execute([
                'admin_identity' => $identity,
                'participant_code' => $identity,
                'participant_nis' => $identity,
            ]);

            $validAccounts = [];
            foreach ($stmt->fetchAll() as $account) {
                if (
                    $account['account_status'] === 'active'
                    && password_verify($password, (string) $account['password'])
                ) {
                    $validAccounts[] = $account;
                }
            }

            if (count($validAccounts) === 1) {
                $account = $validAccounts[0];
                auth_clear_login_failures($rateLimitIdentity);
                $accountType = (string) $account['account_type'];
                login_session($accountType, (int) $account['id'], (string) $account['nama']);
                redirect($accountType === 'admin' ? '/admin/dashboard.php' : '/peserta/dashboard.php');
            }

            auth_record_login_failure($rateLimitIdentity);
        } catch (Throwable $exception) {
            log_exception('Credential login processing failed', $exception);
            $_SESSION['flash_error'] = 'Login tidak dapat diproses. Silakan coba kembali.';
            $_SESSION['login_method'] = $method;
            redirect('/auth/login.php');
        }
    } elseif (
        $method === 'rfid'
        && $uid !== ''
        && strlen($uid) <= 100
        && !preg_match('/[\x00-\x1F\x7F]/', $uid)
    ) {
        try {
            if (auth_login_is_limited($rateLimitIdentity)) {
                $_SESSION['flash_error'] = 'Terlalu banyak percobaan masuk. Silakan coba kembali setelah 15 menit.';
                $_SESSION['login_method'] = $method;
                redirect('/auth/login.php');
            }

            $stmt = database()->prepare(
                "SELECT 'admin' AS account_type, id, nama
                 FROM admins
                 WHERE rfid_uid = :admin_uid
                   AND rfid_status = 'active'
                   AND account_status = 'active'
                 UNION ALL
                 SELECT 'participant' AS account_type, id, nama
                 FROM participants
                 WHERE rfid_uid = :participant_uid
                   AND rfid_status = 'active'
                   AND account_status = 'active'"
            );
            $stmt->execute([
                'admin_uid' => $uid,
                'participant_uid' => $uid,
            ]);
            $matchedAccounts = $stmt->fetchAll();
            if (count($matchedAccounts) === 1) {
                $account = $matchedAccounts[0];
                $accountType = (string) $account['account_type'];
                auth_clear_login_failures($rateLimitIdentity);
                login_session($accountType, (int) $account['id'], (string) $account['nama']);
                redirect($accountType === 'admin' ? '/admin/dashboard.php' : '/peserta/dashboard.php');
            }

            auth_record_login_failure($rateLimitIdentity);
        } catch (Throwable $exception) {
            log_exception('RFID login processing failed', $exception);
            $_SESSION['flash_error'] = 'Login tidak dapat diproses. Silakan coba kembali.';
            $_SESSION['login_method'] = $method;
            redirect('/auth/login.php');
        }
    }

    app_log('warning', 'Authentication failed', ['method' => $method === 'rfid' ? 'rfid' : 'credentials']);
    $_SESSION['flash_error'] = 'Identitas atau password salah, atau kartu RFID tidak aktif.';
    $_SESSION['login_method'] = $method === 'rfid' ? 'rfid' : 'credentials';
    redirect('/auth/login.php');
}

render_header('Login');
?>
<main class="auth-page d-flex align-items-center py-5">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-5 col-md-8">
                <div class="card shadow-sm border-0 auth-card">
                    <div class="card-body p-4 p-md-5">
                        <div class="text-center mb-4">
                            <div class="brand-mark mx-auto mb-3"><i class="bi bi-trophy"></i></div>
                            <h1 class="h4 fw-bold mb-1">EVENT SCHOOL</h1>
                            <p class="text-secondary mb-0">Classmeet SMK PGRI 2 Ponorogo</p>
                        </div>
                        <?php if ($error): ?>
                            <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
                        <?php endif; ?>
                        <ul class="nav nav-pills nav-fill login-method-tabs mb-4" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link <?= $activeMethod === 'credentials' ? 'active' : '' ?>" id="credentials-tab" data-bs-toggle="pill" data-bs-target="#credentials-panel" type="button" role="tab" aria-controls="credentials-panel" aria-selected="<?= $activeMethod === 'credentials' ? 'true' : 'false' ?>">
                                    <i class="bi bi-person-lock me-1"></i> Username &amp; Password
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link <?= $activeMethod === 'rfid' ? 'active' : '' ?>" id="rfid-tab" data-bs-toggle="pill" data-bs-target="#rfid-panel" type="button" role="tab" aria-controls="rfid-panel" aria-selected="<?= $activeMethod === 'rfid' ? 'true' : 'false' ?>">
                                    <i class="bi bi-credit-card-2-front me-1"></i> Kartu RFID
                                </button>
                            </li>
                        </ul>
                        <div class="tab-content">
                            <section class="tab-pane fade <?= $activeMethod === 'credentials' ? 'show active' : '' ?>" id="credentials-panel" role="tabpanel" aria-labelledby="credentials-tab" tabindex="0">
                                <form method="post">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="method" value="credentials">
                                    <div class="mb-3">
                                        <label class="form-label" for="identity">Username / Kode Peserta / NIS</label>
                                        <input class="form-control" id="identity" name="identity" maxlength="150" autocomplete="username" required>
                                    </div>
                                    <div class="mb-4">
                                        <label class="form-label" for="password">Password</label>
                                        <div class="input-group">
                                            <input type="password" class="form-control" id="password" name="password" autocomplete="current-password" required>
                                            <button class="btn btn-outline-secondary" type="button" id="toggle-password" aria-label="Tampilkan password" aria-pressed="false">
                                                <i class="bi bi-eye" aria-hidden="true"></i>
                                            </button>
                                        </div>
                                    </div>
                                    <button class="btn btn-primary w-100" type="submit">
                                        <i class="bi bi-box-arrow-in-right me-1"></i> Masuk
                                    </button>
                                </form>
                            </section>
                            <section class="tab-pane fade <?= $activeMethod === 'rfid' ? 'show active' : '' ?>" id="rfid-panel" role="tabpanel" aria-labelledby="rfid-tab" tabindex="0">
                                <form method="post" id="rfid-login-form" autocomplete="off">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="method" value="rfid">
                                    <div class="rfid-login-prompt text-center mb-3">
                                        <i class="bi bi-credit-card-2-front display-4 text-success" aria-hidden="true"></i>
                                        <p class="fw-semibold mt-2 mb-1">Tempelkan kartu RFID pada reader</p>
                                        <p class="text-secondary small mb-0">Reader keyboard-HID dapat mengirim UID melalui kolom berikut dan mengakhiri input dengan Enter.</p>
                                        <div class="rfid-scan-status mt-3" id="rfid-scan-status" role="status" aria-live="polite">
                                            <span class="spinner-border spinner-border-sm text-success" aria-hidden="true"></span>
                                            <span><?= $error && $activeMethod === 'rfid' ? 'Kartu tidak dapat diverifikasi. Silakan coba kembali.' : 'Menunggu kartu RFID.' ?></span>
                                        </div>
                                    </div>
                                    <label class="form-label" for="rfid-login-uid">UID kartu</label>
                                    <input class="form-control mb-3" id="rfid-login-uid" name="rfid_uid" maxlength="100" autocomplete="off" aria-describedby="rfid-login-help" required>
                                    <div class="form-text mb-4" id="rfid-login-help">Hanya kartu RFID aktif milik Admin atau Peserta yang dapat digunakan. UID tidak ditampilkan dalam pesan login.</div>
                                    <button class="btn btn-primary w-100" type="submit">
                                        <i class="bi bi-wifi me-1"></i> Masuk dengan RFID
                                    </button>
                                </form>
                            </section>
                        </div>
                        <p class="text-center text-secondary small mt-4 mb-0">
                            Peserta belum memiliki akun?
                            <a href="auth/register.php">Daftar akun</a>
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>
<script>
(() => {
    const password = document.getElementById('password');
    const toggle = document.getElementById('toggle-password');
    const rfidTab = document.getElementById('rfid-tab');
    const rfidInput = document.getElementById('rfid-login-uid');
    const rfidForm = document.getElementById('rfid-login-form');
    const rfidStatus = document.getElementById('rfid-scan-status');

    toggle.addEventListener('click', () => {
        const visible = password.type === 'password';
        password.type = visible ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', visible ? 'true' : 'false');
        toggle.setAttribute('aria-label', visible ? 'Sembunyikan password' : 'Tampilkan password');
        toggle.querySelector('i').className = visible ? 'bi bi-eye-slash' : 'bi bi-eye';
    });

    rfidTab.addEventListener('shown.bs.tab', () => rfidInput.focus());
    rfidInput.addEventListener('input', () => {
        rfidStatus.querySelector('span:last-child').textContent = rfidInput.value
            ? 'Kartu terdeteksi. Tekan Enter untuk memverifikasi.'
            : 'Menunggu kartu RFID.';
    });
    rfidForm.addEventListener('submit', () => {
        rfidStatus.querySelector('span:last-child').textContent = 'Memeriksa kartu RFID.';
    });
})();
</script>
<?php render_footer(); ?>
