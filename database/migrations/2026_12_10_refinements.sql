-- Run once after creating a verified database backup.
-- Safe refinements:
-- 1. Adds optional award description column on certificates.
-- 2. Sets official principal name Agus Salim, S.Kom. if not yet configured.
-- 3. Updates attendance insert trigger to handle extended session statuses cleanly.

SET NAMES utf8mb4;

ALTER TABLE `certificates`
  ADD COLUMN `keterangan_penghargaan` VARCHAR(255) NULL AFTER `nomor_sertifikat`;

UPDATE `certificate_settings`
SET `nama_kepala_sekolah` = 'Agus Salim, S.Kom.'
WHERE `id` = 1
  AND (`nama_kepala_sekolah` IS NULL OR TRIM(`nama_kepala_sekolah`) = '');

DROP TRIGGER IF EXISTS `trg_attendance_before_insert`;

DELIMITER //

CREATE TRIGGER `trg_attendance_before_insert`
BEFORE INSERT ON `attendance_logs`
FOR EACH ROW
BEGIN
  DECLARE v_event_id INT UNSIGNED;
  DECLARE v_session_status VARCHAR(20);
  DECLARE v_schedule_id INT UNSIGNED;
  DECLARE v_schedule_status VARCHAR(20);
  DECLARE v_registration_count INT UNSIGNED;

  SELECT es.event_id, es.status, es.event_schedule_id, sc.status
    INTO v_event_id, v_session_status, v_schedule_id, v_schedule_status
  FROM event_sessions es
  LEFT JOIN event_schedules sc ON sc.id = es.event_schedule_id
  WHERE es.id = NEW.event_session_id;

  IF v_event_id IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sesi lomba tidak ditemukan';
  END IF;
  IF v_session_status != 'open' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Absensi hanya dapat dilakukan pada sesi berstatus open';
  END IF;
  IF v_schedule_id IS NOT NULL AND v_schedule_status NOT IN ('published', 'ongoing') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Absensi tidak dapat dilakukan sebelum jadwal induk dipublikasikan';
  END IF;

  SELECT COUNT(*) INTO v_registration_count
  FROM event_registrations
  WHERE participant_id = NEW.participant_id
    AND event_id = v_event_id
    AND status = 'approved';

  IF v_registration_count != 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Peserta tidak terdaftar atau belum disetujui pada lomba sesi ini';
  END IF;
END//

DELIMITER ;
