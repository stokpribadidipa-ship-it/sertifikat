<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

require_participant();
$participantId = (int) $_SESSION['auth']['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $eventId = filter_input(INPUT_POST, 'event_id', FILTER_VALIDATE_INT);

    if ($action !== 'register_individual' || !$eventId) {
        $_SESSION['flash_error'] = 'Permintaan pendaftaran tidak valid.';
        redirect('/peserta/lomba/index.php');
    }

    try {
        $pdo = database();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'SELECT id, jenis_pendaftaran, status
             FROM events
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $eventId]);
        $event = $stmt->fetch();
        if (!$event || $event['jenis_pendaftaran'] !== 'individual') {
            throw new InvalidArgumentException('Lomba individu tidak ditemukan.');
        }
        if (!in_array($event['status'], ['open', 'ongoing'], true)) {
            throw new InvalidArgumentException('Pendaftaran lomba ini belum dibuka atau sudah ditutup.');
        }

        $exists = $pdo->prepare(
            'SELECT id FROM event_registrations
             WHERE participant_id = :participant_id AND event_id = :event_id
             LIMIT 1'
        );
        $exists->execute(['participant_id' => $participantId, 'event_id' => $eventId]);
        if ($exists->fetch()) {
            throw new InvalidArgumentException('Peserta sudah terdaftar pada lomba ini.');
        }

        $insert = $pdo->prepare(
            'INSERT INTO event_registrations
             (participant_id, event_id, team_id, status)
             VALUES
             (:participant_id, :event_id, NULL, \'pending\')'
        );
        $insert->execute(['participant_id' => $participantId, 'event_id' => $eventId]);
        $pdo->commit();
        $_SESSION['flash_success'] = 'Pendaftaran lomba individu berhasil dikirim dan menunggu persetujuan Admin.';
    } catch (InvalidArgumentException $exception) {
        if (database()->inTransaction()) {
            database()->rollBack();
        }
        $_SESSION['flash_error'] = $exception->getMessage();
    } catch (PDOException $exception) {
        if (database()->inTransaction()) {
            database()->rollBack();
        }
        log_exception('Individual registration failed', $exception);
        $_SESSION['flash_error'] = 'Pendaftaran lomba gagal diproses.';
    }
    redirect('/peserta/pendaftaran/index.php');
}

$stmt = database()->prepare(
    'SELECT er.*, e.nama_event, e.jenis_pendaftaran, e.lokasi, t.nama_tim
     FROM event_registrations er
     JOIN events e ON e.id = er.event_id
     LEFT JOIN teams t ON t.id = er.team_id
     WHERE er.participant_id = :participant_id
     ORDER BY er.registered_at DESC'
);
$stmt->execute(['participant_id' => $participantId]);
$registrations = $stmt->fetchAll();

$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading"><div><h1>Pendaftaran Saya</h1><p>Riwayat pendaftaran lomba individu dan beregu.</p></div><a class="btn btn-primary" href="peserta/lomba/index.php"><i class="bi bi-plus-circle me-1"></i> Daftar Lomba</a></div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="table-card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Lomba</th><th>Jenis</th><th>Tim</th><th>Status</th><th>Tanggal</th></tr></thead>
            <tbody>
            <?php if (!$registrations): ?><tr><td colspan="5" class="text-center py-4 text-secondary">Belum ada pendaftaran lomba.</td></tr><?php endif; ?>
            <?php foreach ($registrations as $registration): ?>
                <tr>
                    <td><strong><?= e($registration['nama_event']) ?></strong><div class="small text-secondary"><?= e($registration['lokasi'] ?: '-') ?></div></td>
                    <td><?= $registration['jenis_pendaftaran'] === 'team' ? 'Beregu' : 'Individu' ?></td>
                    <td><?= e($registration['nama_tim'] ?: '-') ?></td>
                    <td><span class="badge text-bg-secondary"><?= e($registration['status']) ?></span></td>
                    <td class="small"><?= e(date('d-m-Y H:i', strtotime($registration['registered_at']))) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php
$content = ob_get_clean();
render_participant_shell('Pendaftaran Saya', $content);
