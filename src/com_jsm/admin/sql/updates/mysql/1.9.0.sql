-- JSM 1.9.0: optional fixed expiry date per plan (e.g. every 31 December). NULL = feature off.
-- Order item columns are snapshots of the plan at order time.
ALTER TABLE `#__jsm_plans`
  ADD COLUMN `fixed_end_month` tinyint unsigned DEFAULT NULL COMMENT 'Fixed expiry month 1-12 (year-based plans); NULL = rolling period' AFTER `grace_days`,
  ADD COLUMN `fixed_end_day` tinyint unsigned DEFAULT NULL COMMENT 'Fixed expiry day of month 1-31; NULL = rolling period' AFTER `fixed_end_month`;

ALTER TABLE `#__jsm_order_items`
  ADD COLUMN `fixed_end_month` tinyint unsigned DEFAULT NULL COMMENT 'Snapshot' AFTER `is_lifetime`,
  ADD COLUMN `fixed_end_day` tinyint unsigned DEFAULT NULL COMMENT 'Snapshot' AFTER `fixed_end_month`;
