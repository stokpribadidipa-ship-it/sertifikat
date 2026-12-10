<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $teamId = filter_input(INPUT_POST, 'team_id', FILTER_VALIDATE_INT);
    $participantId = filter_input(INPUT_POST, 'participant_id', FILTER_VALIDATE_INT);

    try {
        $pdo = database();
        $pdo->beginTransaction();
        if ($action === 'create_team') {
            $eventId = filter_input(INPUT_POST, 'event_id', FILTER_VALIDATE_INT);
            $namaTim = trim((string) ($_POST['nama_tim'] ?? ''));
            $captainId = filter_input(INPUT_POST, 'captain_id', FILTER_VALIDATE_INT);
            if (!$eventId || $namaTim === '' || !$captainId) {
                throw new InvalidArgumentException('Lomba, nama tim, dan captain wajib diisi.');
            }
            $evStmt = $pdo->prepare("SELECT id, jenis_pendaftaran FROM events WHERE id = :id LIMIT 1");
            $evStmt->execute(['id' => $eventId]);
            $ev = $evStmt->fetch();
            if (!$ev || $ev['jenis_pendaftaran'] !== 'team') {
                throw new InvalidArgumentException('Pilih lomba beregu yang valid.');
            }
            $dup = $pdo->prepare('SELECT id FROM event_registrations WHERE participant_id = :pid AND event_id = :eid LIMIT 1');
            $dup->execute(['pid' => $captainId, 'eid' => $eventId]);
            if ($dup->fetch()) {
                throw new InvalidArgumentException('Peserta yang dipilih sudah terdaftar pada lomba ini.');
            }
            $pdo->prepare('INSERT INTO teams (event_id, nama_tim, captain_id) VALUES (:eid, :nama, :cid)')
                ->execute(['eid' => $eventId, 'nama' => $namaTim, 'cid' => $captainId]);
            $newTeamId = (int) $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO event_registrations (participant_id, event_id, team_id, status) VALUES (:pid, :eid, :tid, 'approved')")
                ->execute(['pid' => $captainId, 'eid' => $eventId, 'tid' => $newTeamId]);
            $pdo->prepare("INSERT INTO team_members (team_id, event_id, participant_id, role) VALUES (:tid, :eid, :pid, 'captain')")
                ->execute(['tid' => $newTeamId, 'eid' => $eventId, 'pid' => $captainId]);
            $_SESSION['flash_success'] = 'Tim berhasil dibuat.';
        } else {
        if (!$teamId) {
            throw new InvalidArgumentException('Tim tidak valid.');
        }

        if ($action === 'rename_team') {
            $namaTim = trim((string) ($_POST['nama_tim'] ?? ''));
            if ($namaTim === '' || mb_strlen($namaTim, 'UTF-8') > 150) {
                throw new InvalidArgumentException('Nama tim wajib diisi.');
            }
            $pdo->prepare('UPDATE teams SET nama_tim = :nama WHERE id = :id')
                ->execute(['nama' => $namaTim, 'id' => $teamId]);
            $_SESSION['flash_success'] = 'Nama tim berhasil diperbarui.';
        } elseif ($action === 'add_member') {
            if (!$participantId) {
                throw new InvalidArgumentException('Pilih peserta yang akan ditambahkan.');
            }
            $tStmt = $pdo->prepare('SELECT event_id FROM teams WHERE id = :id LIMIT 1');
            $tStmt->execute(['id' => $teamId]);
            $eventId = (int) $tStmt->fetchColumn();
            if (!$eventId) {
                throw new InvalidArgumentException('Tim tidak ditemukan.');
            }
            $dup = $pdo->prepare('SELECT id FROM event_registrations WHERE participant_id = :pid AND event_id = :eid LIMIT 1');
            $dup->execute(['pid' => $participantId, 'eid' => $eventId]);
            if ($dup->fetch()) {
                throw new InvalidArgumentException('Peserta sudah terdaftar pada lomba ini.');
            }
            $pdo->prepare("INSERT INTO event_registrations (participant_id, event_id, team_id, status) VALUES (:pid, :eid, :tid, 'approved')")
                ->execute(['pid' => $participantId, 'eid' => $eventId, 'tid' => $teamId]);
            $pdo->prepare("INSERT INTO team_members (team_id, event_id, participant_id, role) VALUES (:tid, :eid, :pid, 'member')")
                ->execute(['tid' => $teamId, 'eid' => $eventId, 'pid' => $participantId]);
            $_SESSION['flash_success'] = 'Anggota berhasil ditambahkan ke tim.';
        } elseif ($action === 'change_captain') {
            if (!$participantId) {
                throw new InvalidArgumentException('Pilih anggota yang akan dijadikan captain.');
            }
            $tStmt = $pdo->prepare('SELECT event_id, captain_id FROM teams WHERE id = :id LIMIT 1');
            $tStmt->execute(['id' => $teamId]);
            $teamRow = $tStmt->fetch();
            if (!$teamRow) {
                throw new InvalidArgumentException('Tim tidak ditemukan.');
            }
            $oldCaptainId = (int) $teamRow['captain_id'];
            $eventId = (int) $teamRow['event_id'];
            if ($oldCaptainId === $participantId) {
                throw new InvalidArgumentException('Peserta tersebut sudah menjadi captain.');
            }
            $pdo->prepare('UPDATE teams SET captain_id = :cid WHERE id = :tid')
                ->execute(['cid' => $participantId, 'tid' => $teamId]);
            $pdo->prepare('DELETE FROM team_members WHERE team_id = :tid AND participant_id IN (:old_c, :new_c)')
                ->execute(['tid' => $teamId, 'old_c' => $oldCaptainId, 'new_c' => $participantId]);
            $pdo->prepare("INSERT INTO team_members (team_id, event_id, participant_id, role) VALUES (:tid, :eid, :pid, 'captain')")
                ->execute(['tid' => $teamId, 'eid' => $eventId, 'pid' => $participantId]);
            $pdo->prepare("INSERT INTO team_members (team_id, event_id, participant_id, role) VALUES (:tid, :eid, :pid, 'member')")
                ->execute(['tid' => $teamId, 'eid' => $eventId, 'pid' => $oldCaptainId]);
            $_SESSION['flash_success'] = 'Captain tim berhasil diubah.';
        } elseif ($action === 'remove_member') {
            if (!$participantId) {
                throw new InvalidArgumentException('Anggota tidak valid.');
            }
            $captainCheck = $pdo->prepare(
                'SELECT captain_id FROM teams WHERE id = :team_id LIMIT 1'
            );
            $captainCheck->execute(['team_id' => $teamId]);
            $captainId = $captainCheck->fetchColumn();
            if ((int) $captainId === $participantId) {
                throw new InvalidArgumentException('Captain tidak dapat dihapus langsung dari tim.');
            }
            $memberStmt = $pdo->prepare(
                'SELECT event_id FROM team_members
                 WHERE team_id = :team_id AND participant_id = :participant_id
                 LIMIT 1'
            );
            $memberStmt->execute(['team_id' => $teamId, 'participant_id' => $participantId]);
            $eventId = $memberStmt->fetchColumn();
            if (!$eventId) {
                throw new InvalidArgumentException('Anggota tidak ditemukan dalam tim.');
            }

            $pdo->prepare('DELETE FROM team_members WHERE team_id = :team_id AND participant_id = :participant_id')
                ->execute(['team_id' => $teamId, 'participant_id' => $participantId]);
            $pdo->prepare(
                'DELETE FROM event_registrations
                 WHERE team_id = :team_id AND participant_id = :participant_id AND event_id = :event_id'
            )->execute([
                'team_id' => $teamId,
                'participant_id' => $participantId,
                'event_id' => $eventId,
            ]);
            $_SESSION['flash_success'] = 'Anggota berhasil dihapus dari tim.';
        } elseif ($action === 'delete_team') {
            $eventStmt = $pdo->prepare('SELECT event_id FROM teams WHERE id = :team_id LIMIT 1');
            $eventStmt->execute(['team_id' => $teamId]);
            if (!$eventStmt->fetchColumn()) {
                throw new InvalidArgumentException('Tim tidak ditemukan.');
            }
            $pdo->prepare('DELETE FROM team_members WHERE team_id = :team_id')
                ->execute(['team_id' => $teamId]);
            $pdo->prepare('DELETE FROM event_registrations WHERE team_id = :team_id')
                ->execute(['team_id' => $teamId]);
            $delete = $pdo->prepare('DELETE FROM teams WHERE id = :team_id');
            $delete->execute(['team_id' => $teamId]);
            $_SESSION['flash_success'] = 'Tim berhasil dihapus beserta pendaftaran anggotanya.';
        } else {
            throw new InvalidArgumentException('Aksi tidak dikenali.');
        }
        }
        $pdo->commit();
    } catch (InvalidArgumentException $exception) {
        if (database()->inTransaction()) {
            database()->rollBack();
        }
        $_SESSION['flash_error'] = $exception->getMessage();
    } catch (PDOException $exception) {
        if (database()->inTransaction()) {
            database()->rollBack();
        }
        log_exception('Team management failed', $exception);
        $_SESSION['flash_error'] = 'Tim tidak dapat diubah karena masih memiliki riwayat atau sertifikat.';
    }
    redirect('/admin/tim/index.php');
}

