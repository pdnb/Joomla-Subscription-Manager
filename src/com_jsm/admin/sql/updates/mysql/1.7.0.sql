-- 1.7.0 adds the 2C2P payment plugin (plg_jsmpayment_twoctwop). Its method is seeded unpublished: an administrator
-- configures the plugin and then publishes the method under Components > JSM > Payment Methods.
INSERT IGNORE INTO `#__jsm_payment_methods` (`plugin`, `title`, `description`, `supports_recurring`, `supports_refund`, `state`, `ordering`, `params`, `created`, `modified`) VALUES
('twoctwop', '2C2P (card / QR / mobile banking)', '', 0, 0, 0, 4, '{}', UTC_TIMESTAMP(), UTC_TIMESTAMP());
