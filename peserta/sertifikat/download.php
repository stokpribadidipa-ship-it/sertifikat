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
    'SELECT c.*, er.participant_id, p.nama
     FROM certificates c
     JOIN event_registrations er ON er.id = c.registration_id
     JOIN participants p ON p.id = er.participant_id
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

$root = dirname(__DIR__, 2);
$file = $root . '/' . str_replace('/', DIRECTORY_SEPARATOR, (string) $certificate['file_pdf']);
if (!is_file($file) || !str_starts_with(realpath($file), realpath($root) . DIRECTORY_SEPARATOR)) {
    render_http_error_page(404, 'File sertifikat tidak ditemukan', 'File sertifikat tidak tersedia.');
}

$safeName = preg_replace('/[^A-Za-z0-9_-]+/', '_', trim((string) $certificate['nama']));
$safeNumber = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $certificate['nomor_sertifikat']);
$downloadFilename = 'Sertifikat_' . trim($safeName, '_') . '_' . trim($safeNumber, '-') . '.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $downloadFilename . '"');
header('Content-Length: ' . filesize($file));
header('X-Content-Type-Options: nosniff');
readfile($file);
