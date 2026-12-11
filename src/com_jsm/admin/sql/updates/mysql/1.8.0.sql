-- JSM 1.8.0: Joomla user groups granted by plans.
CREATE TABLE IF NOT EXISTS `#__jsm_plan_usergroups` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `plan_id` int unsigned NOT NULL,
  `group_id` int unsigned NOT NULL COMMENT 'Joomla #__usergroups.id (no FK: core table; stale ids are ignored)',
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_plan_group` (`plan_id`, `group_id`),
  KEY `idx_group` (`group_id`),
  CONSTRAINT `fk_jsm_plan_usergroups_plan` FOREIGN KEY (`plan_id`) REFERENCES `#__jsm_plans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
