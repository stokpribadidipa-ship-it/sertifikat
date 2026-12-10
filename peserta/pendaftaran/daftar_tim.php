<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

require_participant();
$participantId = (int) $_SESSION['auth']['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $eventId = filter_input(INPUT_POST, 'event_id', FILTER_VALIDATE_INT);
    $namaTim = trim((string) ($_POST['nama_tim'] ?? ''));
    $members = $_POST['members'] ?? [];
    if (!is_array($members)) {
        $members = [];
    }

    try {
        $pdo = database();
        $pdo->beginTransaction();

        $eventStmt = $pdo->prepare(
            'SELECT id, nama_event, jenis_pendaftaran, status, min_anggota, max_anggota
             FROM events WHERE id = :id LIMIT 1'
        );
        $eventStmt->execute(['id' => $eventId]);
        $event = $eventStmt->fetch();
        if (!$event || $event['jenis_pendaftaran'] !== 'team') {
            throw new InvalidArgumentException('Lomba beregu tidak ditemukan.');
        }
        if (!in_array($event['status'], ['open', 'ongoing'], true)) {
            throw new InvalidArgumentException('Pendaftaran lomba ini belum dibuka atau sudah ditutup.');
        }
        if ($namaTim === '') {
            throw new InvalidArgumentException('Nama tim wajib diisi.');
        }

        $captainStmt = $pdo->prepare(
            'SELECT id, nama, nis, kelas, email, no_wa
             FROM participants WHERE id = :id LIMIT 1'
        );
        $captainStmt->execute(['id' => $participantId]);
        $captain = $captainStmt->fetch();
        if (!$captain) {
            throw new InvalidArgumentException('Identitas captain tidak valid.');
        }

        $captainTeam = $pdo->prepare(
            'SELECT tm.id
             FROM team_members tm
             WHERE tm.participant_id = :participant_id AND tm.event_id = :event_id
             LIMIT 1'
        );
        $captainTeam->execute(['participant_id' => $participantId, 'event_id' => $eventId]);
        if ($captainTeam->fetch()) {
            throw new InvalidArgumentException('Captain sudah terdaftar pada tim lain untuk lomba ini.');
        }
        $captainRegistration = $pdo->prepare(
            'SELECT id FROM event_registrations
             WHERE participant_id = :participant_id AND event_id = :event_id
             LIMIT 1'
        );
        $captainRegistration->execute(['participant_id' => $participantId, 'event_id' => $eventId]);
        if ($captainRegistration->fetch()) {
            throw new InvalidArgumentException('Captain sudah mempunyai pendaftaran pada lomba ini.');
        }

        $normalized = [];
        $seenNis = [strtolower(trim((string) $captain['nis'])) => true];
        foreach ($members as $member) {
            $nis = trim((string) ($member['nis'] ?? ''));
            $nama = trim((string) ($member['nama'] ?? ''));
            $kelas = trim((string) ($member['kelas'] ?? ''));
            $email = trim((string) ($member['email'] ?? ''));
            $noWa = trim((string) ($member['no_wa'] ?? ''));
            $memberPassword = (string) ($member['password'] ?? '');
            if ($nis === '' && $nama === '' && $kelas === '') {
                continue;
            }
            if ($nis === '' || $nama === '' || $kelas === '') {
                throw new InvalidArgumentException('Setiap anggota wajib memiliki nama, NIS, dan kelas.');
            }
            if ($memberPassword !== '' && strlen($memberPassword) < 8) {
                throw new InvalidArgumentException('Password anggota baru minimal 8 karakter (atau kosongkan untuk dibuat otomatis).');
            }
            $nisKey = strtolower($nis);
            if (isset($seenNis[$nisKey])) {
                throw new InvalidArgumentException('NIS anggota tidak boleh didaftarkan dua kali.');
            }
            $seenNis[$nisKey] = true;
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Format email anggota tidak valid.');
            }
            $normalized[] = [
                'nis' => $nis,
                'nama' => $nama,
                'kelas' => $kelas,
                'email' => $email,
                'no_wa' => $noWa,
                'password' => $memberPassword,
            ];
        }

        $memberCount = 1 + count($normalized);
        $min = (int) $event['min_anggota'];
        $max = (int) $event['max_anggota'];
        if ($memberCount < $min || $memberCount > $max) {
            throw new InvalidArgumentException("Jumlah anggota harus {$min}-{$max} orang termasuk captain.");
        }

        $teamStmt = $pdo->prepare(
            'INSERT INTO teams (event_id, nama_tim, captain_id)
             VALUES (:event_id, :nama_tim, :captain_id)'
        );
        $teamStmt->execute([
            'event_id' => $eventId,
            'nama_tim' => $namaTim,
            'captain_id' => $participantId,
        ]);
        $teamId = (int) $pdo->lastInsertId();

        $captainRegistrationStmt = $pdo->prepare(
            'INSERT INTO event_registrations
             (participant_id, event_id, team_id, status)
             VALUES (:participant_id, :event_id, :team_id, \'pending\')'
        );
        $captainRegistrationStmt->execute([
            'participant_id' => $participantId,
            'event_id' => $eventId,
            'team_id' => $teamId,
        ]);
        $captainMemberStmt = $pdo->prepare(
            'INSERT INTO team_members (team_id, event_id, participant_id, role)
             VALUES (:team_id, :event_id, :participant_id, \'captain\')'
        );
        $captainMemberStmt->execute([
            'team_id' => $teamId,
            'event_id' => $eventId,
            'participant_id' => $participantId,
        ]);

        $createdCredentials = [];
        foreach ($normalized as $member) {
            $participantStmt = $pdo->prepare(
                'SELECT id FROM participants WHERE nis = :nis_value LIMIT 1'
            );
            $participantStmt->execute(['nis_value' => $member['nis']]);
            $participant = $participantStmt->fetch();

            if (!$participant && $member['email'] !== '') {
                $emailConflictStmt = $pdo->prepare(
                    'SELECT id FROM participants WHERE email = :email_value LIMIT 1'
                );
                $emailConflictStmt->execute(['email_value' => $member['email']]);
                if ($emailConflictStmt->fetch()) {
                    throw new InvalidArgumentException('Email ' . $member['email'] . ' sudah digunakan peserta lain.');
                }
            }

            if ($participant) {
                $memberId = (int) $participant['id'];
            } else {
                do {
                    $kode = 'PS-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
                    $kodeStmt = $pdo->prepare('SELECT id FROM participants WHERE kode_peserta = :kode');
                    $kodeStmt->execute(['kode' => $kode]);
                } while ($kodeStmt->fetch());

                $createStmt = $pdo->prepare(
                    'INSERT INTO participants
                     (kode_peserta, nama, nis, kelas, email, no_wa, password)
                     VALUES
                     (:kode, :nama, :nis, :kelas, :email, :no_wa, :password)'
                );
                $initialPassword = $member['password'] !== '' ? $member['password'] : bin2hex(random_bytes(5));
                $createStmt->execute([
                    'kode' => $kode,
                    'nama' => $member['nama'],
                    'nis' => $member['nis'],
                    'kelas' => $member['kelas'],
                    'email' => $member['email'] !== '' ? $member['email'] : null,
                    'no_wa' => $member['no_wa'] !== '' ? $member['no_wa'] : null,
                    'password' => password_hash($initialPassword, PASSWORD_DEFAULT),
                ]);
                $memberId = (int) $pdo->lastInsertId();
                $createdCredentials[] = [
                    'nama' => $member['nama'],
                    'nis' => $member['nis'],
                    'kode_peserta' => $kode,
                    'password' => $initialPassword,
                ];
            }

            $memberTeamStmt = $pdo->prepare(
                'SELECT tm.id
                 FROM team_members tm
                 WHERE tm.participant_id = :participant_id AND tm.event_id = :event_id
                 LIMIT 1'
            );
            $memberTeamStmt->execute(['participant_id' => $memberId, 'event_id' => $eventId]);
            if ($memberTeamStmt->fetch()) {
                throw new InvalidArgumentException('Satu anggota tidak boleh bergabung dengan dua tim pada lomba yang sama.');
            }
            $memberRegistrationStmt = $pdo->prepare(
                'SELECT id FROM event_registrations
                 WHERE participant_id = :participant_id AND event_id = :event_id
                 LIMIT 1'
            );
            $memberRegistrationStmt->execute(['participant_id' => $memberId, 'event_id' => $eventId]);
            if ($memberRegistrationStmt->fetch()) {
                throw new InvalidArgumentException('Satu anggota sudah mempunyai pendaftaran pada lomba yang sama.');
            }

            $registrationStmt = $pdo->prepare(
                'INSERT INTO event_registrations
                 (participant_id, event_id, team_id, status)
                 VALUES (:participant_id, :event_id, :team_id, \'pending\')'
            );
            $registrationStmt->execute([
                'participant_id' => $memberId,
                'event_id' => $eventId,
                'team_id' => $teamId,
            ]);
            $teamMemberStmt = $pdo->prepare(
                'INSERT INTO team_members (team_id, event_id, participant_id, role)
                 VALUES (:team_id, :event_id, :participant_id, \'member\')'
            );
            $teamMemberStmt->execute([
                'team_id' => $teamId,
                'event_id' => $eventId,
                'participant_id' => $memberId,
            ]);
        }

        $pdo->commit();
        $_SESSION['flash_success'] = "Tim {$namaTim} berhasil didaftarkan dan menunggu persetujuan Admin.";
        if ($createdCredentials) {
            $_SESSION['flash_team_credentials'] = $createdCredentials;
        }
        redirect('/peserta/tim/index.php');
    } catch (InvalidArgumentException $exception) {
        if (($pdo ?? null) instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['flash_error'] = $exception->getMessage();
    } catch (PDOException $exception) {
        if (($pdo ?? null) instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        log_exception('Team registration failed', $exception);
        $_SESSION['flash_error'] = 'Pendaftaran tim gagal diproses. Periksa kembali identitas atau NIS anggota.';
    }
    redirect('/peserta/pendaftaran/daftar_tim.php?event_id=' . (int) $eventId);
}

$eventId = filter_input(INPUT_GET, 'event_id', FILTER_VALIDATE_INT);
if (!$eventId) {
    $_SESSION['flash_error'] = 'Pilih lomba beregu terlebih dahulu.';
    redirect('/peserta/lomba/index.php');
}
$eventStmt = database()->prepare(
    'SELECT id, nama_event, jenis_pendaftaran, status, min_anggota, max_anggota
     FROM events WHERE id = :id LIMIT 1'
);
$eventStmt->execute(['id' => $eventId]);
$event = $eventStmt->fetch();
if (!$event || $event['jenis_pendaftaran'] !== 'team'
    || !in_array($event['status'], ['open', 'ongoing'], true)
) {
    $_SESSION['flash_error'] = 'Lomba beregu tidak tersedia untuk pendaftaran.';
    redirect('/peserta/lomba/index.php');
}

$captainStmt = database()->prepare('SELECT nama, nis, kelas FROM participants WHERE id = :id');
$captainStmt->execute(['id' => $participantId]);
$captain = $captainStmt->fetch();
$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading"><div><h1>Daftar Tim <?= e($event['nama_event']) ?></h1><p>Captain dan seluruh anggota akan memiliki identitas peserta tersendiri.</p></div></div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <form method="post" id="teamRegistrationForm">
            <?= csrf_field() ?>
            <input type="hidden" name="event_id" value="<?= (int) $event['id'] ?>">
            <div class="row g-3 mb-4">
                <div class="col-md-6"><label class="form-label" for="nama_tim">Nama tim</label><input class="form-control" id="nama_tim" name="nama_tim" maxlength="150" required></div>
                <div class="col-md-6"><label class="form-label">Jumlah anggota</label><input class="form-control" value="<?= (int) $event['min_anggota'] ?>-<?= (int) $event['max_anggota'] ?> orang termasuk captain" disabled></div>
            </div>
            <h2 class="h5">Captain</h2>
            <div class="alert alert-light border">
                <strong><?= e($captain['nama']) ?></strong>
                <span class="text-secondary ms-2">NIS <?= e($captain['nis']) ?> | <?= e($captain['kelas']) ?></span>
            </div>
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h2 class="h5 mb-0">Anggota Lain</h2>
                <button class="btn btn-sm btn-outline-primary" type="button" id="addMember"><i class="bi bi-plus"></i> Tambah Anggota</button>
            </div>
            <div id="memberRows" class="d-grid gap-3"></div>
            <button class="btn btn-primary mt-4" type="submit"><i class="bi bi-send me-1"></i> Daftarkan Tim</button>
        </form>
    </div>
</div>
<template id="memberTemplate">
    <div class="border rounded p-3 member-row">
        <div class="d-flex justify-content-between mb-2"><strong>Anggota</strong><button class="btn btn-sm btn-outline-danger remove-member" type="button"><i class="bi bi-trash"></i></button></div>
        <div class="row g-2">
            <div class="col-md-4"><label class="form-label">Nama lengkap</label><input class="form-control" name="members[INDEX][nama]" maxlength="150" required></div>
            <div class="col-md-2"><label class="form-label">NIS</label><input class="form-control" name="members[INDEX][nis]" maxlength="30" required></div>
            <div class="col-md-2"><label class="form-label">Kelas</label><input class="form-control" name="members[INDEX][kelas]" maxlength="50" required></div>
            <div class="col-md-4"><label class="form-label">Email</label><input class="form-control" name="members[INDEX][email]" type="email"></div>
            <div class="col-md-6"><label class="form-label">No. WhatsApp</label><input class="form-control" name="members[INDEX][no_wa]" maxlength="20"></div>
            <div class="col-md-6"><label class="form-label">Password awal akun baru <span class="text-secondary small">(opsional, min. 8 karakter)</span></label><input class="form-control" name="members[INDEX][password]" type="password" minlength="8" autocomplete="new-password" placeholder="Kosongkan untuk dibuat otomatis"></div>
        </div>
    </div>
</template>
<script>
var memberIndex = 0;
function addMemberRow() {
    var template = document.getElementById('memberTemplate').innerHTML.replaceAll('INDEX', memberIndex++);
    var container = document.getElementById('memberRows');
    container.insertAdjacentHTML('beforeend', template);
}
document.getElementById('addMember').addEventListener('click', addMemberRow);
addMemberRow();
document.getElementById('memberRows').addEventListener('click', function (event) {
    var button = event.target.closest('.remove-member');
    if (button) button.closest('.member-row').remove();
});
</script>
<?php
$content = ob_get_clean();
render_participant_shell('Daftar Tim', $content);
