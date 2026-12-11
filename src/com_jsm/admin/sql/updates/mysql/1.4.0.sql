-- JSM 1.4.0 (Phase 5): protected downloads in private storage, with a per-user download log.
CREATE TABLE IF NOT EXISTS `#__jsm_downloads` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `description` text,
  `file_token` char(32) NOT NULL COMMENT 'Random public identifier used in download links',
  `stored_path` varchar(255) NOT NULL COMMENT 'Relative to the private storage path; never shown to users',
  `original_name` varchar(255) NOT NULL,
  `mime_type` varchar(100) NOT NULL DEFAULT 'application/octet-stream',
  `file_size` bigint unsigned NOT NULL DEFAULT 0,
  `sha256` char(64) NOT NULL,
  `download_limit` int unsigned DEFAULT NULL COMMENT 'Downloads allowed per user; NULL = unlimited',
  `state` tinyint NOT NULL DEFAULT 1,
  `ordering` int NOT NULL DEFAULT 0,
  `created` datetime NOT NULL,
  `created_by` int unsigned NOT NULL DEFAULT 0,
  `modified` datetime NOT NULL,
  `modified_by` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_token` (`file_token`),
  KEY `idx_state` (`state`, `ordering`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__jsm_download_logs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `download_id` int unsigned NOT NULL,
  `user_id` int NOT NULL DEFAULT 0,
  `status` varchar(16) NOT NULL COMMENT 'served|denied|limit',
  `reason` varchar(32) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_download_user` (`download_id`, `user_id`, `status`),
  KEY `idx_user_created` (`user_id`, `created`),
  CONSTRAINT `fk_jsm_download_logs_download` FOREIGN KEY (`download_id`) REFERENCES `#__jsm_downloads` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
