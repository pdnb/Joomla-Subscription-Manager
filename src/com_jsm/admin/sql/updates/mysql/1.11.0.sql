-- 1.11.0 lets staff grant a membership by hand. Money received outside the system is recorded as a payment whose
-- method is "offline". The method only labels those payments: it is never published, configured or offered to payers.
INSERT IGNORE INTO `#__jsm_payment_methods` (`plugin`, `title`, `description`, `supports_recurring`, `supports_refund`, `state`, `ordering`, `params`, `created`, `modified`) VALUES
('offline', 'Recorded by staff (offline)', '', 0, 0, 0, 99, '{}', UTC_TIMESTAMP(), UTC_TIMESTAMP());
