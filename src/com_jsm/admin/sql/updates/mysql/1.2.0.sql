-- JSM 1.2.0 (Phase 3): scheduled plan changes. A downgrade takes effect at the next renewal, so the
-- subscription remembers the plan that will replace the current one.
ALTER TABLE `#__jsm_subscriptions`
  ADD COLUMN `pending_plan_id` int unsigned DEFAULT NULL COMMENT 'Plan that takes over at the next renewal (scheduled downgrade)' AFTER `plan_id`,
  ADD KEY `idx_pending_plan` (`pending_plan_id`),
  ADD CONSTRAINT `fk_jsm_subscriptions_pending_plan` FOREIGN KEY (`pending_plan_id`) REFERENCES `#__jsm_plans` (`id`) ON DELETE RESTRICT;
