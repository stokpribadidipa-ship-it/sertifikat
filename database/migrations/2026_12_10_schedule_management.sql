-- Run once after creating a verified database backup.
-- Adds schedule planning without deleting or rewriting existing attendance data.

USE `event_certificate`;
SET NAMES utf8mb4;

CREATE TABLE `schedule_system_settings` (
  `id` TINYINT UNSIGNED NOT NULL,
  `timezone` VARCHAR(64) NOT NULL DEFAULT 'Asia/Jakarta',
  `period_start_date` DATE NOT NULL,
  `period_end_date` DATE NOT NULL,
  `day_start_time` TIME NOT NULL,
  `day_end_time` TIME NOT NULL,
  `updated_by` INT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  CONSTRAINT `chk_schedule_settings_singleton` CHECK (`id` = 1),
  CONSTRAINT `chk_schedule_settings_dates` CHECK (`period_end_date` >= `period_start_date`),
  CONSTRAINT `chk_schedule_settings_times` CHECK (`day_end_time` > `day_start_time`),
  CONSTRAINT `fk_schedule_settings_admin`
    FOREIGN KEY (`updated_by`) REFERENCES `admins` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `schedule_system_settings`
  (`id`, `timezone`, `period_start_date`, `period_end_date`, `day_start_time`, `day_end_time`)
VALUES
  (1, 'Asia/Jakarta', '2026-12-10', '2026-12-17', '07:00:00', '12:00:00');

CREATE TABLE `event_locations` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(150) NOT NULL,
  `description` VARCHAR(255) NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_event_locations_name` (`name`),
  KEY `idx_event_locations_active_name` (`is_active`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Promote only venue names already present on existing sessions; do not invent venues.
INSERT INTO `event_locations` (`name`)
SELECT DISTINCT TRIM(`lokasi`)
FROM `event_sessions`
WHERE `lokasi` IS NOT NULL AND TRIM(`lokasi`) <> ''
  AND NOT EXISTS (
    SELECT 1 FROM `event_locations` el WHERE el.`name` = TRIM(`event_sessions`.`lokasi`)
  );

CREATE TABLE `schedule_time_slots` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `label` VARCHAR(80) NOT NULL,
  `start_time` TIME NOT NULL,
  `end_time` TIME NOT NULL,
  `is_break` TINYINT(1) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_schedule_time_slots_sort` (`sort_order`),
  KEY `idx_schedule_time_slots_active` (`is_active`, `sort_order`),
  CONSTRAINT `chk_schedule_time_slot_range` CHECK (`end_time` > `start_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `schedule_time_slots`
  (`label`, `start_time`, `end_time`, `is_break`, `sort_order`)
VALUES
  ('Sesi 1', '07:00:00', '08:30:00', 0, 1),
  ('Sesi 2', '08:30:00', '10:00:00', 0, 2),
  ('Istirahat', '10:00:00', '10:15:00', 1, 3),
  ('Sesi 3', '10:15:00', '11:15:00', 0, 4),
  ('Sesi 4', '11:15:00', '12:00:00', 0, 5);

CREATE TABLE `event_schedules` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id` INT UNSIGNED NULL,
  `location_id` INT UNSIGNED NULL,
  `title` VARCHAR(150) NOT NULL,
  `description` TEXT NULL,
  `schedule_date` DATE NOT NULL,
  `start_time` TIME NOT NULL,
  `end_time` TIME NOT NULL,
  `status` ENUM('draft','published','ongoing','completed','cancelled') NOT NULL DEFAULT 'draft',
  `created_by` INT UNSIGNED NULL,
  `updated_by` INT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_event_schedules_date_title` (`schedule_date`, `title`),
  KEY `idx_event_schedules_event_date` (`event_id`, `schedule_date`),
  KEY `idx_event_schedules_status_date` (`status`, `schedule_date`),
  KEY `idx_event_schedules_location_date` (`location_id`, `schedule_date`),
  CONSTRAINT `chk_event_schedules_time_range` CHECK (`end_time` > `start_time`),
  CONSTRAINT `fk_event_schedules_event`
    FOREIGN KEY (`event_id`) REFERENCES `events` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT `fk_event_schedules_location`
    FOREIGN KEY (`location_id`) REFERENCES `event_locations` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT `fk_event_schedules_created_by`
    FOREIGN KEY (`created_by`) REFERENCES `admins` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT `fk_event_schedules_updated_by`
    FOREIGN KEY (`updated_by`) REFERENCES `admins` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `event_registrations`
  ADD UNIQUE KEY `uq_registration_session_identity` (`id`, `participant_id`, `event_id`);

ALTER TABLE `event_sessions`
  MODIFY `status` ENUM(
    'scheduled','open','closed','cancelled','draft','published','ongoing','completed'
  ) NOT NULL DEFAULT 'scheduled',
  ADD COLUMN `event_schedule_id` INT UNSIGNED NULL AFTER `event_id`,
  ADD COLUMN `location_id` INT UNSIGNED NULL AFTER `lokasi`,
  ADD COLUMN `template_id` INT UNSIGNED NULL AFTER `location_id`,
  ADD COLUMN `session_code` VARCHAR(40) NULL AFTER `template_id`,
  ADD UNIQUE KEY `uq_event_sessions_id_event` (`id`, `event_id`),
  ADD UNIQUE KEY `uq_event_sessions_session_code` (`session_code`),
  ADD UNIQUE KEY `uq_event_sessions_schedule_template` (`event_schedule_id`, `template_id`),
  ADD KEY `idx_event_sessions_date_time` (`tanggal`, `waktu_mulai`, `waktu_selesai`, `status`),
  ADD KEY `idx_event_sessions_location_date` (`location_id`, `tanggal`),
  ADD KEY `idx_event_sessions_schedule` (`event_schedule_id`),
  ADD CONSTRAINT `chk_event_sessions_time_range` CHECK (`waktu_selesai` > `waktu_mulai`),
  ADD CONSTRAINT `fk_event_sessions_schedule`
    FOREIGN KEY (`event_schedule_id`) REFERENCES `event_schedules` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL,
  ADD CONSTRAINT `fk_event_sessions_location`
    FOREIGN KEY (`location_id`) REFERENCES `event_locations` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL,
  ADD CONSTRAINT `fk_event_sessions_template`
    FOREIGN KEY (`template_id`) REFERENCES `schedule_time_slots` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL;

UPDATE `event_sessions`
SET `session_code` = CONCAT('LEGACY-', `id`)
WHERE `session_code` IS NULL;

UPDATE `event_sessions` es
JOIN `event_locations` el ON el.`name` = TRIM(es.`lokasi`)
SET es.`location_id` = el.`id`
WHERE es.`location_id` IS NULL
  AND es.`lokasi` IS NOT NULL
  AND TRIM(es.`lokasi`) <> '';

ALTER TABLE `event_sessions`
  MODIFY `session_code` VARCHAR(40) NOT NULL;

CREATE TABLE `event_session_participants` (
  `session_id` INT UNSIGNED NOT NULL,
  `event_id` INT UNSIGNED NOT NULL,
  `participant_id` INT UNSIGNED NOT NULL,
  `registration_id` INT UNSIGNED NOT NULL,
  `assigned_by` INT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`session_id`, `participant_id`),
  KEY `idx_session_participants_participant` (`participant_id`, `session_id`),
  KEY `idx_session_participants_registration` (`registration_id`),
  CONSTRAINT `fk_session_participants_session_event`
    FOREIGN KEY (`session_id`, `event_id`) REFERENCES `event_sessions` (`id`, `event_id`)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_session_participants_registration`
    FOREIGN KEY (`registration_id`, `participant_id`, `event_id`)
    REFERENCES `event_registrations` (`id`, `participant_id`, `event_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_session_participants_assigned_by`
    FOREIGN KEY (`assigned_by`) REFERENCES `admins` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `event_session_teams` (
  `session_id` INT UNSIGNED NOT NULL,
  `event_id` INT UNSIGNED NOT NULL,
  `team_id` INT UNSIGNED NOT NULL,
  `assigned_by` INT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`session_id`, `team_id`),
  KEY `idx_session_teams_team` (`team_id`, `session_id`),
  CONSTRAINT `fk_session_teams_session_event`
    FOREIGN KEY (`session_id`, `event_id`) REFERENCES `event_sessions` (`id`, `event_id`)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_session_teams_team_event`
    FOREIGN KEY (`team_id`, `event_id`) REFERENCES `teams` (`id`, `event_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_session_teams_assigned_by`
    FOREIGN KEY (`assigned_by`) REFERENCES `admins` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `schedule_change_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_schedule_id` INT UNSIGNED NULL,
  `event_session_id` INT UNSIGNED NULL,
  `admin_id` INT UNSIGNED NULL,
  `summary` VARCHAR(500) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_schedule_change_logs_schedule` (`event_schedule_id`, `created_at`),
  KEY `idx_schedule_change_logs_session` (`event_session_id`, `created_at`),
  CONSTRAINT `fk_schedule_change_logs_schedule`
    FOREIGN KEY (`event_schedule_id`) REFERENCES `event_schedules` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT `fk_schedule_change_logs_session`
    FOREIGN KEY (`event_session_id`) REFERENCES `event_sessions` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT `fk_schedule_change_logs_admin`
    FOREIGN KEY (`admin_id`) REFERENCES `admins` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed the requested initial programme as drafts only; no approval is implied.
INSERT INTO `event_schedules`
  (`event_id`, `title`, `description`, `schedule_date`, `start_time`, `end_time`, `status`)
SELECT `seed`.`event_id`, `seed`.`title`, 'Rancangan awal — belum disahkan Admin.',
       `seed`.`schedule_date`, '07:00:00', '12:00:00', 'draft'
FROM (
  SELECT e.`id` AS event_id, 'Pembukaan dan Catur' AS title, '2026-12-10' AS schedule_date
    FROM `events` e WHERE e.`nama_event` = 'Catur'
  UNION ALL
  SELECT e.`id`, 'Karambol', '2026-12-11' FROM `events` e WHERE e.`nama_event` = 'Karambol'
  UNION ALL
  SELECT e.`id`, 'Tenis Meja Individu', '2026-12-12' FROM `events` e WHERE e.`nama_event` = 'Tenis Meja Individu'
  UNION ALL
  SELECT e.`id`, 'Tenis Meja Beregu', '2026-12-13' FROM `events` e WHERE e.`nama_event` = 'Tenis Meja Beregu'
  UNION ALL
  SELECT e.`id`, 'Futsal', '2026-12-14' FROM `events` e WHERE e.`nama_event` = 'Futsal'
  UNION ALL
  SELECT e.`id`, 'Voli', '2026-12-15' FROM `events` e WHERE e.`nama_event` = 'Voli'
  UNION ALL
  SELECT e.`id`, 'Basket', '2026-12-16' FROM `events` e WHERE e.`nama_event` = 'Basket'
  UNION ALL
  SELECT NULL, 'Semifinal, final, penghargaan dan penutupan', '2026-12-17'
) AS `seed`
WHERE NOT EXISTS (
  SELECT 1 FROM `event_schedules` existing
  WHERE existing.`schedule_date` = `seed`.`schedule_date`
    AND existing.`title` = `seed`.`title`
);
