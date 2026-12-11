ALTER TABLE `#__jsm_notifications`
  ADD COLUMN `locked_until` datetime DEFAULT NULL COMMENT 'Claimed by a sender until then (crash-safe)' AFTER `next_attempt_at`,
  ADD COLUMN `modified` datetime DEFAULT NULL AFTER `created`,
  ADD KEY `idx_related` (`related_type`, `related_id`),
  MODIFY `status` varchar(16) NOT NULL DEFAULT 'queued' COMMENT 'queued|sending|sent|failed|abandoned|skipped';

CREATE TABLE IF NOT EXISTS `#__jsm_charge_attempts` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `subscription_id` int unsigned NOT NULL,
  `period_end` datetime NOT NULL COMMENT 'Subscription end_date this renewal cycle belongs to (UTC)',
  `attempt_no` smallint unsigned NOT NULL,
  `order_id` int unsigned NOT NULL,
  `payment_id` int unsigned DEFAULT NULL,
  `provider` varchar(50) NOT NULL,
  `idempotency_key` varchar(64) NOT NULL COMMENT 'Sent to the provider; a re-run reuses it',
  `status` varchar(32) NOT NULL DEFAULT 'pending' COMMENT 'pending|processing|succeeded|failed|requires_action|error',
  `retryable` tinyint NOT NULL DEFAULT 0,
  `error_code` varchar(64) DEFAULT NULL,
  `message` varchar(500) DEFAULT NULL,
  `provider_reference` varchar(191) DEFAULT NULL,
  `provider_response` text COMMENT 'Sanitised provider fields (JSON)',
  `created` datetime NOT NULL,
  `modified` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_cycle_attempt` (`subscription_id`, `period_end`, `attempt_no`),
  UNIQUE KEY `idx_idempotency` (`idempotency_key`),
  KEY `idx_status` (`status`, `modified`),
  KEY `idx_order` (`order_id`),
  CONSTRAINT `fk_jsm_charge_attempts_subscription` FOREIGN KEY (`subscription_id`) REFERENCES `#__jsm_subscriptions` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_jsm_charge_attempts_order` FOREIGN KEY (`order_id`) REFERENCES `#__jsm_orders` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_jsm_charge_attempts_payment` FOREIGN KEY (`payment_id`) REFERENCES `#__jsm_payments` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__jsm_task_runs` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `routine` varchar(64) NOT NULL,
  `trigger_source` varchar(16) NOT NULL DEFAULT 'scheduler' COMMENT 'scheduler|admin|cli',
  `status` varchar(16) NOT NULL DEFAULT 'running' COMMENT 'running|ok|failed|skipped',
  `summary` text COMMENT 'JSON counts',
  `error` varchar(1000) DEFAULT NULL,
  `started` datetime NOT NULL,
  `finished` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_routine_started` (`routine`, `started`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
