USE `event_certificate`;

-- Total kehadiran ALL per peserta
SELECT p.id, p.kode_peserta, p.nama,
       COUNT(DISTINCT CASE WHEN al.status = 'valid' THEN al.event_session_id END) AS total_kehadiran
FROM participants p
LEFT JOIN attendance_logs al ON al.participant_id = p.id
GROUP BY p.id, p.kode_peserta, p.nama;

-- Progres dan status peserta
SELECT * FROM v_attendance_progress;

-- Peserta memenuhi syarat
SELECT * FROM v_attendance_progress WHERE total_kehadiran >= 5;

-- Peserta belum memenuhi syarat
SELECT * FROM v_attendance_progress WHERE total_kehadiran < 5;

-- Pendaftaran ganda
SELECT participant_id, event_id, COUNT(*) AS jumlah
FROM event_registrations
GROUP BY participant_id, event_id
HAVING COUNT(*) > 1;

-- Peserta masuk dua tim pada lomba sama
SELECT participant_id, event_id, COUNT(DISTINCT team_id) AS jumlah_tim
FROM team_members
GROUP BY participant_id, event_id
HAVING COUNT(DISTINCT team_id) > 1;

-- Absensi ganda pada sesi sama
SELECT participant_id, event_session_id, COUNT(*) AS jumlah
FROM attendance_logs
GROUP BY participant_id, event_session_id
HAVING COUNT(*) > 1;

-- Captain tanpa membership captain
SELECT t.id, t.nama_tim, t.captain_id
FROM teams t
LEFT JOIN team_members tm
  ON tm.team_id = t.id
 AND tm.participant_id = t.captain_id
 AND tm.role = 'captain'
WHERE tm.id IS NULL;

-- Kehadiran tanpa verifikator Admin
SELECT al.id
FROM attendance_logs al
LEFT JOIN admins a ON a.id = al.verified_by
WHERE a.id IS NULL;

-- Anggota tanpa pendaftaran pada tim
SELECT tm.team_id, tm.participant_id
FROM team_members tm
LEFT JOIN event_registrations er
  ON er.team_id = tm.team_id
 AND er.event_id = tm.event_id
 AND er.participant_id = tm.participant_id
WHERE er.id IS NULL;
