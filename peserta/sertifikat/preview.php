<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../models/certificate.php';

require_participant();
$participantId = (int) $_SESSION['auth']['id'];
$certificateId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$certificateId) {
    render_http_error_page(404, 'Sertifikat tidak ditemukan', 'Sertifikat yang diminta tidak tersedia.');
}

$stmt = database()->prepare(
    'SELECT c.*, er.participant_id, p.nama, p.kelas, e.nama_event
     FROM certificates c
     JOIN event_registrations er ON er.id = c.registration_id
     JOIN participants p ON p.id = er.participant_id
     JOIN events e ON e.id = er.event_id
     WHERE c.id = :certificate_id
       AND er.participant_id = :participant_id
     LIMIT 1'
);
$stmt->execute([
    'certificate_id' => $certificateId,
    'participant_id' => $participantId,
]);
$certificate = $stmt->fetch();
if (!$certificate) {
    render_http_error_page(404, 'Sertifikat tidak ditemukan', 'Sertifikat yang diminta tidak tersedia atau bukan milik Anda.');
}

$progress = attendance_all_progress($participantId, 1);
if (!$progress['eligible']) {
    render_http_error_page(403, 'Sertifikat terkunci', 'Anda belum memenuhi syarat minimal lima kehadiran valid.');
}

$settings = certificate_settings();
$issuedDisplay = date('d-m-Y', strtotime((string) $certificate['tanggal_terbit']));
$html = certificate_generate_html(
    ['nama' => (string) $certificate['nama'], 'kelas' => (string) $certificate['kelas']],
    ['nama_event' => (string) $certificate['nama_event']],
    (string) $certificate['nomor_sertifikat'],
    $settings,
    $certificate['keterangan_penghargaan'] ?? null,
    $issuedDisplay
);

$toolbar = '<div class="no-print" style="background:#123E30;color:#fff;padding:10px 18px;display:flex;justify-content:space-between;align-items:center;gap:12px;font-family:sans-serif;font-size:14px;">'
    . '<div><strong>Preview Sertifikat Saya</strong> — ' . e($certificate['nomor_sertifikat']) . '</div>'
    . '<div style="display:flex;gap:8px;">'
    . '<button type="button" onclick="window.print()" style="background:#F2B544;color:#123E30;border:0;padding:7px 14px;border-radius:6px;font-weight:bold;cursor:pointer;">Cetak Sertifikat</button>'
    . '<a href="' . e(base_url('peserta/sertifikat/download.php?id=' . (int) $certificateId)) . '" style="background:#175F45;color:#fff;text-decoration:none;padding:7px 14px;border-radius:6px;border:1px solid rgba(255,255,255,.3);">Unduh PDF</a>'
    . '<a href="' . e(base_url('peserta/sertifikat/index.php')) . '" style="color:#fff;text-decoration:none;padding:7px 12px;">Kembali</a>'
    . '</div></div>'
    . '<style>@media print { .no-print { display: none !important; } body { background: #fff !important; } }</style>';

if ((string) ($_GET['print'] ?? '') === '1') {
    $toolbar .= '<script>window.addEventListener("load", function(){ window.print(); });</script>';
}

echo str_replace('<body>', '<body>' . $toolbar, $html);
