-- Safe additive migration: add RFID login support for Admin accounts.
SET NAMES utf8mb4;

ALTER TABLE `admins`
  ADD COLUMN `rfid_uid` VARCHAR(100) NULL AFTER `password`,
  ADD COLUMN `rfid_status` ENUM('active','inactive') NOT NULL DEFAULT 'inactive' AFTER `rfid_uid`,
  ADD UNIQUE KEY `uq_admins_rfid_uid` (`rfid_uid`);
