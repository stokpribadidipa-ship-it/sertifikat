<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

require_participant();
$participantId = (int) $_SESSION['auth']['id'];

$stmt = database()->prepare(
    'SELECT e.*,
            er.id AS registration_id,
            er.status AS registration_status,
            er.team_id
     FROM events e
     LEFT JOIN event_registrations er
       ON er.event_id = e.id
      AND er.participant_id = :participant_id
     WHERE e.status IN (\'open\', \'ongoing\')
     ORDER BY e.nama_event'
);
$stmt->execute(['participant_id' => $participantId]);
$events = $stmt->fetchAll();

$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading"><div><h1>Daftar Lomba</h1><p>Pilih lomba individu atau daftarkan tim beregu.</p></div></div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="row g-3">
<?php foreach ($events as $event): ?>
    <div class="col-md-6 col-xl-4">
        <div class="card border-0 shadow-sm h-100">
            <?php if (!empty($event['poster'])): ?><img src="<?= e(base_url($event['poster'])) ?>" class="card-img-top" style="height:180px;object-fit:cover;" alt="Poster <?= e($event['nama_event']) ?>"><?php endif; ?>
            <div class="card-body d-flex flex-column">
                <div class="d-flex justify-content-between gap-2 mb-2">
                    <h2 class="h5 mb-0"><?= e($event['nama_event']) ?></h2>
                    <span class="badge text-bg-primary"><?= $event['jenis_pendaftaran'] === 'team' ? 'Beregu' : 'Individu' ?></span>
                </div>
                <p class="text-secondary small flex-grow-1"><?= e($event['deskripsi'] ?: 'Tidak ada deskripsi lomba.') ?></p>
                <div class="small mb-3">
                    <div><i class="bi bi-geo-alt me-1"></i><?= e($event['lokasi'] ?: 'Lokasi belum ditentukan') ?></div>
                    <?php if ($event['jenis_pendaftaran'] === 'team'): ?><div><i class="bi bi-people me-1"></i><?= (int) $event['min_anggota'] ?>-<?= (int) $event['max_anggota'] ?> anggota</div><?php endif; ?>
                </div>
                <?php if ($event['registration_id']): ?>
                    <button class="btn btn-outline-secondary" disabled>Sudah Terdaftar (<?= e($event['registration_status']) ?>)</button>
                <?php elseif ($event['jenis_pendaftaran'] === 'individual'): ?>
                    <form method="post" action="peserta/pendaftaran/index.php">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="register_individual">
                        <input type="hidden" name="event_id" value="<?= (int) $event['id'] ?>">
                        <button class="btn btn-primary w-100" type="submit">Daftar Individu</button>
                    </form>
                <?php else: ?>
                    <a class="btn btn-primary w-100" href="peserta/pendaftaran/daftar_tim.php?event_id=<?= (int) $event['id'] ?>">Daftar sebagai Captain</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php endforeach; ?>
<?php if (!$events): ?><div class="col-12"><div class="alert alert-info">Belum ada lomba yang terbuka untuk pendaftaran.</div></div><?php endif; ?>
</div>
<?php
$content = ob_get_clean();
render_participant_shell('Daftar Lomba', $content);
