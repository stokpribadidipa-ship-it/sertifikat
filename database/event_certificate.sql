-- EVENT SCHOOL - Sistem Manajemen Classmeet SMK PGRI 2 Ponorogo
-- Database: event_certificate
-- Import this file in phpMyAdmin or the Laragon MySQL/MariaDB database tool.
-- WARNING: Fresh installation only. This script drops existing application tables.

CREATE DATABASE IF NOT EXISTS `event_certificate`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `event_certificate`;

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 1;
SET sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

DROP TABLE IF EXISTS `certificates`;
DROP TABLE IF EXISTS `rfid_history`;
DROP TABLE IF EXISTS `certificate_settings`;
DROP TABLE IF EXISTS `attendance_logs`;
DROP TABLE IF EXISTS `event_sessions`;
DROP TABLE IF EXISTS `team_members`;
DROP TABLE IF EXISTS `event_registrations`;
DROP TABLE IF EXISTS `teams`;
DROP TABLE IF EXISTS `events`;
DROP TABLE IF EXISTS `participants`;
DROP TABLE IF EXISTS `admins`;

CREATE TABLE `admins` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nama` VARCHAR(100) NOT NULL,
  `username` VARCHAR(50) NOT NULL,
  `password` VARCHAR(255) NOT NULL,
  `rfid_uid` VARCHAR(100) NULL,
  `rfid_status` ENUM('active','inactive') NOT NULL DEFAULT 'inactive',
  `account_status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_admins_username` (`username`),
  UNIQUE KEY `uq_admins_rfid_uid` (`rfid_uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `participants` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kode_peserta` VARCHAR(30) NOT NULL,
  `nama` VARCHAR(150) NOT NULL,
  `nis` VARCHAR(30) NOT NULL,
  `kelas` VARCHAR(50) NOT NULL,
  `email` VARCHAR(150) NULL,
  `no_wa` VARCHAR(20) NULL,
  `rfid_uid` VARCHAR(100) NULL,
  `rfid_status` ENUM('active','inactive') NOT NULL DEFAULT 'inactive',
  `password` VARCHAR(255) NOT NULL,
  `account_status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_participants_kode_peserta` (`kode_peserta`),
  UNIQUE KEY `uq_participants_nis` (`nis`),
  UNIQUE KEY `uq_participants_rfid_uid` (`rfid_uid`),
  UNIQUE KEY `uq_participants_email` (`email`),
  KEY `idx_participants_nama` (`nama`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `auth_login_failures` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `identity_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `ip_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `attempted_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_auth_failures_identity_time` (`identity_hash`,`attempted_at`),
  KEY `idx_auth_failures_ip_time` (`ip_hash`,`attempted_at`),
  KEY `idx_auth_failures_time` (`attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `rfid_history` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `participant_id` INT UNSIGNED NOT NULL,
  `admin_id` INT UNSIGNED NULL,
  `action` ENUM('assigned','replaced','deactivated','reactivated','removed') NOT NULL,
  `old_rfid_uid` VARCHAR(100) NULL,
  `new_rfid_uid` VARCHAR(100) NULL,
  `old_status` ENUM('active','inactive') NULL,
  `new_status` ENUM('active','inactive') NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_rfid_history_participant_created` (`participant_id`,`created_at`),
  KEY `idx_rfid_history_admin` (`admin_id`),
  CONSTRAINT `fk_rfid_history_participant`
    FOREIGN KEY (`participant_id`) REFERENCES `participants` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_rfid_history_admin`
    FOREIGN KEY (`admin_id`) REFERENCES `admins` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `events` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nama_event` VARCHAR(150) NOT NULL,
  `jenis_pendaftaran` ENUM('team','individual') NOT NULL,
  `deskripsi` TEXT NULL,
  `tanggal_mulai` DATE NULL,
  `tanggal_selesai` DATE NULL,
  `lokasi` VARCHAR(150) NULL,
  `poster` VARCHAR(255) NULL,
  `min_anggota` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `max_anggota` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `status` ENUM('draft','open','closed','ongoing','finished') NOT NULL DEFAULT 'draft',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_events_nama_event` (`nama_event`),
  KEY `idx_events_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `teams` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id` INT UNSIGNED NOT NULL,
  `nama_tim` VARCHAR(150) NOT NULL,
  `captain_id` INT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_teams_event_name` (`event_id`,`nama_tim`),
  UNIQUE KEY `uq_teams_id_event` (`id`,`event_id`),
  UNIQUE KEY `uq_teams_event_id` (`event_id`,`id`),
  KEY `idx_teams_captain` (`captain_id`),
  CONSTRAINT `fk_teams_event`
    FOREIGN KEY (`event_id`) REFERENCES `events` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_teams_captain`
    FOREIGN KEY (`captain_id`) REFERENCES `participants` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `event_registrations` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `participant_id` INT UNSIGNED NOT NULL,
  `event_id` INT UNSIGNED NOT NULL,
  `team_id` INT UNSIGNED NULL,
  `status` ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  `registered_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_registration_participant_event` (`participant_id`,`event_id`),
  KEY `idx_registrations_event` (`event_id`),
  KEY `idx_registrations_team` (`team_id`,`event_id`),
  CONSTRAINT `fk_registrations_participant`
    FOREIGN KEY (`participant_id`) REFERENCES `participants` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_registrations_event`
    FOREIGN KEY (`event_id`) REFERENCES `events` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_registrations_team_event`
    FOREIGN KEY (`event_id`,`team_id`) REFERENCES `teams` (`event_id`,`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `team_members` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `team_id` INT UNSIGNED NOT NULL,
  `event_id` INT UNSIGNED NOT NULL,
  `participant_id` INT UNSIGNED NOT NULL,
  `role` ENUM('captain','member') NOT NULL DEFAULT 'member',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_team_member_team_participant` (`team_id`,`participant_id`),
  UNIQUE KEY `uq_team_member_participant_event` (`participant_id`,`event_id`),
  KEY `idx_team_members_event` (`event_id`),
  KEY `idx_team_members_participant` (`participant_id`),
  CONSTRAINT `fk_team_members_team_event`
    FOREIGN KEY (`team_id`,`event_id`) REFERENCES `teams` (`id`,`event_id`)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_team_members_participant`
    FOREIGN KEY (`participant_id`) REFERENCES `participants` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `event_sessions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id` INT UNSIGNED NOT NULL,
  `nama_sesi` VARCHAR(150) NOT NULL,
  `tanggal` DATE NOT NULL,
  `waktu_mulai` TIME NOT NULL,
  `waktu_selesai` TIME NOT NULL,
  `lokasi` VARCHAR(150) NULL,
  `status` ENUM('scheduled','open','closed','cancelled') NOT NULL DEFAULT 'scheduled',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sessions_event_date` (`event_id`,`tanggal`,`status`),
  CONSTRAINT `fk_sessions_event`
    FOREIGN KEY (`event_id`) REFERENCES `events` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `attendance_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `participant_id` INT UNSIGNED NOT NULL,
  `event_session_id` INT UNSIGNED NOT NULL,
  `metode` ENUM('RFID','kode') NOT NULL,
  `verified_by` INT UNSIGNED NOT NULL,
  `status` ENUM('valid','invalid') NOT NULL DEFAULT 'valid',
  `attended_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_attendance_participant_session` (`participant_id`,`event_session_id`),
  KEY `idx_attendance_participant_status` (`participant_id`,`status`),
  KEY `idx_attendance_session_status` (`event_session_id`,`status`),
  KEY `idx_attendance_verified_by` (`verified_by`),
  CONSTRAINT `fk_attendance_participant`
    FOREIGN KEY (`participant_id`) REFERENCES `participants` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_attendance_session`
    FOREIGN KEY (`event_session_id`) REFERENCES `event_sessions` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_attendance_admin`
    FOREIGN KEY (`verified_by`) REFERENCES `admins` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `certificates` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `registration_id` INT UNSIGNED NOT NULL,
  `nomor_sertifikat` VARCHAR(100) NOT NULL,
  `keterangan_penghargaan` VARCHAR(255) NULL,
  `tanggal_terbit` DATE NOT NULL,
  `file_pdf` VARCHAR(255) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_certificates_nomor` (`nomor_sertifikat`),
  UNIQUE KEY `uq_certificates_registration` (`registration_id`),
  KEY `idx_certificates_terbit` (`tanggal_terbit`),
  CONSTRAINT `fk_certificates_registration`
    FOREIGN KEY (`registration_id`) REFERENCES `event_registrations` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `certificate_settings` (
  `id` TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nama_sekolah` VARCHAR(150) NOT NULL DEFAULT 'SMK PGRI 2 Ponorogo',
  `nama_kepala_sekolah` VARCHAR(150) NULL,
  `nama_penanggung_jawab` VARCHAR(150) NULL,
  `logo_path` VARCHAR(255) NULL,
  `tanda_tangan_path` VARCHAR(255) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER //

CREATE TRIGGER `trg_team_members_before_insert`
BEFORE INSERT ON `team_members`
FOR EACH ROW
BEGIN
  DECLARE v_team_event_id INT UNSIGNED;
  DECLARE v_team_captain_id INT UNSIGNED;
  DECLARE v_jenis ENUM('team','individual');
  DECLARE v_min TINYINT UNSIGNED;
  DECLARE v_max TINYINT UNSIGNED;
  DECLARE v_member_count INT UNSIGNED;
  DECLARE v_captain_count INT UNSIGNED;
  DECLARE v_registration_count INT UNSIGNED;

  SELECT event_id, captain_id
    INTO v_team_event_id, v_team_captain_id
  FROM teams
  WHERE id = NEW.team_id;

  IF v_team_event_id IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Tim tidak ditemukan';
  END IF;
  IF NEW.event_id != v_team_event_id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'event_id anggota tidak sesuai dengan tim';
  END IF;

  SELECT jenis_pendaftaran, min_anggota, max_anggota
    INTO v_jenis, v_min, v_max
  FROM events
  WHERE id = NEW.event_id;

  IF v_jenis != 'team' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Peserta hanya dapat menjadi anggota pada lomba beregu';
  END IF;

  SELECT COUNT(*), SUM(CASE WHEN role = 'captain' THEN 1 ELSE 0 END)
    INTO v_member_count, v_captain_count
  FROM team_members
  WHERE team_id = NEW.team_id;

  IF v_member_count >= v_max THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Jumlah anggota tim telah mencapai batas maksimum';
  END IF;

  IF NEW.role = 'captain' THEN
    IF NEW.participant_id != v_team_captain_id THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Captain tim tidak sesuai';
    END IF;
    IF v_captain_count >= 1 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Tim hanya boleh mempunyai satu captain';
    END IF;
  ELSEIF NEW.participant_id = v_team_captain_id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Captain harus dicatat dengan role captain';
  END IF;

  SELECT COUNT(*)
    INTO v_registration_count
  FROM event_registrations
  WHERE participant_id = NEW.participant_id
    AND event_id = NEW.event_id
    AND team_id = NEW.team_id;

  IF v_registration_count != 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Setiap anggota tim harus memiliki pendaftaran tersendiri';
  END IF;
END//

CREATE TRIGGER `trg_team_members_before_update`
BEFORE UPDATE ON `team_members`
FOR EACH ROW
BEGIN
  DECLARE v_team_captain_id INT UNSIGNED;
  DECLARE v_captain_count INT UNSIGNED;

  SELECT captain_id INTO v_team_captain_id
  FROM teams
  WHERE id = NEW.team_id;

  IF NEW.team_id != OLD.team_id OR NEW.event_id != OLD.event_id OR NEW.participant_id != OLD.participant_id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Tim, lomba, dan peserta anggota tidak boleh dipindahkan';
  END IF;

  IF NEW.role = 'captain' THEN
    IF NEW.participant_id != v_team_captain_id THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Captain tim tidak sesuai';
    END IF;
    SELECT COUNT(*) INTO v_captain_count
    FROM team_members
    WHERE team_id = NEW.team_id
      AND role = 'captain'
      AND id != NEW.id;
    IF v_captain_count >= 1 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Tim hanya boleh mempunyai satu captain';
    END IF;
  ELSEIF OLD.role = 'captain' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Captain tidak boleh diturunkan langsung';
  END IF;
END//

CREATE TRIGGER `trg_teams_before_insert`
BEFORE INSERT ON `teams`
FOR EACH ROW
BEGIN
  DECLARE v_jenis ENUM('team','individual');
  SELECT jenis_pendaftaran INTO v_jenis
  FROM events
  WHERE id = NEW.event_id;
  IF v_jenis IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lomba tidak ditemukan';
  END IF;
  IF v_jenis != 'team' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Tim hanya dapat dibuat untuk lomba beregu';
  END IF;
END//

CREATE TRIGGER `trg_teams_before_update`
BEFORE UPDATE ON `teams`
FOR EACH ROW
BEGIN
  DECLARE v_member_count INT UNSIGNED;
  IF NEW.event_id != OLD.event_id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Tim tidak boleh dipindahkan ke lomba lain';
  END IF;
  IF NEW.captain_id != OLD.captain_id THEN
    SELECT COUNT(*) INTO v_member_count
    FROM team_members
    WHERE team_id = NEW.id
      AND participant_id = NEW.captain_id;
    IF v_member_count != 1 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Captain baru harus sudah menjadi anggota tim';
    END IF;
  END IF;
END//

CREATE TRIGGER `trg_registrations_before_insert`
BEFORE INSERT ON `event_registrations`
FOR EACH ROW
BEGIN
  DECLARE v_jenis ENUM('team','individual');
  SELECT jenis_pendaftaran INTO v_jenis
  FROM events
  WHERE id = NEW.event_id;
  IF v_jenis IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lomba tidak ditemukan';
  END IF;
  IF v_jenis = 'individual' AND NEW.team_id IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Pendaftaran individu tidak boleh memiliki team_id';
  END IF;
  IF v_jenis = 'team' AND NEW.team_id IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Pendaftaran beregu harus terhubung dengan tim';
  END IF;
END//

CREATE TRIGGER `trg_registrations_before_update`
BEFORE UPDATE ON `event_registrations`
FOR EACH ROW
BEGIN
  DECLARE v_jenis ENUM('team','individual');
  IF NEW.participant_id != OLD.participant_id OR NEW.event_id != OLD.event_id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Peserta dan lomba pendaftaran tidak boleh dipindahkan';
  END IF;
  SELECT jenis_pendaftaran INTO v_jenis
  FROM events
  WHERE id = NEW.event_id;
  IF v_jenis = 'individual' AND NEW.team_id IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Pendaftaran individu tidak boleh memiliki team_id';
  END IF;
  IF v_jenis = 'team' AND NEW.team_id IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Pendaftaran beregu harus terhubung dengan tim';
  END IF;
END//

CREATE TRIGGER `trg_attendance_before_insert`
BEFORE INSERT ON `attendance_logs`
FOR EACH ROW
BEGIN
  DECLARE v_event_id INT UNSIGNED;
  DECLARE v_session_status VARCHAR(20);
  DECLARE v_registration_count INT UNSIGNED;

  SELECT event_id, status
    INTO v_event_id, v_session_status
  FROM event_sessions
  WHERE id = NEW.event_session_id;

  IF v_event_id IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sesi lomba tidak ditemukan';
  END IF;
  IF v_session_status != 'open' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Absensi hanya dapat dilakukan pada sesi berstatus open';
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

CREATE TRIGGER `trg_attendance_before_update`
BEFORE UPDATE ON `attendance_logs`
FOR EACH ROW
BEGIN
  IF NEW.participant_id != OLD.participant_id
     OR NEW.event_session_id != OLD.event_session_id
     OR NEW.verified_by != OLD.verified_by
     OR NEW.metode != OLD.metode THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Data absensi tidak boleh dipindahkan atau diverifikasi ulang';
  END IF;
END//

CREATE TRIGGER `trg_certificates_before_insert`
BEFORE INSERT ON `certificates`
FOR EACH ROW
BEGIN
  DECLARE v_attendance_count INT UNSIGNED;
  SELECT COUNT(DISTINCT al.event_session_id)
    INTO v_attendance_count
  FROM attendance_logs al
  JOIN event_registrations er ON er.participant_id = al.participant_id
  JOIN event_sessions es ON es.id = al.event_session_id
  WHERE er.id = NEW.registration_id
    AND al.status = 'valid';

  IF v_attendance_count < 5 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sertifikat hanya dapat diterbitkan setelah peserta memiliki minimal 5 kehadiran valid';
  END IF;
END//

DELIMITER ;

INSERT INTO `admins` (`nama`, `username`, `password`) VALUES
  ('Administrator Classmeet', 'admin', '$2y$10$pMwSV80M4dzzev8YJwRbD.Yrp6o9zJo90NKSWPinWSXzA6Hkk0d0e');

INSERT INTO `certificate_settings`
  (`nama_sekolah`, `nama_kepala_sekolah`, `nama_penanggung_jawab`)
VALUES
  ('SMK PGRI 2 Ponorogo', 'Agus Salim, S.Kom.', NULL);

INSERT INTO `events`
  (`nama_event`,`jenis_pendaftaran`,`deskripsi`,`tanggal_mulai`,`tanggal_selesai`,`lokasi`,`min_anggota`,`max_anggota`,`status`)
VALUES
  ('Futsal','team','Lomba futsal antarkelas Classmeet SMK PGRI 2 Ponorogo.',NULL,NULL,'Lapangan sekolah',5,12,'draft'),
  ('Basket','team','Lomba basket antarkelas Classmeet SMK PGRI 2 Ponorogo.',NULL,NULL,'Lapangan sekolah',5,12,'draft'),
  ('Voli','team','Lomba voli antarkelas Classmeet SMK PGRI 2 Ponorogo.',NULL,NULL,'Lapangan sekolah',6,12,'draft'),
  ('Catur','individual','Lomba catur individu Classmeet SMK PGRI 2 Ponorogo.',NULL,NULL,'Ruangan sekolah',1,1,'draft'),
  ('Tenis Meja Beregu','team','Lomba tenis meja beregu antarkelas Classmeet SMK PGRI 2 Ponorogo.',NULL,NULL,'Area olahraga sekolah',2,4,'draft'),
  ('Tenis Meja Individu','individual','Lomba tenis meja individu Classmeet SMK PGRI 2 Ponorogo.',NULL,NULL,'Area olahraga sekolah',1,1,'draft'),
  ('Karambol','individual','Lomba karambol individu Classmeet SMK PGRI 2 Ponorogo.',NULL,NULL,'Area olahraga sekolah',1,1,'draft');

-- ---------------------------------------------------------------------
-- VIEW AND TEST QUERIES
-- ---------------------------------------------------------------------

DROP VIEW IF EXISTS `v_attendance_progress`;
CREATE VIEW `v_attendance_progress` AS
SELECT
  p.id AS participant_id,
  p.kode_peserta,
  p.nama,
  p.kelas,
  COUNT(DISTINCT CASE WHEN al.status = 'valid' THEN al.event_session_id END) AS total_kehadiran,
  CASE
    WHEN COUNT(DISTINCT CASE WHEN al.status = 'valid' THEN al.event_session_id END) >= 5
      THEN 'MEMENUHI SYARAT'
    ELSE 'BELUM MEMENUHI SYARAT'
  END AS status_sertifikat
FROM participants p
LEFT JOIN attendance_logs al ON al.participant_id = p.id
GROUP BY p.id, p.kode_peserta, p.nama, p.kelas;

-- Total kehadiran lintas lomba untuk satu peserta:
-- SELECT total_kehadiran FROM v_attendance_progress WHERE participant_id = 1;

-- Progres dan status setiap peserta:
-- SELECT participant_id, kode_peserta, nama, total_kehadiran, CONCAT(total_kehadiran, '/5') AS progres, status_sertifikat
-- FROM v_attendance_progress;

-- Peserta memenuhi syarat:
-- SELECT * FROM v_attendance_progress WHERE total_kehadiran >= 5;

-- Peserta belum memenuhi syarat:
-- SELECT * FROM v_attendance_progress WHERE total_kehadiran < 5;

-- Pendaftaran ganda (harus kosong):
-- SELECT participant_id, event_id, COUNT(*) AS jumlah
-- FROM event_registrations
-- GROUP BY participant_id, event_id
-- HAVING COUNT(*) > 1;

-- Peserta masuk lebih dari satu tim pada lomba yang sama (harus kosong):
-- SELECT participant_id, event_id, COUNT(DISTINCT team_id) AS jumlah_tim
-- FROM team_members
-- GROUP BY participant_id, event_id
-- HAVING COUNT(DISTINCT team_id) > 1;

-- Absensi ganda dalam satu sesi (harus kosong):
-- SELECT participant_id, event_session_id, COUNT(*) AS jumlah
-- FROM attendance_logs
-- GROUP BY participant_id, event_session_id
-- HAVING COUNT(*) > 1;

-- Captain yang tidak tercatat sebagai anggota tim (harus kosong):
-- SELECT t.id, t.nama_tim, t.captain_id
-- FROM teams t
-- LEFT JOIN team_members tm
--   ON tm.team_id = t.id
--  AND tm.participant_id = t.captain_id
--  AND tm.role = 'captain'
-- WHERE tm.id IS NULL;

-- Kehadiran yang diverifikasi bukan oleh Admin (harus kosong):
-- SELECT al.id
-- FROM attendance_logs al
-- LEFT JOIN admins a ON a.id = al.verified_by
-- WHERE a.id IS NULL;

