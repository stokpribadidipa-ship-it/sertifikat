<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../models/attendance.php';

require_admin();

$search = trim((string) ($_GET['q'] ?? ''));
$filter = (string) ($_GET['filter'] ?? '');
$participants = attendance_all_participants(1);
$participants = array_values(array_filter($participants, function (array $participant) use ($search, $filter): bool {
    $matchesSearch = $search === ''
        || stripos($participant['nama'], $search) !== false
        || stripos($participant['nis'], $search) !== false
        || stripos($participant['kode_peserta'], $search) !== false;
    $matchesFilter = $filter === ''
        || ($filter === 'eligible' && $participant['eligible'])
        || ($filter === 'not_eligible' && !$participant['eligible']);
    return $matchesSearch && $matchesFilter;
}));

$eligibleCount = count(array_filter($participants, fn(array $participant): bool => $participant['eligible']));
$ineligibleCount = count($participants) - $eligibleCount;

ob_start();
?>
<div class="page-heading"><div><h1>Progres Kehadiran ALL</h1><p>Total kehadiran lintas seluruh lomba berdasarkan identitas peserta.</p></div></div>
<div class="row g-3 mb-3">
    <div class="col-md-6"><div class="stat-card"><i class="bi bi-check-circle"></i><div><strong><?= $eligibleCount ?></strong><span>Memenuhi 5 Kehadiran</span></div></div></div>
    <div class="col-md-6"><div class="stat-card"><i class="bi bi-hourglass-split"></i><div><strong><?= $ineligibleCount ?></strong><span>Belum Memenuhi</span></div></div></div>
</div>
<form class="card border-0 shadow-sm p-3 mb-3" method="get">
    <div class="row g-2">
        <div class="col-md-6"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Nama, NIS, atau kode peserta"></div>
        <div class="col-md-4"><select class="form-select" name="filter"><option value="">Semua status</option><option value="eligible" <?= $filter === 'eligible' ? 'selected' : '' ?>>Memenuhi syarat</option><option value="not_eligible" <?= $filter === 'not_eligible' ? 'selected' : '' ?>>Belum memenuhi</option></select></div>
        <div class="col-md-2"><button class="btn btn-outline-primary w-100" type="submit"><i class="bi bi-search"></i> Cari</button></div>
    </div>
</form>
<div class="table-card">
    <div class="table-card-header"><strong>Progres Peserta</strong><span class="text-secondary small"><?= count($participants) ?> peserta</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Peserta</th><th>NIS / Kelas</th><th>Kode</th><th>Progres</th><th>Status</th></tr></thead>
            <tbody>
            <?php if (!$participants): ?><tr><td colspan="5" class="text-center py-4 text-secondary">Peserta tidak ditemukan.</td></tr><?php endif; ?>
            <?php foreach ($participants as $participant): ?>
                <?php $percent = min(100, (int) $participant['attendance_count'] * 20); ?>
                <tr>
                    <td><strong><?= e($participant['nama']) ?></strong></td>
                    <td><?= e($participant['nis']) ?> / <?= e($participant['kelas']) ?></td>
                    <td><code><?= e($participant['kode_peserta']) ?></code></td>
                    <td style="min-width:180px">
                        <div class="d-flex justify-content-between small mb-1"><strong><?= e($participant['progress']) ?></strong><span><?= $percent ?>%</span></div>
                        <div class="progress" role="progressbar"><div class="progress-bar <?= $participant['eligible'] ? 'bg-success' : 'bg-warning' ?>" style="width:<?= $percent ?>%"></div></div>
                    </td>
                    <td><span class="badge <?= $participant['eligible'] ? 'text-bg-success' : 'text-bg-warning' ?>"><?= e($participant['status']) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php
$content = ob_get_clean();
render_admin_shell('Progres Kehadiran ALL', $content);
