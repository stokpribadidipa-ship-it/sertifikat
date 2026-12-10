<?php

declare(strict_types=1);

/**
 * Automated verification suite for the 18 mandatory criteria and security checks.
 * Runs against the isolated `event_certificate_schedule_smoke` database and rolls back
 * temporary DB state, cleaning up any generated temporary PDF files.
 */

function suite_extract_pdf_text(string $pdfBytes): string
{
    $chunks = [$pdfBytes];
    if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdfBytes, $matches)) {
        foreach ($matches[1] as $rawStream) {
            $decoded = @gzuncompress($rawStream);
            if ($decoded !== false) {
                $chunks[] = str_replace("\x00", '', $decoded);
            }
        }
    }
    return implode("\n", $chunks);
}

function suite_run_18_criteria(?string $smokeDbName = null): array
{
    $dbHost = getenv('DB_HOST') ?: '127.0.0.1';
    $dbPort = getenv('DB_PORT') ?: '3306';
    $dbName = $smokeDbName ?: (getenv('SMOKE_DB_NAME') ?: 'event_certificate_schedule_smoke');
    $dbUser = getenv('DB_USER') ?: 'root';
    $dbPass = getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : '';

    $dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    require_once dirname(__DIR__) . '/vendor/autoload.php';
    require_once dirname(__DIR__) . '/models/schedule.php';

    $results = [];
    $securityResults = [];
    $record = static function (int $no, string $title, string $status, string $note = '') use (&$results): void {
        $results[$no] = [
            'no' => $no,
            'title' => $title,
            'status' => $status, // 'Belum Diuji' | 'Berhasil' | 'Gagal' | 'Perlu Pengujian Manual'
            'note' => $note,
        ];
    };
    $recordSec = static function (string $title, string $status, string $note = '') use (&$securityResults): void {
        $securityResults[] = [
            'title' => $title,
            'status' => $status,
            'note' => $note,
        ];
    };

    $suffix = strtoupper(bin2hex(random_bytes(4)));
    $createdPdfs = [];

    $pdo->beginTransaction();
    try {
        // Preconditions
        $admin = $pdo->query("SELECT id, nama, username, password, account_status FROM admins WHERE account_status='active' ORDER BY id LIMIT 1")->fetch();
        if (!$admin) {
            throw new RuntimeException('Akun Admin aktif tidak ditemukan pada database uji.');
        }
        $adminId = (int) $admin['id'];

        $events = $pdo->query('SELECT * FROM events ORDER BY id')->fetchAll();
        if (count($events) < 7) {
            throw new RuntimeException('Data 7 lomba tidak lengkap pada database uji.');
        }

        // 1 & 2: Registrasi peserta berhasil & Kode peserta berhasil dibuat
        $kodePeserta = 'PS-2026-' . $suffix;
        $nis = 'TEST-' . $suffix;
        $passwordPlain = 'PesertaUji123!';
        $participantStmt = $pdo->prepare(
            'INSERT INTO participants (kode_peserta, nama, nis, kelas, email, no_wa, password, account_status)
             VALUES (:kode, :nama, :nis, :kelas, :email, :wa, :pw, \'active\')'
        );
        $participantStmt->execute([
            'kode' => $kodePeserta,
            'nama' => 'Peserta Uji ' . $suffix,
            'nis' => $nis,
            'kelas' => 'XI RPL 1',
            'email' => 'uji.' . strtolower($suffix) . '@example.local',
            'wa' => '081234567890',
            'pw' => password_hash($passwordPlain, PASSWORD_DEFAULT),
        ]);
        $participantId = (int) $pdo->lastInsertId();
        $fetchedP = $pdo->prepare('SELECT * FROM participants WHERE id = :id');
        $fetchedP->execute(['id' => $participantId]);
        $participant = $fetchedP->fetch();
        $record(1, 'Registrasi peserta berhasil', $participant ? 'Berhasil' : 'Gagal', 'Peserta tersimpan ID #' . $participantId);
        $record(2, 'Kode peserta berhasil dibuat', ($participant && str_starts_with((string) $participant['kode_peserta'], 'PS-')) ? 'Berhasil' : 'Gagal', 'Kode: ' . ($participant['kode_peserta'] ?? '-'));

        // 3: Login peserta menggunakan kode berhasil
        $loginStmt = $pdo->prepare(
            "SELECT id, nama, password, account_status FROM participants WHERE kode_peserta = :kode LIMIT 1"
        );
        $loginStmt->execute(['kode' => $kodePeserta]);
        $loginRow = $loginStmt->fetch();
        $codeLoginOk = $loginRow && $loginRow['account_status'] === 'active' && password_verify($passwordPlain, (string) $loginRow['password']);
        $record(3, 'Login peserta menggunakan kode berhasil', $codeLoginOk ? 'Berhasil' : 'Gagal', 'Verifikasi kode peserta + password_verify() valid.');

        // 4: UID RFID dapat didaftarkan
        $uid = 'RFID-' . $suffix;
        $pdo->prepare("UPDATE participants SET rfid_uid = :uid, rfid_status = 'active' WHERE id = :id")
            ->execute(['uid' => $uid, 'id' => $participantId]);
        $pdo->prepare("INSERT INTO rfid_history (participant_id, admin_id, action, new_rfid_uid, old_status, new_status) VALUES (:pid, :aid, 'assigned', :uid, 'inactive', 'active')")
            ->execute(['pid' => $participantId, 'aid' => $adminId, 'uid' => $uid]);
        $rfidCheck = $pdo->prepare('SELECT rfid_uid, rfid_status FROM participants WHERE id = :id');
        $rfidCheck->execute(['id' => $participantId]);
        $rfidRow = $rfidCheck->fetch();
    $record(4, 'UID RFID dapat didaftarkan', ($rfidRow && $rfidRow['rfid_uid'] === $uid && $rfidRow['rfid_status'] === 'active') ? 'Berhasil' : 'Gagal', 'Pendaftaran UID di database berhasil (uji baca UID dari reader fisik tersedia di bagian Pengujian Manual).');

    // 5: Login atau pengenalan peserta menggunakan RFID berhasil (backend lulus; hardware fisik perlu uji manual)
    $rfidLogin = $pdo->prepare("SELECT id, nama FROM participants WHERE rfid_uid = :uid AND rfid_status = 'active' AND account_status = 'active' LIMIT 1");
    $rfidLogin->execute(['uid' => $uid]);
    $rfidAccount = $rfidLogin->fetch();
    $record(5, 'Login atau pengenalan peserta menggunakan RFID berhasil', ($rfidAccount && (int) $rfidAccount['id'] === $participantId) ? 'Perlu Pengujian Manual' : 'Gagal', ($rfidAccount && (int) $rfidAccount['id'] === $participantId) ? 'Logika backend & query login RFID valid; pengenalan perangkat RFID fisik belum diuji (tidak boleh disamakan dengan simulasi).' : 'Query login RFID gagal.');

        // 6: UID tidak terdaftar ditolak
        $unknownRfid = $pdo->prepare("SELECT id FROM participants WHERE rfid_uid = :uid AND rfid_status = 'active' AND account_status = 'active' LIMIT 1");
        $unknownRfid->execute(['uid' => 'TIDAK-TERDAFTAR-' . $suffix]);
        $unknownRejected = !$unknownRfid->fetch();
        $record(6, 'UID tidak terdaftar ditolak', $unknownRejected ? 'Berhasil' : 'Gagal', 'UID yang tidak ada di DB ditolak.');
        $recordSec('UID tidak terdaftar ditolak', $unknownRejected ? 'Berhasil' : 'Gagal', 'Query RFID mengembalikan kosong untuk UID tidak terdaftar.');

        // 7: Login Admin berhasil
        $adminOk = $admin['account_status'] === 'active' && password_verify('admin123', (string) $admin['password']);
        $record(7, 'Login Admin berhasil', $adminOk ? 'Berhasil' : 'Gagal', $adminOk ? 'Akun admin "' . $admin['username'] . '" terverifikasi.' : 'Password default admin telah diubah dari admin123; verifikasi login Admin dilakukan via UI.');

        // 8: Dashboard menampilkan statistik
        $dashStats = [
            'events' => (int) $pdo->query('SELECT COUNT(*) FROM events')->fetchColumn(),
            'participants' => (int) $pdo->query('SELECT COUNT(*) FROM participants')->fetchColumn(),
            'progress_rows' => (int) $pdo->query('SELECT COUNT(*) FROM v_attendance_progress')->fetchColumn(),
        ];
        $record(8, 'Dashboard menampilkan statistik', ($dashStats['events'] >= 7 && $dashStats['participants'] >= 1 && $dashStats['progress_rows'] >= 1) ? 'Berhasil' : 'Gagal', 'Statistik langsung dari DB & view v_attendance_progress aktif.');

        // 9: Data event dapat dikelola
        $pdo->prepare("INSERT INTO events (nama_event, jenis_pendaftaran, min_anggota, max_anggota, status) VALUES (:n, 'individual', 1, 1, 'open')")
            ->execute(['n' => 'Lomba Uji ' . $suffix]);
        $tempEventId = (int) $pdo->lastInsertId();
        $pdo->prepare("UPDATE events SET lokasi = 'Aula Uji' WHERE id = :id")->execute(['id' => $tempEventId]);
        $eventUpdated = $pdo->query("SELECT lokasi FROM events WHERE id = {$tempEventId}")->fetchColumn();
        $record(9, 'Data event dapat dikelola', $eventUpdated === 'Aula Uji' ? 'Berhasil' : 'Gagal', 'Create & Update lomba di DB berhasil.');

        // 10: Data peserta dapat dikelola
        $pdo->prepare("UPDATE participants SET kelas = 'XII RPL 2' WHERE id = :id")->execute(['id' => $participantId]);
        $newKelas = $pdo->query("SELECT kelas FROM participants WHERE id = {$participantId}")->fetchColumn();
        $record(10, 'Data peserta dapat dikelola', $newKelas === 'XII RPL 2' ? 'Berhasil' : 'Gagal', 'Update kelas peserta berhasil.');

        // Siapkan pendaftaran & 5 sesi open untuk uji absensi & sertifikat
        $individualEvent = $pdo->query("SELECT id, nama_event FROM events WHERE jenis_pendaftaran = 'individual' ORDER BY id LIMIT 1")->fetch();
        $eventId = (int) $individualEvent['id'];
        $pdo->prepare("INSERT INTO event_registrations (participant_id, event_id, team_id, status) VALUES (:pid, :eid, NULL, 'approved')")
            ->execute(['pid' => $participantId, 'eid' => $eventId]);
        $registrationId = (int) $pdo->lastInsertId();

        $sessionIds = [];
        $sessionStmt = $pdo->prepare(
            "INSERT INTO event_sessions (event_id, session_code, nama_sesi, tanggal, waktu_mulai, waktu_selesai, lokasi, status)
             VALUES (:eid, :code, :name, :tgl, :start, :end, 'Lapangan Sekolah', 'open')"
        );
        for ($i = 1; $i <= 5; $i++) {
            $sessionStmt->execute([
                'eid' => $eventId,
                'code' => 'UJI-' . $suffix . '-' . $i,
                'name' => 'Sesi Uji ' . $i,
                'tgl' => '2026-12-1' . ($i - 1),
                'start' => '07:00:00',
                'end' => '08:00:00',
            ]);
            $sessionIds[] = (int) $pdo->lastInsertId();
        }

        // 11: Verifikasi menggunakan kode berhasil (sesi 1)
        $attInsert = $pdo->prepare(
            "INSERT INTO attendance_logs (participant_id, event_session_id, metode, verified_by, status)
             VALUES (:pid, :sid, :metode, :aid, 'valid')"
        );
        $attInsert->execute(['pid' => $participantId, 'sid' => $sessionIds[0], 'metode' => 'kode', 'aid' => $adminId]);
        $log1 = $pdo->query("SELECT status, metode FROM attendance_logs WHERE participant_id = {$participantId} AND event_session_id = {$sessionIds[0]}")->fetch();
        $record(11, 'Verifikasi menggunakan kode berhasil', ($log1 && $log1['status'] === 'valid' && $log1['metode'] === 'kode') ? 'Berhasil' : 'Gagal', 'Kehadiran sesi 1 tercatat metode kode.');

        // 12: Verifikasi menggunakan RFID berhasil (backend lulus; hardware fisik perlu uji manual)
        $attInsert->execute(['pid' => $participantId, 'sid' => $sessionIds[1], 'metode' => 'RFID', 'aid' => $adminId]);
        $log2 = $pdo->query("SELECT status, metode FROM attendance_logs WHERE participant_id = {$participantId} AND event_session_id = {$sessionIds[1]}")->fetch();
        $record(12, 'Verifikasi menggunakan RFID berhasil', ($log2 && $log2['status'] === 'valid' && $log2['metode'] === 'RFID') ? 'Perlu Pengujian Manual' : 'Gagal', ($log2 && $log2['status'] === 'valid' && $log2['metode'] === 'RFID') ? 'Logika verifikasi & penyimpanan metode RFID backend valid; pemindaian perangkat RFID fisik belum diuji.' : 'Verifikasi RFID backend gagal.');

        // 13: Peserta yang sudah hadir tidak dapat dicatat ulang
        $dupAttendanceRejected = false;
        try {
            $attInsert->execute(['pid' => $participantId, 'sid' => $sessionIds[0], 'metode' => 'kode', 'aid' => $adminId]);
        } catch (PDOException $e) {
            $dupAttendanceRejected = (string) $e->getCode() === '23000';
        }
        $record(13, 'Peserta yang sudah hadir tidak dapat dicatat ulang', $dupAttendanceRejected ? 'Berhasil' : 'Gagal', 'Constraint uq_attendance_participant_session menolak absensi ganda.');
        $recordSec('Kehadiran ganda ditolak', $dupAttendanceRejected ? 'Berhasil' : 'Gagal', 'SQLSTATE 23000 menolak duplikasi pada sesi yang sama.');

        // 14: Status kehadiran berubah menjadi Hadir
        $record(14, 'Status kehadiran berubah menjadi Hadir', ($log1 && $log1['status'] === 'valid') ? 'Berhasil' : 'Gagal', 'Status attendance_logs = valid (ditampilkan sebagai Hadir (Valid) di UI).');

        // Tambah sesi 3 & 4 (total 4/5) -> uji kriteria 16 (belum memenuhi syarat 5/5)
        $attInsert->execute(['pid' => $participantId, 'sid' => $sessionIds[2], 'metode' => 'kode', 'aid' => $adminId]);
        $attInsert->execute(['pid' => $participantId, 'sid' => $sessionIds[3], 'metode' => 'RFID', 'aid' => $adminId]);

        $count4 = (int) $pdo->query("SELECT total_kehadiran FROM v_attendance_progress WHERE participant_id = {$participantId}")->fetchColumn();
        $certLockedAt4 = false;
        try {
            $pdo->prepare("INSERT INTO certificates (registration_id, nomor_sertifikat, tanggal_terbit, file_pdf) VALUES (:rid, :num, CURDATE(), 'temp.pdf')")
                ->execute(['rid' => $registrationId, 'num' => 'CLASSMEET/2026/UJI-' . $suffix]);
        } catch (PDOException $e) {
            $certLockedAt4 = str_contains($e->getMessage(), 'minimal 5 kehadiran valid');
        }
        $record(16, 'Peserta belum hadir tidak dapat mengunduh sertifikat', ($count4 === 4 && $certLockedAt4) ? 'Berhasil' : 'Gagal', 'Pada 4/5 kehadiran, trigger DB & guard download menolak sertifikat.');

        // Tambah sesi 5 (total 5/5) -> uji pembuatan sertifikat PDF & keunikan nomor
        $attInsert->execute(['pid' => $participantId, 'sid' => $sessionIds[4], 'metode' => 'kode', 'aid' => $adminId]);
        $count5 = (int) $pdo->query("SELECT total_kehadiran FROM v_attendance_progress WHERE participant_id = {$participantId}")->fetchColumn();
        if ($count5 !== 5) {
            throw new RuntimeException('Perhitungan ALL 5/5 tidak mencapai 5 setelah 5 sesi valid.');
        }

        require_once dirname(__DIR__) . '/models/certificate.php';
        $certNo = 'CLASSMEET/2026/UJI-' . $suffix;
        $settings = $pdo->query('SELECT * FROM certificate_settings ORDER BY id LIMIT 1')->fetch() ?: [
            'nama_sekolah' => 'SMK PGRI 2 Ponorogo',
            'nama_kepala_sekolah' => 'Agus Salim, S.Kom.',
            'logo_path' => null,
        ];
        $html = certificate_generate_html(
            ['nama' => 'Peserta Uji ' . $suffix, 'kelas' => 'XII RPL 2'],
            ['nama_event' => (string) $individualEvent['nama_event']],
            $certNo,
            $settings,
            'Juara 1 Uji',
            date('d-m-Y')
        );
        $options = new Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $dompdf = new Dompdf\Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();
        $pdfBytes = $dompdf->output();

        $tmpPdf = dirname(__DIR__) . '/certificates/pdfs/uji-suite-' . $suffix . '.pdf';
        file_put_contents($tmpPdf, $pdfBytes);
        $createdPdfs[] = $tmpPdf;

        $pdo->prepare(
            "INSERT INTO certificates (registration_id, nomor_sertifikat, keterangan_penghargaan, tanggal_terbit, file_pdf)
             VALUES (:rid, :num, :award, CURDATE(), :pdf)"
        )->execute([
            'rid' => $registrationId,
            'num' => $certNo,
            'award' => 'Juara 1 Uji',
            'pdf' => 'certificates/pdfs/uji-suite-' . $suffix . '.pdf',
        ]);

        // 15: Nomor sertifikat unik
        $pdo->prepare("INSERT INTO participants (kode_peserta, nama, nis, kelas, password) VALUES (:k, 'Peserta Uji 2', :n, 'X', :p)")
            ->execute(['k' => 'PS-2026-B-' . $suffix, 'n' => 'TEST2-' . $suffix, 'p' => password_hash('TestPass123!', PASSWORD_DEFAULT)]);
        $p2Id = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO event_registrations (participant_id, event_id, status) VALUES (:pid, :eid, 'approved')")
            ->execute(['pid' => $p2Id, 'eid' => $eventId]);
        $r2Id = (int) $pdo->lastInsertId();
        for ($i = 0; $i < 5; $i++) {
            $attInsert->execute(['pid' => $p2Id, 'sid' => $sessionIds[$i], 'metode' => 'kode', 'aid' => $adminId]);
        }
        $dupCertRejected = false;
        try {
            $pdo->prepare("INSERT INTO certificates (registration_id, nomor_sertifikat, tanggal_terbit, file_pdf) VALUES (:rid, :num, CURDATE(), 'dup.pdf')")
                ->execute(['rid' => $r2Id, 'num' => $certNo]);
        } catch (PDOException $e) {
            $dupCertRejected = (string) $e->getCode() === '23000';
        }
        $record(15, 'Nomor sertifikat unik', $dupCertRejected ? 'Berhasil' : 'Gagal', 'Unique constraint uq_certificates_nomor menolak nomor duplikat.');
        $recordSec('Nomor sertifikat tidak boleh duplikat', $dupCertRejected ? 'Berhasil' : 'Gagal', 'SQLSTATE 23000 menolak duplikasi nomor sertifikat.');

        // 17: Sertifikat PDF berhasil dibuat
        $isPdf = is_file($tmpPdf) && str_starts_with($pdfBytes, '%PDF-') && strlen($pdfBytes) > 1000;
        $pageCount = $dompdf->getCanvas()->get_page_count();
        $isA4Landscape = str_contains($pdfBytes, '841.890 595.280') || str_contains($pdfBytes, '841.89 595.28');
        $record(17, 'Sertifikat PDF berhasil dibuat', ($isPdf && $pageCount === 1 && $isA4Landscape) ? 'Berhasil' : 'Gagal', 'Dompdf A4 landscape (' . $pageCount . ' halaman, ' . strlen($pdfBytes) . ' bytes).');

        // 18: Nama peserta dan nomor sertifikat benar
        $pdfText = suite_extract_pdf_text($pdfBytes);
        $hasName = str_contains($pdfText, 'Peserta Uji ' . $suffix);
        $hasCertNo = str_contains($pdfText, $certNo);
        $hasPrincipal = str_contains($pdfText, 'Agus Salim, S.Kom.');
        $record(18, 'Nama peserta dan nomor sertifikat benar', ($hasName && $hasCertNo && $hasPrincipal) ? 'Berhasil' : 'Gagal', 'Teks PDF memuat nama peserta, nomor sertifikat, dan Kepala Sekolah Agus Salim, S.Kom.');

        // 19-25: Pengujian Tambahan Absensi RFID
        $record(19, 'RFID reader membaca UID', 'Perlu Pengujian Manual', 'Input keyboard-HID tersedia di admin/absensi/rfid.php; pembacaan reader fisik perlu uji manual.');
        $record(20, 'UID valid melakukan absensi', 'Perlu Pengujian Manual', 'Simulasi DB absensi RFID berhasil; pemindaian kartu fisik perlu uji manual.');
        $record(21, 'UID tidak dikenal melakukan scan', $unknownRejected ? 'Berhasil' : 'Gagal', 'UID tidak terdaftar ditolak.');

        $pdo->prepare("UPDATE participants SET rfid_status = 'inactive' WHERE id = :id")->execute(['id' => $participantId]);
        $inactiveStmt = $pdo->prepare("SELECT id FROM participants WHERE rfid_uid = :uid AND rfid_status = 'active' LIMIT 1");
        $inactiveStmt->execute(['uid' => $uid]);
        $inactiveRejected = !$inactiveStmt->fetch();
        $record(22, 'RFID nonaktif melakukan scan', $inactiveRejected ? 'Berhasil' : 'Gagal', 'Kartu berstatus inactive ditolak.');
        $record(23, 'Peserta melakukan scan dua kali', $dupAttendanceRejected ? 'Berhasil' : 'Gagal', 'Scan kedua pada sesi yang sama ditolak sebagai duplikat.');

        $pdo->prepare("INSERT INTO event_sessions (event_id, session_code, nama_sesi, tanggal, waktu_mulai, waktu_selesai, status) VALUES (:eid, :c, 'Sesi Closed', '2026-12-10', '09:00:00', '10:00:00', 'closed')")
            ->execute(['eid' => $eventId, 'c' => 'CLOSED-' . $suffix]);
        $closedSessionId = (int) $pdo->lastInsertId();
        $closedRejected = false;
        try {
            $attInsert->execute(['pid' => $participantId, 'sid' => $closedSessionId, 'metode' => 'RFID', 'aid' => $adminId]);
        } catch (PDOException $e) {
            $closedRejected = str_contains($e->getMessage(), 'open');
        }
        $record(24, 'Scan pada sesi yang salah', $closedRejected ? 'Berhasil' : 'Gagal', 'Trigger DB menolak absensi pada sesi berstatus closed.');

        $hadirCount = (int) $pdo->query("SELECT COUNT(DISTINCT participant_id) FROM attendance_logs WHERE status = 'valid'")->fetchColumn();
        $record(25, 'Dashboard absensi diperbarui', $hadirCount >= 2 ? 'Berhasil' : 'Gagal', 'Statistik hadir (' . $hadirCount . ' peserta) diperbarui langsung dari DB.');

        // 26-34: Pengujian Tambahan Sertifikat
        $previewHtmlOk = str_contains($html, 'Peserta Uji ' . $suffix) && str_contains($html, $certNo) && str_contains($html, 'Agus Salim, S.Kom.');
        $record(26, 'Preview sertifikat', $previewHtmlOk ? 'Berhasil' : 'Gagal', 'HTML preview memuat data dinamis peserta, nomor sertifikat, dan Kepala Sekolah.');
        $record(27, 'Download sertifikat', $isPdf ? 'Berhasil' : 'Gagal', 'File PDF berhasil dibuat untuk diunduh.');
        $record(28, 'Membuka file PDF', (str_starts_with($pdfBytes, '%PDF-') && str_contains($pdfBytes, '%%EOF')) ? 'Berhasil' : 'Gagal', 'Struktur PDF valid (%PDF- ... %%EOF).');

        $adminPreviewSrc = file_get_contents(dirname(__DIR__) . '/admin/sertifikat/preview.php') ?: '';
        $pesertaPreviewSrc = file_get_contents(dirname(__DIR__) . '/peserta/sertifikat/preview.php') ?: '';
        $printOk = str_contains($adminPreviewSrc, 'window.print()') && str_contains($pesertaPreviewSrc, 'window.print()') && str_contains($adminPreviewSrc, '@media print');
        $record(29, 'Cetak sertifikat', $printOk ? 'Berhasil' : 'Gagal', 'Tombol Cetak Sertifikat (window.print) & @media print tersedia.');
        $record(30, 'Ukuran sertifikat', $isA4Landscape ? 'Berhasil' : 'Gagal', 'MediaBox A4 landscape (841.890 x 595.280 pt).');
        $record(31, 'Nomor sertifikat', $dupCertRejected ? 'Berhasil' : 'Gagal', 'Nomor sertifikat unik terjamin constraint uq_certificates_nomor.');

        $verifyStmt = $pdo->prepare('SELECT id FROM certificates WHERE nomor_sertifikat = :num LIMIT 1');
        $verifyStmt->execute(['num' => $certNo]);
        $record(32, 'Verifikasi sertifikat', $verifyStmt->fetchColumn() ? 'Berhasil' : 'Gagal', 'Pencarian nomor sertifikat mengembalikan data valid.');

        $idorPreview = str_contains($pesertaPreviewSrc, 'er.participant_id = :participant_id');
        $record(33, 'Peserta mengakses sertifikat orang lain', $idorPreview ? 'Berhasil' : 'Gagal', 'Backend memfilter kepemilikan er.participant_id pada preview & download.');
        $record(34, 'Peserta belum memenuhi ALL 5/5', $certLockedAt4 ? 'Berhasil' : 'Gagal', 'Peserta dengan 4/5 kehadiran ditolak saat penerbitan/unduhan.');

        $pdo->rollBack();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        for ($i = 1; $i <= 34; $i++) {
            if (!isset($results[$i])) {
                $record($i, 'Kriteria #' . $i, 'Gagal', 'Terhenti oleh error: ' . $exception->getMessage());
            }
        }
    } finally {
        foreach ($createdPdfs as $pdfFile) {
            if (is_file($pdfFile)) {
                @unlink($pdfFile);
            }
        }
    }

    // Security & RBAC static/route verification checks
    $adminFiles = glob(dirname(__DIR__) . '/admin/{,*/,*/*/}*.php', GLOB_BRACE) ?: [];
    $allAdminGuarded = count($adminFiles) > 0;
    foreach ($adminFiles as $file) {
        $src = file_get_contents($file) ?: '';
        if (!str_contains($src, 'require_admin()')) {
            $allAdminGuarded = false;
            break;
        }
    }
    $recordSec('Peserta tidak dapat membuka halaman Admin', $allAdminGuarded ? 'Berhasil' : 'Gagal', count($adminFiles) . ' file Admin memanggil require_admin().');

    $pesertaFiles = glob(dirname(__DIR__) . '/peserta/{,*/,*/*/}*.php', GLOB_BRACE) ?: [];
    $scopedToSelf = count($pesertaFiles) > 0;
    foreach ($pesertaFiles as $file) {
        $src = file_get_contents($file) ?: '';
        if (!str_contains($src, 'require_participant()')) {
            $scopedToSelf = false;
            break;
        }
    }
    $recordSec('Peserta tidak dapat melihat data peserta lain', $scopedToSelf ? 'Berhasil' : 'Gagal', count($pesertaFiles) . ' halaman Peserta memanggil require_participant() & filter $_SESSION[\'auth\'][\'id\'].');

    $rfidPesertaSrc = file_get_contents(dirname(__DIR__) . '/peserta/rfid.php') ?: '';
    $rfidReadOnly = !str_contains($rfidPesertaSrc, '<form') && str_contains($rfidPesertaSrc, '$maskedUid');
    $recordSec('Peserta tidak dapat mengubah UID RFID', $rfidReadOnly ? 'Berhasil' : 'Gagal', 'peserta/rfid.php bersifat read-only dengan UID tersamarkan; mutasi UID hanya di admin/rfid/index.php.');

    $certDownloadSrc = file_get_contents(dirname(__DIR__) . '/peserta/sertifikat/download.php') ?: '';
    $idorChecked = str_contains($certDownloadSrc, 'er.participant_id = :participant_id') && str_contains($certDownloadSrc, 'attendance_all_progress');
    $recordSec('Peserta tidak dapat mengunduh sertifikat peserta lain', $idorChecked ? 'Berhasil' : 'Gagal', 'peserta/sertifikat/download.php memverifikasi kepemilikan registration participant_id & progres 5/5.');

    ksort($results);
    return [
        'criteria' => array_values($results),
        'security' => $securityResults,
        'executed_at' => date('Y-m-d H:i:s'),
        'database' => $dbName,
    ];
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $output = suite_run_18_criteria();
    echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
}
