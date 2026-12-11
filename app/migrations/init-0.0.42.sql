--------------------
-- init 0.0.42
--------------------
-- User types of an observation (#382): a mobility profile concerned by the problem
-- (pedestrian, cyclist...). National defaults seeded below (ids 1-4), the instance can add
-- its own (ut_custom = 1, ids from 1000, like categories) and disable them, keeping at least
-- one active type. An observation can carry several user types (join table below). Read by the
-- applications through get_usertypes.php, same spirit as get_categories.php.
CREATE TABLE IF NOT EXISTS `obs_usertypes` (
  `ut_id` int(11) NOT NULL,
  `ut_custom` tinyint(1) NOT NULL DEFAULT 0,
  `ut_disabled` tinyint(1) NOT NULL DEFAULT 0,
  `ut_name` varchar(100) NOT NULL DEFAULT '',
  `ut_name_en` varchar(100) NOT NULL DEFAULT '',
  `ut_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`ut_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- National default user types (rejouable: INSERT IGNORE keeps instance edits)
INSERT IGNORE INTO `obs_usertypes` (`ut_id`, `ut_custom`, `ut_disabled`, `ut_name`, `ut_name_en`, `ut_order`) VALUES
  (1, 0, 0, 'Piéton', 'Pedestrian', 1),
  (2, 0, 0, 'Cycliste', 'Cyclist', 2),
  (3, 0, 0, 'PMR', 'PRM', 3),
  (4, 0, 0, 'VÉLI', 'LEV', 4);

-- Link table: the user types of each observation (multi-valued). Old observations have no row.
CREATE TABLE IF NOT EXISTS `obs_observation_usertypes` (
  `obs_id` int(11) NOT NULL,
  `ut_id` int(11) NOT NULL,
  PRIMARY KEY (`obs_id`, `ut_id`),
  KEY `ut_id` (`ut_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Estimated end date of an observation (#383), unix timestamp, 0 = none. Optional; a per-category
-- default can fill it (obs_categories.cat_enddate_* below).
-- (ADD COLUMN IF NOT EXISTS does not exist in MySQL: conditional statement)
SET @vigilo_sql = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE `obs_list` ADD COLUMN `obs_end_estimated` bigint(20) NOT NULL DEFAULT 0', 'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'obs_list' AND COLUMN_NAME = 'obs_end_estimated');
PREPARE vigilo_stmt FROM @vigilo_sql;
EXECUTE vigilo_stmt;
DEALLOCATE PREPARE vigilo_stmt;

-- Per-category default for the estimated end date (#383): mode 'none' (NULL), 'obs' (delay from the
-- observation date) or 'pub' (delay from the publication/approval date); cat_enddate_days = delay in
-- days. Stored per cat_id (national or custom), like the disable/enable override of obs_categories.
-- (ADD COLUMN IF NOT EXISTS does not exist in MySQL: conditional statement)
SET @vigilo_sql = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE `obs_categories` ADD COLUMN `cat_enddate_mode` varchar(10) NOT NULL DEFAULT ''none''', 'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'obs_categories' AND COLUMN_NAME = 'cat_enddate_mode');
PREPARE vigilo_stmt FROM @vigilo_sql;
EXECUTE vigilo_stmt;
DEALLOCATE PREPARE vigilo_stmt;
-- (ADD COLUMN IF NOT EXISTS does not exist in MySQL: conditional statement)
SET @vigilo_sql = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE `obs_categories` ADD COLUMN `cat_enddate_days` int(11) NOT NULL DEFAULT 0', 'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'obs_categories' AND COLUMN_NAME = 'cat_enddate_days');
PREPARE vigilo_stmt FROM @vigilo_sql;
EXECUTE vigilo_stmt;
DEALLOCATE PREPARE vigilo_stmt;

UPDATE `obs_config` SET `config_value` = '0.0.42' WHERE `obs_config`.`config_param` = 'vigilo_db_version';
