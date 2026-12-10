<?php

declare(strict_types=1);

require_once __DIR__ . '/attendance.php';

if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

function certificate_settings(): array
{
    $row = database()->query(
        'SELECT * FROM certificate_settings ORDER BY id LIMIT 1'
    )->fetch();
    $defaults = [
        'nama_sekolah' => 'SMK PGRI 2 Ponorogo',
        'nama_kepala_sekolah' => 'Agus Salim, S.Kom.',
        'nama_penanggung_jawab' => null,
        'logo_path' => null,
        'tanda_tangan_path' => null,
    ];
    if (!$row) {
        return $defaults;
    }
    if (trim((string) ($row['nama_kepala_sekolah'] ?? '')) === '') {
        $row['nama_kepala_sekolah'] = 'Agus Salim, S.Kom.';
    }
    return $row;
}

function certificate_number(PDO $pdo): string
{
    $year = date('Y');
    $maxStmt = $pdo->prepare(
        'SELECT nomor_sertifikat FROM certificates
         WHERE nomor_sertifikat LIKE :prefix
         ORDER BY id DESC LIMIT 1'
    );
    $maxStmt->execute(['prefix' => 'CLASSMEET/' . $year . '/%']);
    $last = (string) ($maxStmt->fetchColumn() ?: '');
    $sequence = 0;
    if (preg_match('/CLASSMEET\/\d{4}\/(\d+)$/', $last, $matches)) {
        $sequence = (int) $matches[1];
    } else {
        $countStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM certificates WHERE nomor_sertifikat LIKE :prefix'
        );
        $countStmt->execute(['prefix' => 'CLASSMEET/' . $year . '/%']);
        $sequence = (int) $countStmt->fetchColumn();
    }

    do {
        $sequence++;
        $number = 'CLASSMEET/' . $year . '/' . str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
        $check = $pdo->prepare(
            'SELECT id FROM certificates WHERE nomor_sertifikat = :number LIMIT 1'
        );
        $check->execute(['number' => $number]);
    } while ($check->fetch());
    return $number;
}

