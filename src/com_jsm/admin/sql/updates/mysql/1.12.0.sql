-- JSM 1.12.0: the plan a visitor picked on the registration form, remembered until their first login.
ALTER TABLE `#__jsm_members` ADD COLUMN `signup_plan_id` int unsigned DEFAULT NULL COMMENT 'Plan chosen on the registration form; used once' AFTER `suspend_reason`;
ALTER TABLE `#__jsm_members` ADD COLUMN `signup_plan_at` datetime DEFAULT NULL COMMENT 'When it was chosen (UTC); expires after 30 days' AFTER `signup_plan_id`;
