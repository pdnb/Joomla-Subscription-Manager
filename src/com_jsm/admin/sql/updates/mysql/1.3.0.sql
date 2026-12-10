-- JSM 1.3.0 (Phase 4): payments. Payer-facing instructions are kept with the payment; refund transactions
-- carry the idempotency key sent to the provider, a note and a settle time.
ALTER TABLE `#__jsm_payments`
  ADD COLUMN `instructions` text COMMENT 'JSON: instruction type and payer-facing display data (no secrets)' AFTER `failure_reason`;

ALTER TABLE `#__jsm_transactions`
  ADD COLUMN `idempotency_key` varchar(64) DEFAULT NULL COMMENT 'Sent to the provider with refund requests' AFTER `provider_response`,
  ADD COLUMN `note` varchar(500) DEFAULT NULL AFTER `idempotency_key`,
  ADD COLUMN `modified` datetime DEFAULT NULL AFTER `created`,
  ADD UNIQUE KEY `idx_idempotency` (`idempotency_key`);

INSERT IGNORE INTO `#__jsm_payment_methods` (`plugin`, `title`, `description`, `supports_recurring`, `supports_refund`, `state`, `ordering`, `params`, `created`, `modified`) VALUES
('bank', 'Bank transfer', '', 0, 0, 0, 1, '{}', UTC_TIMESTAMP(), UTC_TIMESTAMP()),
('promptpay', 'PromptPay QR', '', 0, 0, 0, 2, '{}', UTC_TIMESTAMP(), UTC_TIMESTAMP()),
('gateway', 'Card / online payment', '', 0, 1, 0, 3, '{}', UTC_TIMESTAMP(), UTC_TIMESTAMP());