$search = trim((string) ($_GET['q'] ?? ''));
$where = '';
$params = [];
if ($search !== '') {
    $where = ' WHERE t.nama_tim LIKE :search_tim OR e.nama_event LIKE :search_event OR p.nama LIKE :search_captain';
    $params = [
        'search_tim' => '%' . $search . '%',
        'search_event' => '%' . $search . '%',
        'search_captain' => '%' . $search . '%',
    ];
}
$sql = 'SELECT t.*, e.nama_event, p.nama AS captain_name
        FROM teams t
        JOIN events e ON e.id = t.event_id
        JOIN participants p ON p.id = t.captain_id' . $where .
        ' ORDER BY t.created_at DESC';
$stmt = database()->prepare($sql);
$stmt->execute($params);
$teams = $stmt->fetchAll();

$teamEventsOpt = database()->query("SELECT id, nama_event FROM events WHERE jenis_pendaftaran = 'team' ORDER BY nama_event")->fetchAll();
$participantsOpt = database()->query('SELECT id, nama, kode_peserta, kelas FROM participants ORDER BY nama')->fetchAll();

$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading"><div><h1>Manajemen Tim</h1><p>Buat tim, ubah nama tim, kelola captain, serta tambah/hapus anggota.</p></div></div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="card border-0 shadow-sm mb-3">
    <div class="card-header bg-white fw-semibold"><i class="bi bi-plus-circle me-1"></i> Tambah Tim Baru</div>
    <div class="card-body">
        <form method="post" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_team">
            <div class="col-md-3">
                <label class="form-label small">Lomba Beregu</label>
                <select class="form-select form-select-sm" name="event_id" required>
                    <option value="">Pilih lomba</option>
                    <?php foreach ($teamEventsOpt as $te): ?><option value="<?= (int) $te['id'] ?>"><?= e($te['nama_event']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4"><label class="form-label small">Nama Tim</label><input class="form-control form-control-sm" name="nama_tim" maxlength="150" required></div>
            <div class="col-md-3">
                <label class="form-label small">Captain</label>
                <select class="form-select form-select-sm" name="captain_id" required>
                    <option value="">Pilih captain</option>
                    <?php foreach ($participantsOpt as $po): ?><option value="<?= (int) $po['id'] ?>"><?= e($po['nama']) ?> (<?= e($po['kode_peserta']) ?>)</option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit"><i class="bi bi-plus-lg me-1"></i> Buat Tim</button></div>
        </form>
    </div>
</div>
<form class="card border-0 shadow-sm p-3 mb-3" method="get">
    <div class="row g-2"><div class="col-md-10"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Nama tim, lomba, atau captain"></div><div class="col-md-2"><button class="btn btn-outline-primary w-100" type="submit">Cari</button></div></div>
</form>
<?php foreach ($teams as $team): ?>
    <?php
    $memberStmt = database()->prepare(
        'SELECT tm.*, p.nama, p.nis, p.kelas, p.kode_peserta
         FROM team_members tm
         JOIN participants p ON p.id = tm.participant_id
         WHERE tm.team_id = :team_id
         ORDER BY tm.role = \'captain\' DESC, p.nama'
    );
    $memberStmt->execute(['team_id' => (int) $team['id']]);
    $members = $memberStmt->fetchAll();
    ?>
    <div class="card border-0 shadow-sm mb-3">
        <div class="card-header bg-white d-flex justify-content-between align-items-center">
            <div><strong><?= e($team['nama_tim']) ?></strong><div class="small text-secondary"><?= e($team['nama_event']) ?> | Captain: <?= e($team['captain_name']) ?></div></div>
            <form method="post" onsubmit="return confirm('Hapus seluruh tim ini?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete_team"><input type="hidden" name="team_id" value="<?= (int) $team['id'] ?>"><button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash"></i> Hapus Tim</button></form>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr><th>Nama</th><th>NIS / Kelas</th><th>Kode</th><th>Peran</th><th class="text-end">Aksi</th></tr></thead>
                <tbody>
                <?php foreach ($members as $member): ?>
                    <tr><td><?= e($member['nama']) ?></td><td><?= e($member['nis']) ?> / <?= e($member['kelas']) ?></td><td><code><?= e($member['kode_peserta']) ?></code></td><td><span class="badge <?= $member['role'] === 'captain' ? 'text-bg-primary' : 'text-bg-secondary' ?>"><?= e(ucfirst($member['role'])) ?></span></td><td class="text-end text-nowrap"><?php if ($member['role'] !== 'captain'): ?><form method="post" class="d-inline me-1"><?= csrf_field() ?><input type="hidden" name="action" value="change_captain"><input type="hidden" name="team_id" value="<?= (int) $team['id'] ?>"><input type="hidden" name="participant_id" value="<?= (int) $member['participant_id'] ?>"><button class="btn btn-sm btn-outline-primary" type="submit" title="Jadikan Captain"><i class="bi bi-star"></i></button></form><form method="post" class="d-inline" onsubmit="return confirm('Hapus anggota ini?')"><?= csrf_field() ?><input type="hidden" name="action" value="remove_member"><input type="hidden" name="team_id" value="<?= (int) $team['id'] ?>"><input type="hidden" name="participant_id" value="<?= (int) $member['participant_id'] ?>"><button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-person-dash"></i></button></form><?php endif; ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-footer bg-light">
            <div class="row g-2">
                <div class="col-md-6">
                    <form method="post" class="d-flex gap-2">
                        <?= csrf_field() ?><input type="hidden" name="action" value="rename_team"><input type="hidden" name="team_id" value="<?= (int) $team['id'] ?>">
                        <input class="form-control form-control-sm" name="nama_tim" value="<?= e($team['nama_tim']) ?>" maxlength="150" required>
                        <button class="btn btn-sm btn-outline-primary text-nowrap" type="submit">Ubah Nama</button>
                    </form>
                </div>
                <div class="col-md-6">
                    <form method="post" class="d-flex gap-2">
                        <?= csrf_field() ?><input type="hidden" name="action" value="add_member"><input type="hidden" name="team_id" value="<?= (int) $team['id'] ?>">
                        <select class="form-select form-select-sm" name="participant_id" required>
                            <option value="">Tambah anggota...</option>
                            <?php foreach ($participantsOpt as $po): ?><option value="<?= (int) $po['id'] ?>"><?= e($po['nama']) ?> (<?= e($po['kode_peserta']) ?>)</option><?php endforeach; ?>
                        </select>
                        <button class="btn btn-sm btn-primary text-nowrap" type="submit"><i class="bi bi-person-plus"></i> Tambah</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
<?php endforeach; ?>
<?php if (!$teams): ?><div class="alert alert-info">Belum ada tim beregu.</div><?php endif; ?>
<?php
$content = ob_get_clean();
render_admin_shell('Manajemen Tim', $content);
