--------------------
-- init 0.0.43
--------------------
-- National user types (#382): since 0.0.43 the list of user types comes from the shared
-- configuration (vigilo-conf, usertypelist.json), with subtypes. This instance only stores its
-- *disables* and the per-category restriction. Existing observations keep their types; they have
-- no subtype row (the subtype columns are "empty"/NULL for old observations).

-- Subtypes chosen for an observation (multi-valued, like obs_observation_usertypes). A subtype
-- belongs to a national type; it is kept only if its parent type is also set on the observation.
-- Old observations have no row here.
CREATE TABLE IF NOT EXISTS `obs_observation_usersubtypes` (
  `obs_id` int(11) NOT NULL,
  `st_id` int(11) NOT NULL,
  PRIMARY KEY (`obs_id`, `st_id`),
  KEY `st_id` (`st_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Instance disable of a national subtype (st_disabled = 1). A subtype without a row is active.
CREATE TABLE IF NOT EXISTS `obs_usersubtypes` (
  `st_id` int(11) NOT NULL,
  `ut_id` int(11) NOT NULL DEFAULT 0,
  `st_disabled` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`st_id`),
  KEY `ut_id` (`ut_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- User types allowed for a category of the instance (#382): list of ut_id. No row for a category
-- means "all user types allowed". National categories carry their own restriction in the shared
-- configuration (categorielist.json, catusertypes), not here.
CREATE TABLE IF NOT EXISTS `obs_category_usertypes` (
  `cat_id` int(11) NOT NULL,
  `ut_id` int(11) NOT NULL,
  PRIMARY KEY (`cat_id`, `ut_id`),
  KEY `ut_id` (`ut_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

UPDATE `obs_config` SET `config_value` = '0.0.43' WHERE `obs_config`.`config_param` = 'vigilo_db_version';
