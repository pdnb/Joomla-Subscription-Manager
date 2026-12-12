-- JSM 1.13.0: donations. A donation is an order of type 'donation' with no order line and no member row; what the
-- donor typed is kept in #__jsm_donations. Donation receipts are numbered in a series of their own.
ALTER TABLE `#__jsm_orders` MODIFY `member_id` int unsigned DEFAULT NULL COMMENT 'NULL for donations';

CREATE TABLE IF NOT EXISTS `#__jsm_donations` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `order_id` int unsigned NOT NULL,
  `user_id` int NOT NULL,
  `payment_id` int unsigned DEFAULT NULL COMMENT 'The payment that paid it; NULL until then',
  `donor_name` varchar(255) NOT NULL COMMENT 'As typed for this donation',
  `donor_country` char(2) NOT NULL,
  `tax_id` varchar(13) NOT NULL DEFAULT '' COMMENT 'Thai donors only',
  `address` varchar(500) NOT NULL,
  `amount` decimal(15,2) NOT NULL,
  `currency` char(3) NOT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_order` (`order_id`),
  UNIQUE KEY `idx_payment` (`payment_id`),
  KEY `idx_user` (`user_id`),
  KEY `idx_created` (`created`),
  CONSTRAINT `fk_jsm_donations_order` FOREIGN KEY (`order_id`) REFERENCES `#__jsm_orders` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_jsm_donations_payment` FOREIGN KEY (`payment_id`) REFERENCES `#__jsm_payments` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `#__jsm_receipts` ADD COLUMN `series` varchar(16) NOT NULL DEFAULT 'membership' COMMENT 'membership|donation, each numbered on its own' AFTER `seq`;
ALTER TABLE `#__jsm_receipts` ADD COLUMN `payer_tax_id` varchar(13) NOT NULL DEFAULT '' COMMENT 'Donation receipts only' AFTER `payer_country`;
ALTER TABLE `#__jsm_receipts` ADD COLUMN `payer_address` varchar(500) NOT NULL DEFAULT '' COMMENT 'Donation receipts only' AFTER `payer_tax_id`;
ALTER TABLE `#__jsm_receipts` ADD UNIQUE KEY `idx_series_seq` (`series`, `seq`);
ALTER TABLE `#__jsm_receipts` DROP INDEX `idx_seq`;

INSERT IGNORE INTO `#__jsm_sequences` (`name`, `value`) VALUES ('donation_receipt', 0);

