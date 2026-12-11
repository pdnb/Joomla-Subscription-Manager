-- JSM 1.10.0: payment receipts (one numbered receipt per successful payment) and a small named-counter table
-- that hands out the receipt numbers.
CREATE TABLE IF NOT EXISTS `#__jsm_sequences` (
  `name` varchar(32) NOT NULL,
  `value` int unsigned NOT NULL DEFAULT 0 COMMENT 'Last number handed out',
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__jsm_receipts` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `receipt_number` varchar(20) NOT NULL COMMENT 'Printed number, e.g. 001085',
  `seq` int unsigned NOT NULL COMMENT 'Numeric value of the receipt number',
  `payment_id` int unsigned DEFAULT NULL,
  `order_id` int unsigned NOT NULL,
  `user_id` int NOT NULL,
  `issued_on` date NOT NULL COMMENT 'Site time zone',
  `source` varchar(8) NOT NULL DEFAULT 'jsm' COMMENT 'jsm|j3 (imported from com_membership)',
  `payer_name` varchar(255) NOT NULL DEFAULT '' COMMENT 'Snapshot of what was printed',
  `payer_affiliation` varchar(500) NOT NULL DEFAULT '',
  `payer_email` varchar(255) NOT NULL DEFAULT '',
  `payer_country` varchar(255) NOT NULL DEFAULT '',
  `description` varchar(500) NOT NULL DEFAULT '',
  `amount` decimal(15,2) NOT NULL,
  `currency` char(3) NOT NULL,
  `emailed_at` datetime DEFAULT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_receipt_number` (`receipt_number`),
  UNIQUE KEY `idx_seq` (`seq`),
  UNIQUE KEY `idx_payment` (`payment_id`),
  KEY `idx_user` (`user_id`),
  KEY `idx_order` (`order_id`),
  KEY `idx_issued_on` (`issued_on`),
  CONSTRAINT `fk_jsm_receipts_order` FOREIGN KEY (`order_id`) REFERENCES `#__jsm_orders` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_jsm_receipts_payment` FOREIGN KEY (`payment_id`) REFERENCES `#__jsm_payments` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `#__jsm_sequences` (`name`, `value`) VALUES ('receipt', 0);
