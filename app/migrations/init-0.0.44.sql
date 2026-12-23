--------------------
-- init 0.0.44
--------------------
-- API keys: only their SHA-256 is stored ("sha256:<hash>"), with their first and last characters
-- to recognize them, and an optional expiry (0 = none).
SET @vigilo_sql = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE `obs_roles` ADD COLUMN `role_key_hint` varchar(20) NOT NULL DEFAULT ''''', 'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'obs_roles' AND COLUMN_NAME = 'role_key_hint');
PREPARE vigilo_stmt FROM @vigilo_sql;
EXECUTE vigilo_stmt;
DEALLOCATE PREPARE vigilo_stmt;
SET @vigilo_sql = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE `obs_roles` ADD COLUMN `role_key_expires` bigint(20) NOT NULL DEFAULT 0', 'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'obs_roles' AND COLUMN_NAME = 'role_key_expires');
PREPARE vigilo_stmt FROM @vigilo_sql;
EXECUTE vigilo_stmt;
DEALLOCATE PREPARE vigilo_stmt;
UPDATE `obs_roles` SET `role_key_hint` = CONCAT(LEFT(`role_key`, 4), '...', RIGHT(`role_key`, 4))
  WHERE CHAR_LENGTH(`role_key`) >= 20 AND `role_key` NOT LIKE 'sha256:%';
UPDATE `obs_roles` SET `role_key` = CONCAT('sha256:', SHA2(`role_key`, 256))
  WHERE `role_key` <> '' AND `role_key` NOT LIKE 'sha256:%';

-- Optional two-factor authentication of the accounts of the admin (TOTP): secret (base32, empty =
-- off), last time step used (a code works once) and hashes of the recovery codes (JSON).
SET @vigilo_sql = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE `obs_roles` ADD COLUMN `role_totp_secret` varchar(64) NOT NULL DEFAULT ''''', 'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'obs_roles' AND COLUMN_NAME = 'role_totp_secret');
PREPARE vigilo_stmt FROM @vigilo_sql;
EXECUTE vigilo_stmt;
DEALLOCATE PREPARE vigilo_stmt;
SET @vigilo_sql = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE `obs_roles` ADD COLUMN `role_totp_last` bigint(20) NOT NULL DEFAULT 0', 'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'obs_roles' AND COLUMN_NAME = 'role_totp_last');
PREPARE vigilo_stmt FROM @vigilo_sql;
EXECUTE vigilo_stmt;
DEALLOCATE PREPARE vigilo_stmt;
SET @vigilo_sql = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE `obs_roles` ADD COLUMN `role_totp_recovery` text DEFAULT NULL', 'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'obs_roles' AND COLUMN_NAME = 'role_totp_recovery');
PREPARE vigilo_stmt FROM @vigilo_sql;
EXECUTE vigilo_stmt;
DEALLOCATE PREPARE vigilo_stmt;

-- Follow-up of the resolutions (#388): one row per change of status.
CREATE TABLE IF NOT EXISTS `obs_resolutions_history` (
  `history_id` int(11) NOT NULL AUTO_INCREMENT,
  `history_resolutionid` int(11) NOT NULL,
  `history_status` smallint(6) NOT NULL,
  `history_time` bigint(20) NOT NULL,
  PRIMARY KEY (`history_id`),
  KEY `resolution` (`history_resolutionid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Existing resolutions: the current status, at the date of the resolution
INSERT INTO `obs_resolutions_history` (`history_resolutionid`, `history_status`, `history_time`)
  SELECT `resolution_id`, `resolution_status`, `resolution_time` FROM `obs_resolutions`
  WHERE `resolution_time` > 0 AND `resolution_id` NOT IN (SELECT `history_resolutionid` FROM `obs_resolutions_history`);

UPDATE `obs_config` SET `config_value` = '0.0.44' WHERE `obs_config`.`config_param` = 'vigilo_db_version';
