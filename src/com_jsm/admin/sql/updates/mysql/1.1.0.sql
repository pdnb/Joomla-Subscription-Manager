-- JSM 1.1.0 (Phase 2): index for the public plan catalogue
-- (state = 1 AND access IN (...) AND language IN (...) ORDER BY ordering).
ALTER TABLE `#__jsm_plans` ADD INDEX `idx_catalog` (`state`, `access`, `language`, `ordering`);
