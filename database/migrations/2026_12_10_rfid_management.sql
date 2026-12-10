-- Run once against an existing EVENT SCHOOL database after backing it up.
-- This migration preserves all participant and attendance records.

ALTER TABLE `participants`
  ADD COLUMN `rfid_status` ENUM('active','inactive') NOT NULL DEFAULT 'inactive'
  AFTER `rfid_uid`;

UPDATE `participants`
SET `rfid_status` = IF(`rfid_uid` IS NULL, 'inactive', 'active');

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
