-- Run once after creating and verifying a database backup.
-- Adds account activation controls and persistent login throttling without changing accounts.

USE `event_certificate`;
SET NAMES utf8mb4;

ALTER TABLE `admins`
  ADD COLUMN `account_status` ENUM('active','inactive') NOT NULL DEFAULT 'active' AFTER `password`;

ALTER TABLE `participants`
  ADD COLUMN `account_status` ENUM('active','inactive') NOT NULL DEFAULT 'active' AFTER `password`;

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
