-- THENASHARA Home WiFi module — MySQL schema (for PHPNuxBill / production VPS)
-- Applies on top of the stock phpnuxbill schema (install/phpnuxbill.sql).
-- All money in TZS, integers. All times stored as unix epoch seconds (INT/BIGINT).

CREATE TABLE IF NOT EXISTS `hw_plans` (
  `id` int NOT NULL AUTO_INCREMENT,
  `sku` varchar(32) NOT NULL,
  `kind` enum('hours','unlimited') NOT NULL DEFAULT 'hours',
  `hours` decimal(6,2) NOT NULL,
  `validity_days` int NOT NULL,
  `price` int NOT NULL,
  `label_en` varchar(64) NOT NULL DEFAULT '',
  `label_sw` varchar(64) NOT NULL DEFAULT '',
  `sort` int NOT NULL DEFAULT 0,
  `enabled` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `sku` (`sku`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `hw_orders` (
  `id` int NOT NULL AUTO_INCREMENT,
  `ref` varchar(40) NOT NULL,
  `plan_sku` varchar(32) NOT NULL,
  `price` int NOT NULL,
  `devices` int NOT NULL DEFAULT 1,
  `mac` varchar(17) NOT NULL DEFAULT '',
  `phone` varchar(20) NOT NULL DEFAULT '',
  `status` enum('pending','paid','expired','failed') NOT NULL DEFAULT 'pending',
  `provider` varchar(20) NOT NULL DEFAULT 'malipopay',
  `provider_txn_id` varchar(64) NOT NULL DEFAULT '',
  `created_at` int NOT NULL,
  `prompt_expires_at` int NOT NULL,
  `paid_at` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ref` (`ref`),
  KEY `status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `hw_payments` (
  `id` int NOT NULL AUTO_INCREMENT,
  `order_ref` varchar(40) NOT NULL,
  `provider` varchar(20) NOT NULL,
  `provider_txn_id` varchar(64) NOT NULL,
  `amount` int NOT NULL,
  `currency` varchar(8) NOT NULL DEFAULT 'TZS',
  `late` tinyint(1) NOT NULL DEFAULT 0,
  `received_at` int NOT NULL,
  `raw` text,
  PRIMARY KEY (`id`),
  UNIQUE KEY `provider_txn` (`provider`,`provider_txn_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `hw_sessions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `order_ref` varchar(40) NOT NULL,
  `plan_sku` varchar(32) NOT NULL,
  `mac` varchar(17) NOT NULL,
  `extra_devices` int NOT NULL DEFAULT 0,
  `granted_seconds` int NOT NULL,
  `connected_seconds` int NOT NULL DEFAULT 0,
  `started_at` int DEFAULT NULL,
  `last_seen` int DEFAULT NULL,
  `hard_expires_at` int NOT NULL,
  `status` enum('waiting_login','online','offline','expired') NOT NULL DEFAULT 'waiting_login',
  `created_at` int NOT NULL,
  `updated_at` int NOT NULL,
  PRIMARY KEY (`id`),
  KEY `order_ref` (`order_ref`),
  KEY `status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `hw_session_devices` (
  `id` int NOT NULL AUTO_INCREMENT,
  `session_id` int NOT NULL,
  `mac` varchar(17) NOT NULL,
  `surcharge` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `sess_mac` (`session_id`,`mac`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `hw_events` (
  `id` int NOT NULL AUTO_INCREMENT,
  `ts` int NOT NULL,
  `kind` varchar(32) NOT NULL,
  `ref` varchar(64) NOT NULL DEFAULT '',
  `detail` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `ts` (`ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Bridge to stock PHPNuxBill: home plans are mirrored into tbl_plans so the
-- native hotspot/voucher/device-driver path keeps working.
-- tbl_plans needs: time_limit/time_unit + validity/validity_unit.
