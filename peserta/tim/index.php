<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

require_participant();
$participantId = (int) $_SESSION['auth']['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $teamId = filter_input(INPUT_POST, 'team_id', FILTER_VALIDATE_INT);

    try {
        if (!$teamId || $teamId < 1) {
            throw new InvalidArgumentException('Tim tidak valid.');
        }

        $pdo = database();
        $pdo->beginTransaction();

        $teamStmt = $pdo->prepare(
            'SELECT t.id, t.event_id, t.nama_tim, t.captain_id,
                    e.nama_event, e.status AS event_status, e.min_anggota, e.max_anggota
             FROM teams t
             JOIN events e ON e.id = t.event_id
             WHERE t.id = :team_id
             FOR UPDATE'
        );
        $teamStmt->execute(['team_id' => $teamId]);
        $team = $teamStmt->fetch();
        if (!$team) {
            throw new InvalidArgumentException('Tim tidak ditemukan.');
        }
        if ((int) $team['captain_id'] !== $participantId) {
            throw new RuntimeException('Hanya captain tim yang dapat mengelola tim ini.');
        }

        $countStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM team_members WHERE team_id = :team_id'
        );
        $countStmt->execute(['team_id' => $teamId]);
        $currentCount = (int) $countStmt->fetchColumn();

        if ($action === 'rename_team') {
            $namaTim = trim((string) ($_POST['nama_tim'] ?? ''));
            if ($namaTim === '' || mb_strlen($namaTim, 'UTF-8') > 150) {
                throw new InvalidArgumentException('Nama tim wajib diisi (maksimal 150 karakter).');
            }
            $upd = $pdo->prepare('UPDATE teams SET nama_tim = :nama_tim WHERE id = :id');
            $upd->execute(['nama_tim' => $namaTim, 'id' => $teamId]);
            $_SESSION['flash_success'] = 'Nama tim berhasil diperbarui.';
        } elseif ($action === 'add_member') {
            if ($currentCount >= (int) $team['max_anggota']) {
                throw new InvalidArgumentException('Jumlah anggota tim sudah mencapai batas maksimum (' . (int) $team['max_anggota'] . ' orang).');
            }
            $nis = trim((string) ($_POST['nis'] ?? ''));
            $nama = trim((string) ($_POST['nama'] ?? ''));
            $kelas = trim((string) ($_POST['kelas'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $noWa = trim((string) ($_POST['no_wa'] ?? ''));
            $memberPassword = (string) ($_POST['password'] ?? '');

            if ($nis === '') {
                throw new InvalidArgumentException('NIS anggota wajib diisi.');
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Format email anggota tidak valid.');
            }

            $existingStmt = $pdo->prepare('SELECT id, nama FROM participants WHERE nis = :nis LIMIT 1');
            $existingStmt->execute(['nis' => $nis]);
            $existing = $existingStmt->fetch();

            $createdCreds = [];
            if ($existing) {
                $memberId = (int) $existing['id'];
            } else {
                if ($nama === '' || $kelas === '') {
                    throw new InvalidArgumentException('NIS belum terdaftar; lengkapi nama dan kelas untuk membuat akun peserta baru.');
                }
                if ($memberPassword !== '' && strlen($memberPassword) < 8) {
                    throw new InvalidArgumentException('Password anggota baru minimal 8 karakter.');
                }
                if ($email !== '') {
                    $emailCheck = $pdo->prepare('SELECT id FROM participants WHERE email = :email LIMIT 1');
                    $emailCheck->execute(['email' => $email]);
                    if ($emailCheck->fetch()) {
                        throw new InvalidArgumentException('Email sudah digunakan peserta lain.');
                    }
                }
                do {
                    $kode = 'PS-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
                    $kodeCheck = $pdo->prepare('SELECT id FROM participants WHERE kode_peserta = :kode');
                    $kodeCheck->execute(['kode' => $kode]);
                } while ($kodeCheck->fetch());

                $initialPassword = $memberPassword !== '' ? $memberPassword : bin2hex(random_bytes(5));
                $createStmt = $pdo->prepare(
                    'INSERT INTO participants (kode_peserta, nama, nis, kelas, email, no_wa, password)
                     VALUES (:kode, :nama, :nis, :kelas, :email, :no_wa, :password)'
                );
                $createStmt->execute([
                    'kode' => $kode,
                    'nama' => $nama,
                    'nis' => $nis,
                    'kelas' => $kelas,
                    'email' => $email !== '' ? $email : null,
                    'no_wa' => $noWa !== '' ? $noWa : null,
                    'password' => password_hash($initialPassword, PASSWORD_DEFAULT),
                ]);
                $memberId = (int) $pdo->lastInsertId();
                $createdCreds[] = [
                    'nama' => $nama,
                    'nis' => $nis,
                    'kode_peserta' => $kode,
                    'password' => $initialPassword,
                ];
            }

            $dupTeam = $pdo->prepare(
                'SELECT id FROM team_members WHERE participant_id = :pid AND event_id = :eid LIMIT 1'
            );
            $dupTeam->execute(['pid' => $memberId, 'eid' => (int) $team['event_id']]);
            if ($dupTeam->fetch()) {
                throw new InvalidArgumentException('Peserta sudah tergabung dalam tim pada lomba ini.');
            }
            $dupReg = $pdo->prepare(
                'SELECT id FROM event_registrations WHERE participant_id = :pid AND event_id = :eid LIMIT 1'
            );
            $dupReg->execute(['pid' => $memberId, 'eid' => (int) $team['event_id']]);
            if ($dupReg->fetch()) {
                throw new InvalidArgumentException('Peserta sudah terdaftar pada lomba ini.');
            }

            $captainStatusStmt = $pdo->prepare(
                'SELECT status FROM event_registrations WHERE team_id = :tid AND participant_id = :cid LIMIT 1'
            );
            $captainStatusStmt->execute(['tid' => $teamId, 'cid' => $participantId]);
            $teamRegStatus = (string) ($captainStatusStmt->fetchColumn() ?: 'pending');
            if ($teamRegStatus !== 'pending') {
                $teamRegStatus = 'pending';
            }

            $pdo->prepare(
                'INSERT INTO event_registrations (participant_id, event_id, team_id, status)
                 VALUES (:pid, :eid, :tid, :status)'
            )->execute([
                'pid' => $memberId,
                'eid' => (int) $team['event_id'],
                'tid' => $teamId,
                'status' => $teamRegStatus,
            ]);

            $pdo->prepare(
                'INSERT INTO team_members (team_id, event_id, participant_id, role)
                 VALUES (:tid, :eid, :pid, \'member\')'
            )->execute([
                'tid' => $teamId,
                'eid' => (int) $team['event_id'],
                'pid' => $memberId,
            ]);

            if ($createdCreds) {
                $_SESSION['flash_team_credentials'] = $createdCreds;
            }
            $_SESSION['flash_success'] = 'Anggota baru berhasil ditambahkan ke tim.';
        } elseif ($action === 'remove_member') {
            $memberId = filter_input(INPUT_POST, 'member_id', FILTER_VALIDATE_INT);
            if (!$memberId || $memberId === $participantId) {
                throw new InvalidArgumentException('Captain tidak dapat dihapus dari tim.');
            }
            if ($currentCount <= (int) $team['min_anggota']) {
                throw new InvalidArgumentException('Jumlah anggota tidak boleh kurang dari batas minimum (' . (int) $team['min_anggota'] . ' orang).');
            }
            $attCheck = $pdo->prepare(
                'SELECT COUNT(*)
                 FROM attendance_logs al
                 JOIN event_sessions es ON es.id = al.event_session_id
                 WHERE al.participant_id = :pid AND es.event_id = :eid'
            );
            $attCheck->execute(['pid' => $memberId, 'eid' => (int) $team['event_id']]);
            if ((int) $attCheck->fetchColumn() > 0) {
                throw new InvalidArgumentException('Anggota tidak dapat dihapus karena sudah memiliki catatan kehadiran pada lomba ini.');
            }

            $delMember = $pdo->prepare(
                'DELETE FROM team_members WHERE team_id = :tid AND participant_id = :pid AND role = \'member\''
            );
            $delMember->execute(['tid' => $teamId, 'pid' => $memberId]);
            if (!$delMember->rowCount()) {
                throw new InvalidArgumentException('Anggota tim tidak ditemukan.');
            }
            $pdo->prepare(
                'DELETE FROM event_registrations WHERE team_id = :tid AND participant_id = :pid AND event_id = :eid'
            )->execute([
                'tid' => $teamId,
                'pid' => $memberId,
                'eid' => (int) $team['event_id'],
            ]);
            $_SESSION['flash_success'] = 'Anggota berhasil dihapus dari tim.';
        } else {
            throw new InvalidArgumentException('Aksi tim tidak dikenali.');
        }

        $pdo->commit();
    } catch (RuntimeException $exception) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        render_http_error_page(403, 'Akses ditolak', $exception->getMessage());
    } catch (InvalidArgumentException $exception) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['flash_error'] = $exception->getMessage();
    } catch (PDOException $exception) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        log_exception('Captain team management failed', $exception);
        $_SESSION['flash_error'] = 'Perubahan tim tidak dapat disimpan. Pastikan tidak ada data sertifikat/kehadiran terkait.';
    }
    redirect('/peserta/tim/index.php');
}

