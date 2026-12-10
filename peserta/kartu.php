<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';

require_participant();
$stmt=database()->prepare('SELECT * FROM participants WHERE id=:id');
$stmt->execute(['id'=>(int)$_SESSION['auth']['id']]);
$participant=$stmt->fetch();
$rfidUid = (string) ($participant['rfid_uid'] ?? '');
$maskedUid = $rfidUid === ''
    ? ''
    : (strlen($rfidUid) <= 4 ? '••••' : str_repeat('*', min(12, strlen($rfidUid) - 4)) . substr($rfidUid, -4));
$rfidActive = $rfidUid !== '' && ($participant['rfid_status'] ?? 'inactive') === 'active';
ob_start();
?>
<div class="page-heading"><div><h1>Kartu Peserta</h1><p>Identitas peserta dan informasi kartu RFID untuk lomba Classmeet.</p></div></div>
<div class="row justify-content-center">
<div class="col-md-8 col-lg-6">
<div class="card border-0 shadow-lg overflow-hidden">
<div class="p-4 text-white" style="background:#175f45">
<div class="d-flex justify-content-between align-items-start"><div><strong>EVENT SCHOOL</strong><div class="small">Classmeet SMK PGRI 2 Ponorogo</div></div><i class="bi bi-trophy fs-2"></i></div>
</div>
<div class="card-body p-4">
<h2 class="h4"><?=e($participant['nama'])?></h2>
<div class="text-secondary mb-3"><?=e($participant['kelas'])?></div>
<div class="d-flex justify-content-between align-items-end">
<div><div class="small text-secondary">Kode Peserta</div><code class="fs-5"><?=e($participant['kode_peserta'])?></code><div class="small mt-2">NIS <?=e($participant['nis'])?></div></div>
<div class="brand-mark" style="width:72px;height:72px"><i class="bi bi-person"></i></div>
</div>
<hr class="my-3">
<div class="d-flex justify-content-between align-items-center">
<div>
<div class="small text-secondary"><i class="bi bi-credit-card-2-front me-1"></i> Kartu RFID</div>
<?php if ($maskedUid !== ''): ?>
<code><?=e($maskedUid)?></code>
<?php else: ?>
<span class="small text-secondary">Belum terdaftar</span>
<?php endif; ?>
</div>
<span class="badge <?=$rfidActive ? 'text-bg-success' : ($maskedUid !== '' ? 'text-bg-secondary' : 'text-bg-warning')?>">
<?=$rfidActive ? 'RFID Aktif' : ($maskedUid !== '' ? 'RFID Nonaktif' : 'Belum Ada Kartu')?>
</span>
</div>
</div></div></div></div>
<?php
$content=ob_get_clean();
render_participant_shell('Kartu Peserta',$content);