function certificate_generate_html(
    array $participant,
    array $event,
    string $certificateNumber,
    array $settings,
    ?string $awardNote = null,
    ?string $issuedDate = null
): string {
    $logoHtml = '';
    $logoRel = !empty($settings['logo_path']) ? ltrim((string) $settings['logo_path'], '/') : 'assets/img/logo-sterida.png';
    $logoFile = realpath(dirname(__DIR__) . '/' . $logoRel) ?: (realpath(dirname(__DIR__) . '/assets/img/logo-sterida.png') ?: '');
    if ($logoFile !== '' && is_file($logoFile)) {
        $ext = strtolower(pathinfo($logoFile, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            default => 'image/png',
        };
        $data = file_get_contents($logoFile);
        if ($data !== false) {
            $logoHtml = '<img src="data:' . $mime . ';base64,' . base64_encode($data) . '" class="logo" alt="Logo SMK PGRI 2 Ponorogo">';
        }
    } else {
        error_log('Certificate logo file not found: ' . dirname(__DIR__) . '/' . $logoRel);
    }

    $schoolName = trim((string) ($settings['nama_sekolah'] ?? '')) ?: 'SMK PGRI 2 Ponorogo';
    $principal = trim((string) ($settings['nama_kepala_sekolah'] ?? '')) ?: 'Agus Salim, S.Kom.';
    $issued = $issuedDate ?: date('d-m-Y');
    $award = trim((string) ($awardNote ?? ''));

    $awardBlock = $award !== ''
        ? '<div class="award">Keterangan Penghargaan: <strong>' . e($award) . '</strong></div>'
        : '';

    return '<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<style>
@page { size: A4 landscape; margin: 10mm; }
* { box-sizing: border-box; }
body {
    margin: 0;
    font-family: DejaVu Sans, sans-serif;
    color: #1F2937;
    background: #FFFFFF;
}
.outer-frame {
    width: 100%;
    height: 188mm;
    background: #FFFFFF;
    border: 3.5pt solid #123F32;
    padding: 3mm;
}
.inner-frame {
    width: 100%;
    height: 180mm;
    border: 1.5pt solid #F4BD45;
    padding: 9mm 16mm 8mm;
    text-align: center;
    background: #FFFFFF;
}
.brand-row {
    margin-bottom: 2mm;
}
.logo {
    max-width: 16mm;
    max-height: 16mm;
    width: auto;
    height: auto;
    margin-bottom: 1.5mm;
}
.brand-app {
    font-size: 11pt;
    font-weight: bold;
    color: #123F32;
    letter-spacing: 2pt;
    text-transform: uppercase;
}
.school {
    font-size: 9pt;
    font-weight: bold;
    color: #1B4D3E;
    letter-spacing: 1.2pt;
    text-transform: uppercase;
    margin-top: 0.5mm;
}
.gold-divider {
    width: 68mm;
    height: 1.2mm;
    background: #F4BD45;
    margin: 2.5mm auto 3mm;
}
h1 {
    margin: 1mm 0 0.5mm;
    font-family: DejaVu Serif, serif;
    font-size: 28pt;
    letter-spacing: 4pt;
    color: #123F32;
}
.subtitle {
    font-size: 10pt;
    letter-spacing: 2pt;
    color: #1B4D3E;
    font-weight: bold;
    text-transform: uppercase;
}
.presented {
    margin-top: 4mm;
    font-size: 10pt;
    color: #64748B;
}
.name {
    display: inline-block;
    min-width: 130mm;
    margin: 2mm 0 1.5mm;
    padding-bottom: 1.5mm;
    border-bottom: 1.8pt solid #F4BD45;
    font-size: 21pt;
    font-weight: bold;
    color: #123F32;
}
.class-info {
    font-size: 10pt;
    color: #64748B;
}
.competition {
    margin-top: 3.5mm;
    font-size: 10.5pt;
    line-height: 1.5;
    color: #1F2937;
}
.competition strong {
    font-size: 14pt;
    color: #1B4D3E;
}
.award {
    margin-top: 2.5mm;
    display: inline-block;
    padding: 1.5mm 6mm;
    border: 1pt solid #F4BD45;
    background: #F4F7F5;
    color: #123F32;
    font-size: 9.5pt;
}
.footer-table {
    width: 100%;
    margin-top: 12mm;
    border-collapse: collapse;
}
.footer-left {
    width: 55%;
    text-align: left;
    vertical-align: bottom;
    font-size: 8.5pt;
    color: #64748B;
    line-height: 1.6;
}
.footer-left strong {
    color: #1F2937;
}
.footer-right {
    width: 45%;
    text-align: center;
    vertical-align: bottom;
    font-size: 9.5pt;
    color: #1F2937;
}
.sign-title {
    font-size: 9pt;
    color: #64748B;
    margin-bottom: 1.5mm;
}
.sign-stamp-area {
    height: 15mm;
    width: 68mm;
    margin: 0 auto 1.5mm;
    border-bottom: 1pt solid #123F32;
}
.sign-name {
    font-weight: bold;
    color: #123F32;
    font-size: 10pt;
}
</style>
</head>
<body>
<div class="outer-frame">
  <div class="inner-frame">
    <div class="brand-row">
      ' . $logoHtml . '
      <div class="brand-app">EVENT SCHOOL</div>
      <div class="school">CLASSMEET ' . e($schoolName) . '</div>
    </div>
    <div class="gold-divider"></div>
    <h1>SERTIFIKAT</h1>
    <div class="subtitle">PENGHARGAAN DAN PARTISIPASI</div>
    <div class="presented">Diberikan kepada</div>
    <div class="name">' . e($participant['nama']) . '</div>
    <div class="class-info">Kelas ' . e($participant['kelas']) . ' &bull; Kode Peserta: ' . e($participant['kode_peserta']) . '</div>
    <div class="competition">
      Atas partisipasinya dalam kegiatan Classmeet ' . e($schoolName) . ' pada cabang lomba<br>
      <strong>' . e($event['nama_event']) . '</strong>
    </div>
    ' . $awardBlock . '
    <table class="footer-table">
      <tr>
        <td class="footer-left">
          <div><strong>Nomor Sertifikat:</strong> ' . e($certificateNumber) . '</div>
          <div><strong>Tanggal Penerbitan:</strong> ' . e($issued) . '</div>
        </td>
        <td class="footer-right">
          <div class="sign-title">Ponorogo, ' . e($issued) . '<br>Kepala ' . e($schoolName) . '</div>
          <div class="sign-stamp-area"></div>
          <div class="sign-name">' . e($principal) . '</div>
        </td>
      </tr>
    </table>
  </div>
</div>
</body>
</html>';
}

function certificate_issue(int $registrationId, ?string $awardNote = null): array
{
    $pdo = database();
    $pdo->beginTransaction();
    $createdFile = null;

    try {
        $stmt = $pdo->prepare(
            'SELECT er.id, er.participant_id, er.status AS registration_status,
                    er.event_id, p.nama, p.kelas, p.kode_peserta, e.nama_event
             FROM event_registrations er
             JOIN participants p ON p.id = er.participant_id
             JOIN events e ON e.id = er.event_id
             WHERE er.id = :registration_id
             LIMIT 1'
        );
        $stmt->execute(['registration_id' => $registrationId]);
        $registration = $stmt->fetch();
        if (!$registration) {
            throw new InvalidArgumentException('Pendaftaran tidak ditemukan.');
        }
        if ($registration['registration_status'] !== 'approved') {
            throw new InvalidArgumentException('Sertifikat hanya dapat diterbitkan untuk pendaftaran yang sudah disetujui Admin.');
        }

        $existing = $pdo->prepare(
            'SELECT id, nomor_sertifikat, keterangan_penghargaan, file_pdf
             FROM certificates WHERE registration_id = :registration_id LIMIT 1'
        );
        $existing->execute(['registration_id' => $registrationId]);
        if ($existingCertificate = $existing->fetch()) {
            $pdo->rollBack();
            return [
                'success' => true,
                'already_exists' => true,
                'certificate' => $existingCertificate,
            ];
        }

        $progress = attendance_all_progress((int) $registration['participant_id'], 1, (int) $registration['event_id']);
        if (!$progress['eligible']) {
            throw new InvalidArgumentException(
                'Sertifikat terkunci. Peserta baru memiliki ' . $progress['progress'] . ' kehadiran; minimal 1/1.'
            );
        }

        $cleanAward = trim((string) ($awardNote ?? ''));
        if (mb_strlen($cleanAward, 'UTF-8') > 255) {
            throw new InvalidArgumentException('Keterangan penghargaan maksimal 255 karakter.');
        }
        $cleanAwardValue = $cleanAward !== '' ? $cleanAward : null;

        $number = certificate_number($pdo);
        $issuedDateSql = date('Y-m-d');
        $issuedDateDisplay = date('d-m-Y');
        $settings = certificate_settings();
        $html = certificate_generate_html(
            [
                'nama' => (string) $registration['nama'],
                'kelas' => (string) $registration['kelas'],
            ],
            ['nama_event' => (string) $registration['nama_event']],
            $number,
            $settings,
            $cleanAwardValue,
            $issuedDateDisplay
        );

        $autoloader = dirname(__DIR__) . '/vendor/autoload.php';
        if (!is_file($autoloader)) {
            throw new RuntimeException('Dompdf belum terpasang melalui Composer.');
        }
        require_once $autoloader;

        $options = new Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $dompdf = new Dompdf\Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        $pdfDirectory = dirname(__DIR__) . '/certificates/pdfs';
        if (!is_dir($pdfDirectory)) {
            mkdir($pdfDirectory, 0775, true);
        }
        $filename = 'certificate-' . (int) $registration['participant_id'] . '-' . $registrationId . '-' . bin2hex(random_bytes(5)) . '.pdf';
        $createdFile = $pdfDirectory . '/' . $filename;
        file_put_contents($createdFile, $dompdf->output());

        $relativeFile = 'certificates/pdfs/' . $filename;
        $insert = $pdo->prepare(
            'INSERT INTO certificates
             (registration_id, nomor_sertifikat, keterangan_penghargaan, tanggal_terbit, file_pdf)
             VALUES
             (:registration_id, :nomor_sertifikat, :keterangan_penghargaan, :tanggal_terbit, :file_pdf)'
        );
        $insert->execute([
            'registration_id' => $registrationId,
            'nomor_sertifikat' => $number,
            'keterangan_penghargaan' => $cleanAwardValue,
            'tanggal_terbit' => $issuedDateSql,
            'file_pdf' => $relativeFile,
        ]);
        $certificateId = (int) $pdo->lastInsertId();
        $pdo->commit();

        return [
            'success' => true,
            'already_exists' => false,
            'certificate' => [
                'id' => $certificateId,
                'nomor_sertifikat' => $number,
                'keterangan_penghargaan' => $cleanAwardValue,
                'file_pdf' => $relativeFile,
            ],
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($createdFile !== null && is_file($createdFile)) {
            unlink($createdFile);
        }
        throw $exception;
    }
}