$stmt = database()->prepare(
    'SELECT DISTINCT t.id, t.nama_tim, t.event_id, t.captain_id, t.created_at,
            e.nama_event, e.status AS event_status, e.min_anggota, e.max_anggota,
            tm_self.role AS self_role,
            er.status AS registration_status
     FROM team_members tm_self
     JOIN teams t ON t.id = tm_self.team_id
     JOIN events e ON e.id = t.event_id
     LEFT JOIN event_registrations er
       ON er.team_id = t.id
      AND er.participant_id = tm_self.participant_id
     WHERE tm_self.participant_id = :participant_id
     ORDER BY t.created_at DESC'
);
$stmt->execute(['participant_id' => $participantId]);
$teams = $stmt->fetchAll();

$error = flash('flash_error');
$success = flash('flash_success');
$newCredentials = $_SESSION['flash_team_credentials'] ?? null;
unset($_SESSION['flash_team_credentials']);

ob_start();
?>
<div class="page-heading">
    <div><h1>Tim Saya</h1><p>Informasi tim beregu. Captain dapat mengelola nama dan anggota sesuai batas lomba.</p></div>
    <a class="btn btn-outline-primary" href="peserta/lomba/index.php"><i class="bi bi-award me-1"></i> Daftar Lomba</a>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<?php if (is_array($newCredentials) && $newCredentials): ?>
    <div class="alert alert-warning">
        <strong><i class="bi bi-key me-1"></i> Akun peserta baru berhasil dibuat</strong>
        <p class="small mb-2">Catat kredensial awal berikut untuk diberikan ke masing-masing anggota agar dapat login secara individu dan mengganti passwordnya:</p>
        <ul class="mb-0 small">
            <?php foreach ($newCredentials as $cred): ?>
                <li><strong><?= e($cred['nama']) ?></strong> (NIS <?= e($cred['nis']) ?>) — Kode Peserta: <code><?= e($cred['kode_peserta']) ?></code> · Password awal: <code><?= e($cred['password']) ?></code></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php foreach ($teams as $team): ?>
    <?php
    $isCaptain = (int) $team['captain_id'] === $participantId;
    $memberStmt = database()->prepare(
        'SELECT tm.role, tm.participant_id, p.nama, p.nis, p.kelas, p.kode_peserta, er.status AS reg_status
         FROM team_members tm
         JOIN participants p ON p.id = tm.participant_id
         LEFT JOIN event_registrations er
           ON er.team_id = tm.team_id AND er.participant_id = tm.participant_id
         WHERE tm.team_id = :team_id
         ORDER BY tm.role = \'captain\' DESC, p.nama'
    );
    $memberStmt->execute(['team_id' => (int) $team['id']]);
    $members = $memberStmt->fetchAll();
    $memberCount = count($members);
    $statusMap = [
        'pending' => 'text-bg-warning',
        'approved' => 'text-bg-success',
        'rejected' => 'text-bg-danger',
        'cancelled' => 'text-bg-secondary',
    ];
    ?>
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <strong><?= e($team['nama_tim']) ?></strong>
                <div class="small text-secondary">
                    <?= e($team['nama_event']) ?> · <?= $memberCount ?>/<?= (int) $team['max_anggota'] ?> anggota (min. <?= (int) $team['min_anggota'] ?>)
                    · Peran Anda: <strong><?= $isCaptain ? 'Captain' : 'Anggota' ?></strong>
                </div>
            </div>
            <span class="badge <?= e($statusMap[$team['registration_status'] ?? ''] ?? 'text-bg-secondary') ?>"><?= e(ucfirst((string) ($team['registration_status'] ?: 'pending'))) ?></span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr><th>Nama</th><th>NIS / Kelas</th><th>Kode Peserta</th><th>Peran</th><th>Status</th><?php if ($isCaptain): ?><th class="text-end">Aksi</th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($members as $member): ?>
                    <tr>
                        <td><?= e($member['nama']) ?></td>
                        <td><?= e($member['nis']) ?> / <?= e($member['kelas']) ?></td>
                        <td><code><?= e($member['kode_peserta']) ?></code></td>
                        <td><span class="badge <?= $member['role'] === 'captain' ? 'text-bg-primary' : 'text-bg-secondary' ?>"><?= e(ucfirst($member['role'])) ?></span></td>
                        <td><span class="badge <?= e($statusMap[$member['reg_status'] ?? ''] ?? 'text-bg-secondary') ?>"><?= e(ucfirst((string) ($member['reg_status'] ?: 'pending'))) ?></span></td>
                        <?php if ($isCaptain): ?>
                            <td class="text-end">
                                <?php if ($member['role'] !== 'captain' && $memberCount > (int) $team['min_anggota']): ?>
                                    <form method="post" class="d-inline" onsubmit="return confirm('Hapus anggota ini dari tim?')">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="remove_member">
                                        <input type="hidden" name="team_id" value="<?= (int) $team['id'] ?>">
                                        <input type="hidden" name="member_id" value="<?= (int) $member['participant_id'] ?>">
                                        <button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-person-dash"></i> Hapus</button>
                                    </form>
                                <?php elseif ($member['role'] === 'captain'): ?>
                                    <span class="small text-secondary">Ketua tim</span>
                                <?php else: ?>
                                    <span class="small text-secondary">Batas min.</span>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($isCaptain): ?>
            <div class="card-footer bg-light">
                <div class="row g-3">
                    <div class="col-lg-5">
                        <form method="post" class="d-flex gap-2 align-items-end">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="rename_team">
                            <input type="hidden" name="team_id" value="<?= (int) $team['id'] ?>">
                            <div class="flex-grow-1">
                                <label class="form-label small mb-1">Ubah nama tim</label>
                                <input class="form-control form-control-sm" name="nama_tim" value="<?= e($team['nama_tim']) ?>" maxlength="150" required>
                            </div>
                            <button class="btn btn-sm btn-outline-primary" type="submit">Simpan</button>
                        </form>
                    </div>
                    <?php if ($memberCount < (int) $team['max_anggota']): ?>
                        <div class="col-lg-7">
                            <form method="post">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="add_member">
                                <input type="hidden" name="team_id" value="<?= (int) $team['id'] ?>">
                                <div class="small fw-semibold mb-1">Tambah anggota (NIS terdaftar atau buat akun peserta baru)</div>
                                <div class="row g-2">
                                    <div class="col-sm-3"><input class="form-control form-control-sm" name="nis" placeholder="NIS *" maxlength="30" required></div>
                                    <div class="col-sm-4"><input class="form-control form-control-sm" name="nama" placeholder="Nama (jika baru)" maxlength="150"></div>
                                    <div class="col-sm-3"><input class="form-control form-control-sm" name="kelas" placeholder="Kelas (jika baru)" maxlength="50"></div>
                                    <div class="col-sm-2"><button class="btn btn-sm btn-primary w-100" type="submit"><i class="bi bi-plus"></i> Tambah</button></div>
                                </div>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
<?php if (!$teams): ?>
    <div class="card border-0 shadow-sm"><div class="card-body text-center py-5">
        <i class="bi bi-people display-5 text-secondary"></i>
        <h2 class="h5 mt-3">Belum ada keanggotaan tim</h2>
        <p class="text-secondary mb-3">Anda belum terdaftar dalam tim beregu Classmeet.</p>
        <a class="btn btn-primary" href="peserta/lomba/index.php">Jelajahi Lomba Beregu</a>
    </div></div>
<?php endif; ?>
<?php
$content = ob_get_clean();
render_participant_shell('Tim Saya', $content);
