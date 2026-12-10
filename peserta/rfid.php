<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';

require_participant();
$stmt=database()->prepare('SELECT kode_peserta,rfid_uid,rfid_status FROM participants WHERE id=:id');
$stmt->execute(['id'=>(int)$_SESSION['auth']['id']]);
$participant=$stmt->fetch();
$rfidUid = (string) ($participant['rfid_uid'] ?? '');
$maskedUid = $rfidUid === ''
    ? ''
    : (strlen($rfidUid) <= 4 ? '••••' : str_repeat('*', min(12, strlen($rfidUid) - 4)) . substr($rfidUid, -4));
ob_start();
?>
<div class="page-heading"><div><h1>RFID Saya</h1><p>Informasi kartu RFID yang terhubung ke akun Anda.</p></div></div>
<div class="row g-3">
<div class="col-md-6"><div class="card border-0 shadow-sm"><div class="card-body p-4"><div class="text-secondary small">Kode Peserta</div><code class="fs-5"><?=e($participant['kode_peserta'])?></code></div></div></div>
<div class="col-md-6"><div class="card border-0 shadow-sm"><div class="card-body p-4"><div class="text-secondary small">UID RFID</div><?php if ($maskedUid !== ''):?><code class="fs-5" aria-label="UID RFID disamarkan"><?=e($maskedUid)?></code><div class="mt-2"><span class="badge <?=$participant['rfid_status']==='active'?'text-bg-success':'text-bg-secondary'?>"><?=e($participant['rfid_status']==='active'?'Aktif':'Nonaktif')?></span></div><div class="form-text mt-2">UID lengkap hanya dapat dilihat dan dikelola Admin.</div><?php else:?><span class="text-warning">Belum terdaftar</span><?php endif;?></div></div></div>
</div>
<?php
$content=ob_get_clean();
render_participant_shell('Informasi RFID',$content);
